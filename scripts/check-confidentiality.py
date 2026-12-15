"""Check publishable files and optional package/history for confidentiality indicators."""
import argparse
import ipaddress
import os
from pathlib import Path, PurePosixPath
import re
import shutil
import struct
import subprocess
import tarfile
import tempfile

ROOT = Path(__file__).resolve().parents[1]
IPV4 = re.compile(r"(?<![\d.])(?:\d{1,3}\.){3}\d{1,3}(?![\d.])")
MAC = re.compile(r"(?i)(?<![0-9a-f])(?:[0-9a-f]{2}:){5}[0-9a-f]{2}(?![0-9a-f])")
EMAIL = re.compile(r"[\w.%+-]+@([\w.-]+\.[A-Za-z]{2,})")
RULES = {
    "personal filesystem path": re.compile(
        r"(?i)(?:[a-z]:[\\/](?:users|documents and settings)[\\/][^\\/\s]+|/(?:home|Users)/[a-z][\w.-]*/)"
    ),
    "internal DNS suffix": re.compile(r"(?i)\b[\w-]+\.(?:internal|corp|lan)\b"),
    "credential indicator": re.compile(
        r"(?i)-----BEGIN (?:[A-Z ]+ )?PRIVATE KEY-----|\b(?:gh[pousr]_[A-Za-z0-9]{28,}|github_pat_[A-Za-z0-9_]{28,}|AKIA[A-Z0-9]{16})\b"
    ),
}
DOCUMENTATION_NETS = tuple(ipaddress.ip_network(net) for net in
                           ("192.0.2.0/24", "198.51.100.0/24", "203.0.113.0/24"))
PNG_CHUNKS = {b"IHDR", b"IDAT", b"IEND", b"sRGB", b"gAMA", b"cHRM", b"sBIT", b"pHYs"}


def git(*args):
    return subprocess.check_output(["git", *args], cwd=ROOT)


def candidate_files():
    if not (ROOT / ".git").exists():
        ignored = {".local", "dist", ".fog-reference", ".fog-reference.tar.gz", "__pycache__"}
        return sorted(p.relative_to(ROOT).as_posix() for p in ROOT.rglob("*") if p.is_file()
                      and not ignored.intersection(p.relative_to(ROOT).parts) and p.suffix != ".pyc")
    listed = git("ls-files", "-z", "--cached", "--others", "--exclude-standard")
    return sorted(set(listed.decode().split("\0")) - {""})


def terms_from(path):
    if not path:
        return []
    resolved = path.resolve(strict=True)
    if resolved.is_relative_to(ROOT):
        raise ValueError("Keep the private terms list outside the project directory")
    terms = [line.strip() for line in resolved.read_text(encoding="utf-8-sig").splitlines()
             if line.strip() and not line.startswith("#")]
    return [re.compile(r"(?<![\w])" + r"[\s./\\_-]*".join(
        re.escape(part) for part in re.split(r"[\s./\\_-]+", term)
    ) + r"(?![\w])", re.I) for term in terms]


def scan(data, suffix, terms):
    if suffix == ".png":
        if not data.startswith(b"\x89PNG\r\n\x1a\n"):
            return [(0, "invalid PNG")]
        cursor = 8
        final = None
        while cursor + 12 <= len(data):
            size, chunk = struct.unpack_from(">I4s", data, cursor)
            if chunk not in PNG_CHUNKS:
                return [(0, "unreviewed PNG metadata")]
            cursor += 12 + size
            final = chunk
            if chunk == b"IEND":
                break
        return [] if cursor == len(data) and final == b"IEND" else [(0, "invalid PNG structure")]

    try:
        content = data.decode("utf-8-sig")
    except UnicodeError:
        return [(0, "unreviewed binary or non-UTF-8 file")]
    findings = []
    for line_number, line in enumerate(content.splitlines(), 1):
        for kind, pattern in RULES.items():
            if pattern.search(line):
                findings.append((line_number, kind))
        if any(pattern.search(line) for pattern in terms):
            findings.append((line_number, "private term"))
        for candidate in IPV4.findall(line):
            try:
                address = ipaddress.IPv4Address(candidate)
            except ValueError:
                continue
            if not (address.is_loopback or address.is_unspecified or
                    any(address in net for net in DOCUMENTATION_NETS)):
                findings.append((line_number, "non-documentation IPv4 address"))
        if any(not (int(value[:2], 16) & 2) and value.lower() != "00:11:22:33:44:55"
               for value in MAC.findall(line)):
            findings.append((line_number, "non-fixture MAC address"))
        if any(not domain.endswith((".invalid", ".example")) and domain not in
               {"example.com", "example.net", "example.org", "users.noreply.github.com"}
               for domain in EMAIL.findall(line)):
            findings.append((line_number, "non-example email address"))
    return findings


def check(package=None, private_terms=None, history=False, gitleaks=None):
    terms = terms_from(private_terms)
    failures = []

    def inspect(name, data, location):
        if any(pattern.search(name) for pattern in terms):
            failures.append(f"{location}: private term in a path")
        for line, kind in scan(data, Path(name).suffix.lower(), terms):
            failures.append(f"{location}: {name}:{line}: {kind}")

    paths = candidate_files()
    indexed = set()
    if (ROOT / ".git").exists():
        indexed = set(git("diff", "--cached", "--name-only", "--diff-filter=ACMRT", "-z").decode().split("\0")) - {""}
    for name in paths:
        path = ROOT / name
        if not path.is_file() or path.resolve() != path or path.is_symlink():
            failures.append(f"candidate: {name}: missing or linked file")
            continue
        inspect(name, path.read_bytes(), "candidate")
        if name in indexed:
            inspect(name, git("show", f":{name}"), "staged")
    if history:
        for commit in git("rev-list", "--all").decode().splitlines():
            metadata = git("show", "-s", "--format=%an <%ae>%n%cn <%ce>%n%B", commit)
            inspect("commit metadata", metadata, commit[:12])
            for name in git("ls-tree", "-r", "--name-only", "-z", commit).decode().split("\0"):
                if name:
                    inspect(name, git("show", f"{commit}:{name}"), commit[:12])
    with tempfile.TemporaryDirectory() as work:
        staging = Path(work)
        if gitleaks:
            for name in paths:
                source = ROOT / name
                if source.is_file() and source.resolve() == source:
                    target = staging / "candidate" / name
                    target.parent.mkdir(parents=True, exist_ok=True)
                    shutil.copyfile(source, target)
            for name in indexed:
                target = staging / "index" / name
                target.parent.mkdir(parents=True, exist_ok=True)
                target.write_bytes(git("show", f":{name}"))
            if indexed:
                subprocess.run([gitleaks, "dir", str(staging / "index"), "--redact=100",
                                "--no-banner"], check=True)
            subprocess.run([gitleaks, "dir", str(staging / "candidate"), "--redact=100",
                            "--no-banner"], check=True)
            if history:
                subprocess.run([gitleaks, "git", str(ROOT), "--log-opts=--all",
                                "--redact=100", "--no-banner"], check=True)
        if package:
            with tarfile.open(package, "r:gz") as archive:
                seen = set()
                for member in archive:
                    relative = PurePosixPath(member.name)
                    if (not relative.parts or relative.parts[0] != "assetmanagement"
                            or ".." in relative.parts or "\\" in member.name
                            or relative.as_posix() != member.name or member.name in seen):
                        failures.append("package: unsafe or duplicate member")
                        continue
                    seen.add(member.name)
                    if member.isdir():
                        continue
                    if not member.isfile() or member.size > 16 * 1024 * 1024:
                        failures.append("package: non-regular or oversized member")
                        continue
                    data = archive.extractfile(member).read()
                    inspect(member.name, data, "package")
                    if gitleaks:
                        output = staging / "package" / relative
                        output.parent.mkdir(parents=True, exist_ok=True)
                        output.write_bytes(data)
            if gitleaks and (staging / "package").is_dir():
                subprocess.run([gitleaks, "dir", str(staging / "package"), "--redact=100",
                                "--no-banner"], check=True)
    if failures:
        raise SystemExit("\n".join(failures))
    print(f"Confidentiality checks passed for {len(paths)} candidate files")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--package", type=Path)
    parser.add_argument("--private-terms", type=Path, default=os.getenv("ASSET_PRIVACY_TERMS"))
    parser.add_argument("--history", action="store_true")
    parser.add_argument("--gitleaks", default=os.getenv("ASSET_GITLEAKS"))
    args = parser.parse_args()
    check(args.package, args.private_terms, args.history, args.gitleaks)
