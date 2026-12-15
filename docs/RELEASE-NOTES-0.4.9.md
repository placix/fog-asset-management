# FOG Asset Management 0.4.9

First standalone release candidate for FOG 1.7.1. It packages the existing model catalog, native Inventory integration, and nine database schema steps.

- Manage manufacturer aliases, device type codes, model aliases and optional RAM and disk expectations. Match exact identifiers or literal prefix, suffix and contains patterns.
- Review detected models, preserve manual assignments and reconcile blank internal model tags. Manage physical asset numbers and open native FOG host details from Assets.
- Preview a catalog merge or restore, exchange JSON configuration and read configured codes through the authenticated API.
- Optionally narrow the native Deploy Image list using the host's internal model code. PXE filtering starts disabled and preserves the native operator’s image visibility, including when falling back to the full authorized list.

## Installation

Download `assetmanagement-0.4.9-fog171.tar.gz` and its `.sha256` file. Run `sha256sum --check assetmanagement-0.4.9-fog171.tar.gz.sha256` and upload the verified archive through native FOG Plugin Management. Back up the existing database and plugin first when replacing a package with the same slug. See [installation and upgrade](INSTALLATION.md).

The manifest admits FOG **1.7.1**. FOG 1.6.1 and later versions outside the manifest range are unsupported. The [validation report](VALIDATION.md) records the qualification scope. The optional [Lenovo example](../examples/README.md) is imported manually.
