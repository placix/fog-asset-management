"""Build the native FOG upload archive and SHA-256 sidecar."""
import argparse
import gzip
import hashlib
import io
import re
import subprocess
import sys
import tarfile
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
VALIDATOR = ROOT / "scripts" / "validate-package.php"


def regular_source(relative):
    path = ROOT
    for part in Path(relative).parts:
        path /= part
        if path.is_symlink() or path.resolve() != path:
            raise ValueError(f"Package input is a link: {relative}")
    if not path.is_file():
        raise ValueError(f"Missing regular package input: {relative}")
    return path


def build(php, output):
    privacy_check = [sys.executable, str(ROOT / "scripts" / "check-confidentiality.py")]
    subprocess.run(privacy_check, check=True)
    paths = subprocess.check_output([php, str(VALIDATOR), "--files"], text=True).splitlines()
    manifest = regular_source("assetmanagement/config/plugin.config.php").read_text(encoding="utf-8")
    version = re.search(r"'version'\s*=>\s*'([0-9]+\.[0-9]+\.[0-9]+)'", manifest).group(1)
    target = output / f"assetmanagement-{version}-fog171-172.tar.gz"
    sidecar = target.with_name(target.name + ".sha256")
    output.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(dir=output) as temp:
        candidate = Path(temp) / target.name
        with candidate.open("wb") as stream, gzip.GzipFile(
            filename="", fileobj=stream, mode="wb", mtime=0, compresslevel=9
        ) as compressed, tarfile.open(
            fileobj=compressed, mode="w", format=tarfile.USTAR_FORMAT
        ) as archive:
            root = tarfile.TarInfo("assetmanagement/")
            root.type = tarfile.DIRTYPE
            root.mode = 0o755
            archive.addfile(root)
            for relative in sorted(paths):
                if not re.fullmatch(r"assetmanagement/(?:[A-Za-z0-9_.-]+/)*[A-Za-z0-9_.-]+", relative):
                    raise ValueError(f"Unexpected allowlist entry: {relative}")
                if set(relative.split("/")) & {".", ".."}:
                    raise ValueError(f"Unexpected allowlist entry: {relative}")
                source = "LICENSE" if relative == "assetmanagement/LICENSE" else relative
                data = regular_source(source).read_bytes()
                entry = tarfile.TarInfo(relative)
                entry.mode = 0o644
                entry.size = len(data)
                archive.addfile(entry, io.BytesIO(data))

        subprocess.run([php, str(VALIDATOR), str(candidate)], check=True)
        subprocess.run([*privacy_check, "--package", str(candidate)], check=True)
        digest = hashlib.sha256(candidate.read_bytes()).hexdigest()
        candidate_checksum = Path(temp) / sidecar.name
        candidate_checksum.write_text(f"{digest}  {target.name}\n", encoding="ascii", newline="\n")
        candidate.replace(target)
        candidate_checksum.replace(sidecar)
    print(target)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php", help="PHP CLI executable")
    parser.add_argument("--output", type=Path, default=ROOT / "dist")
    args = parser.parse_args()
    build(args.php, args.output.resolve())
