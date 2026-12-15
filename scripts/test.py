"""Run disposable plugin fixtures and optionally integration checks against official FOG source."""
import argparse
import os
from pathlib import Path
import subprocess

ROOT = Path(__file__).resolve().parents[1]
LOCAL = (
    "ModelMatcherTest", "capacities", "capacity-migration", "configuration",
    "configuration-concurrency", "configuration-page", "concurrency",
    "device-types", "host-navigation", "lenovo-example", "lifecycle", "model-identifiers",
    "model-mappings", "native-inventory", "page-actions", "page-queries",
    "persistence-diagnostics", "prefix-mappings", "prefix-page", "pxe-settings",
    "run", "tables", "ui-render", "unified-editor", "update-rollback", "wildcard-mappings",
)
PAGE_DENIALS = (
    "anonymous", "readonly", "csrf", "get-write", "inherited", "impersonating",
    "readonly-mappings", "csrf-mappings", "host-edit-denied", "readonly-import",
    "csrf-import", "impersonating-import", "export-denied",
)
ROUTE_DENIALS = (
    "csrf-denied", "permission-denied", "host-edit-denied", "import-csrf-denied",
    "import-permission-denied", "model-csrf-denied", "model-permission-denied",
    "pxe-csrf-denied", "pxe-permission-denied",
)


def test(php, node, reference, package, fog_version):
    env = {key: value for key, value in os.environ.items()
           if key not in {"ASSET_TEST_DSN", "ASSET_TEST_USER", "ASSET_TEST_PASSWORD"}}
    def run(*command):
        print("+", *command, flush=True)
        subprocess.run(command, cwd=ROOT, env=env, check=True)

    for folder in ("assetmanagement", "scripts", "tests"):
        for path in sorted((ROOT / folder).rglob("*.php")):
            run(php, "-l", str(path.relative_to(ROOT)))
    for path in sorted((ROOT / "assetmanagement" / "js").glob("*.js")):
        run(node, "--check", str(path.relative_to(ROOT)))
    for fixture in LOCAL:
        run(php, f"tests/{fixture}.php")
    for scenario in PAGE_DENIALS:
        run(php, "tests/page-security.php", scenario)
    if package:
        run(php, "tests/package.php", str(package.resolve()))
    if reference:
        if not (reference / "commons" / "init.php").is_file() or not (
            reference / "../../tests/lib/fog-test-harness.php"
        ).is_file():
            raise FileNotFoundError("Pass packages/web within the complete supported FOG source tree")
        for fixture in ("fog-compat", "form-feedback", "configuration-download", "pxe-menu",
                        "table-endpoint", "runtime-dispatch"):
            run(php, f"tests/{fixture}.php", str(reference))
        for scenario in ROUTE_DENIALS:
            run(php, "tests/runtime-dispatch.php", str(reference), scenario)
        run(node, "tests/form-submit.test.js", str(reference))
        if package:
            run(php, "tests/native-package.php", str(reference), str(package.resolve()), fog_version)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php")
    parser.add_argument("--node", default="node")
    parser.add_argument("--fog-web", type=Path)
    parser.add_argument("--package", type=Path)
    parser.add_argument("--fog-version", default="1.7.1", choices=("1.7.1", "1.7.2"))
    args = parser.parse_args()
    test(args.php, args.node, args.fog_web.resolve() if args.fog_web else None, args.package, args.fog_version)
