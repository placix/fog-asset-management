# Developing and releasing

Use PHP with PDO SQLite, DOM, Phar, zlib, mbstring and gettext, Python 3.12 or later and Node 22 or later. To exercise native FOG contracts use a separate checkout of the official release commits `c7eb48301daaa9f69d4614d06c643a12f0590fd2` (1.7.1) and `383464faeec0b1a56f7a5ce05475d5047fd146df` (1.7.2). Tests pass the reference checkout explicitly and make no changes to it.

~~~sh
git clone https://github.com/FOGProject/fogproject.git .fog-reference
git -C .fog-reference checkout --detach c7eb48301daaa9f69d4614d06c643a12f0590fd2
python scripts/package.py
python scripts/test.py --fog-web .fog-reference/packages/web --package dist/assetmanagement-0.4.11-fog171-172.tar.gz
~~~

Omit `--fog-web` to run the local fixtures alone. For a Chromium-based UI smoke test run `node tests/browser.test.mjs /absolute/path/to/php .fog-reference/packages/web /absolute/path/to/chrome`. This starts a loopback PHP fixture and uses a separate browser profile with synthetic inventory. Screenshots remain in the local fixture workspace. Run `node --test tests/browser-startup.test.mjs` for launcher failure cases. You can set `ASSET_BROWSER_DIAGNOSTICS` to write a JSON failure summary with the startup stage, process status and classified output. The summary contains no raw process logs, fixture data or profile paths. On Windows ensure PHP can load `pdo_sqlite` from its extension directory and set `PHPRC` if needed.

For native database coverage, run `tests/run.php`, `tests/lifecycle.php` and `tests/configuration-concurrency.php` with `ASSET_TEST_DSN`, `ASSET_TEST_USER` and `ASSET_TEST_PASSWORD` targeting a separate empty `asset_test_*` database for each script. Use an isolated disposable MariaDB instance. The combined concurrency test also runs the reconciliation concurrency fixture.

## Version and release process

Run the native fixtures against both supported Core versions. Use `--fog-version 1.7.2` with the FOG 1.7.2 source tree.

Keep the PHP manifest, version-bound archive validator, documentation and CI target in agreement. Use semantic versioning starting at `0.4.9`, with the FOG compatibility bounds recorded in the manifest and changelog. Append schema migrations where required and test both fresh installation and direct upgrade. The package builder uses deterministic tar member names, normalized metadata and a fixed gzip timestamp. Record the Python and zlib versions when comparing builds across machines.

After license clearance, privacy review and installed-server qualification, tag the reviewed commit with the corresponding release version, rebuild on the pinned CI toolchain and compare two builds. Release the package, its SHA-256 sidecar and the changelog after maintainer approval. The manually dispatched release workflow reuses CI and bundles the verified package, checksum, and release notes for the maintainer. See [GitHub repository setup](docs/GITHUB-REPOSITORY.md).

Downstream installations can pin a reviewed release and digest, verify the artifact through their own qualification process, and keep organization-specific catalogs and configuration outside this project. Feed generic fixes back into this repository to keep a single source of functionality.

## Confidentiality review

Before committing, scan the candidate and Git history with `python scripts/check-confidentiality.py --history --gitleaks gitleaks`. Review Git identities, commit messages, the rendered contents of each new screenshot, and any local exceptions. The package builder scans the candidate before assembly and the archive before promotion. Set `ASSET_GITLEAKS` to run a redacted Gitleaks scan during packaging. Integrators can supply a private list of literals with `--private-terms` or `ASSET_PRIVACY_TERMS`. Keep that file outside the checkout. Findings from its rules omit the matched text.

Use synthetic identifiers and reserve real inventories, configuration, local paths and qualification records for their own access-controlled environments. The scanner can flag patterns and image metadata. Review meaning, source provenance and visible image content separately. Repository and release changes do not authorize any public replies or other communications.
