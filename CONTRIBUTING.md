# Developing and releasing

Use PHP with PDO SQLite, DOM, Phar, zlib, mbstring and gettext, Python 3.12 or later and Node 22 or later. To exercise native FOG contracts use a separate checkout of the official release commit `c7eb48301daaa9f69d4614d06c643a12f0590fd2`. Tests pass the reference checkout explicitly and make no changes to it.

~~~sh
git clone https://github.com/FOGProject/fogproject.git .fog-reference
git -C .fog-reference checkout --detach c7eb48301daaa9f69d4614d06c643a12f0590fd2
python scripts/package.py
python scripts/test.py --fog-web .fog-reference/packages/web --package dist/assetmanagement-0.4.9-fog171.tar.gz
~~~

Omit `--fog-web` to run the local fixtures alone. For a Chromium-based UI smoke test run `node tests/browser.test.mjs /absolute/path/to/php .fog-reference/packages/web /absolute/path/to/chrome`. This starts a loopback PHP fixture and uses a separate browser profile with synthetic inventory. Screenshot paths are printed by the test. On Windows ensure PHP can load `pdo_sqlite` from its extension directory and set `PHPRC` if needed.

For native database coverage, run `tests/run.php`, `tests/lifecycle.php` and `tests/configuration-concurrency.php` with `ASSET_TEST_DSN`, `ASSET_TEST_USER` and `ASSET_TEST_PASSWORD` targeting a separate empty `asset_test_*` database for each script. Use an isolated disposable MariaDB instance. The combined concurrency test also runs the reconciliation concurrency fixture. The executed matrix and the remaining acceptance checks are in [Validation](docs/VALIDATION.md).

## Version and release process

Keep the PHP manifest, version-bound archive validator, documentation and CI target in agreement. Use semantic versioning starting at `0.4.9`, with the FOG compatibility bounds recorded in the manifest and changelog. Append schema migrations where required and test both fresh installation and direct upgrade. The package builder uses deterministic tar member names, normalized metadata and a fixed gzip timestamp. Record the Python and zlib versions when comparing builds across machines.

After license clearance, privacy review and installed-server qualification, tag the reviewed commit `v0.4.9`, rebuild on the pinned CI toolchain and compare two builds. Release the package, its SHA-256 sidecar and the changelog after maintainer approval. The manually dispatched release workflow reuses CI and bundles the verified package, checksum, and release notes for the maintainer. See [GitHub repository setup](docs/GITHUB-REPOSITORY.md).

Downstream installations can pin a reviewed release and digest, verify the artifact through their own qualification process, and keep organization-specific catalogs and configuration outside this project. Feed generic fixes back into this repository to keep a single source of functionality.
