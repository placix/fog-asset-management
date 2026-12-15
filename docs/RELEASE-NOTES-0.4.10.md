# FOG Asset Management 0.4.10

This compatibility release supports FOG 1.7.1 with FOS 1.7.1 and FOG 1.7.2 with FOS 1.7.2. FOG 1.6.1 is unsupported.

The native upload archive is `assetmanagement-0.4.10-fog171-172.tar.gz`. Verify its SHA-256 sidecar before upload. The upgrade from 0.4.9 retains the existing plugin schema, rules, inventory assignments and both Other Tags.

The optional Deploy Image filter uses the choices already authorized by Core. If it cannot interpret the native image-branch layout, it preserves the native branches and retains manual selection for supported list formats. Native image authorization remains in FOG.

For the catalog API on FOG 1.7.2, use HTTPS with a Bearer token. The Core's versioned API rejects Bearer authentication over plain HTTP by default. See the [FOG 1.7.2 release notes](https://github.com/FOGProject/fogproject/releases/tag/1.7.2).

See the [installation guide](INSTALLATION.md) and [qualification report](QUALIFICATION-0.4.10.md).
