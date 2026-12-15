# Asset Management 0.4.10 qualification

15 December 2026. Local release candidate for owner review.

## Supported versions and upstream comparison

| Core | FOS | Official Core commit | Native schema |
| --- | --- | --- | --- |
| 1.7.1 | 1.7.1 | `c7eb48301daaa9f69d4614d06c643a12f0590fd2` | 554 |
| 1.7.2 | 1.7.2 | `383464faeec0b1a56f7a5ce05475d5047fd146df` | 568 |

FOG 1.7.2 pins FOS 1.7.2, iPXE `v2.0.0-fog.11`, fog-plugins `v1.6.35` and udpcast `v20250223-fog.1`. The FOS release identifies commit `e89ce8f9b7cbde08a6fffd6ce27f72efcaf61f5e`. The stock installer downloaded the official x64 kernel and init. SHA-256 matched the upstream binary digests before installation signing for the kernel and at the served path for the init. The installed files matched their post-installer baseline after plugin testing. [FOG 1.7.2](https://github.com/FOGProject/fogproject/releases/tag/1.7.2) · [FOS 1.7.2](https://github.com/FOGProject/fos/releases/tag/1.7.2) · [FOG 1.7.1](https://github.com/FOGProject/fogproject/releases/tag/1.7.1)

| Surface | Finding |
| --- | --- |
| Manifest and autoloading | The native plugin model, management page, base hook and autoloader bootstrap compare byte for byte. The original upper bound explains the 0.4.9 incompatibility. Both tested Cores discover the 0.4.10 namespace and registered hooks. |
| Inventory | The native Inventory class and registration endpoint compare byte for byte. Manufacturer, product, serial and both Other Tag field mappings still work. |
| API | Core 1.7.2 changes versioned data-layer responses and native authentication rules. The plugin's declared GET route and response body remained compatible. In the HTTP-only lab, Bearer returned the Core's 403 TLS requirement; HTTP Basic returned the plugin catalog using the normal authorization check. An anonymous read returned 401. On 1.7.1 a native Bearer token returned the same catalog. [Core API changes](https://github.com/FOGProject/fogproject/releases/tag/1.7.2) |
| iPXE and authorization | `IpxeBootMenu.php` compares byte for byte. Core calls `BootPin::imageInScope` for the signed-in operator before building the list, and checks image scope again in `setTasking`. The 1.7.2 changes in `BootPin` concern PIN-secret handling. The Core passes the mutable `ipxe` batch and host to `IPXE_EDIT`. Each `pathofimage<name>` entry starts with the native branch label, then `set imageID <id>`, followed by native chain parameters. This is an internal layout. [Official 1.7.2 iPXE source](https://github.com/FOGProject/fogproject/blob/383464faeec0b1a56f7a5ce05475d5047fd146df/packages/web/src/Boot/IpxeBootMenu.php) |

## Installed qualification

A fresh Debian 12 QEMU server ran the official FOG 1.7.2 installer with the release FOS channel, Apache, PHP-FPM 8.2 and MariaDB 10.11. A BIOS PXE client on a private VM link had a read-only test disk and synthetic SMBIOS inventory. The installer reported a storage-node move warning and could not import the stock post-init scripts automatically. The native script-store import succeeded after enabling the isolated storage account's local SFTP access. The ensuing boot and inventory used the stock FOS components. No official Core or FOS source changes were applied.

- FOG/FOS 1.7.2 passed native package staging and SHA-256 verification, discovery, activation with nine plugin schema steps, and loading of the management page and its native assets. No companion plugin was active.
- Quick Registration and Inventory booted FOS 1.7.2 and stored the synthetic SMBIOS identity in native Inventory. The native plugin runner resolved the manufacturer-bound model rule. The native host link and both Other Tags were verified.
- Native JSON preview, import and export passed. The API returned the configured codes to an authenticated caller. The native Deploy Image response contained the enabled matching test image, omitted the different-model and disabled test images, required manual selection and withheld the listing when authentication failed.
- Native replacement retained the catalog, rules, inventory, tags and audit data. Deactivation and uninstall reset the plugin state and schema counter and retained the underlying records. The task table stayed empty.
- On the isolated FOG 1.7.1 regression snapshot, the 0.4.9-to-0.4.10 native replacement preserved the plugin ID, catalog, previously collected FOS 1.7.1 inventory, tags and audit rows. The native web API and Deploy Image menu passed. The official files matched their baseline. The new manifest was present immediately after replacement; FOG refreshed the stored version after a PHP-FPM restart in this lab.

## Fixtures, package and release scope

The complete local PHP and JavaScript suites passed against both official source trees, including manifest bounds, native API route registration, authorization fixtures, discovery and native package staging. Both source matrices exercised a smaller native set of authorized image branches, the lookup-error fallback and a batch with renamed image-branch keys. The renamed layout preserved all supplied native branches and removed automatic selection in the recognized list. A missing list marker left the batch unchanged.

The runtime change is limited to the manifest version and upper bound. The lower bound stays at 1.7.1 and the plugin schema stays at nine steps. The published 0.4.9 package remains a 1.7.1 artifact. FOG 1.6.1 and versions beyond the declared range are unsupported. The isolated acceptance covered one BIOS PXE client. UEFI, physical hardware and actual deployment or capture were outside scope. Native site filtering was source-reviewed and exercised with a restricted set of native choices in fixtures. Installed tests checked authenticated listing, rejection of incorrect credentials and exclusion of disabled images.

The candidate archive contains 20 regular files. Its verified SHA-256 is `b8b4f2b32890592a861cd4e1b31c98140f89d78e463605f8a8751bcb55edd784`. Two independent Linux builds using Python 3.11.2 and zlib 1.2.13 match the archive used for qualification. Windows Python 3.15.1 with zlib-ng produced the same uncompressed tar bytes and a different gzip digest. The review archive is the qualified Linux artifact. The local confidentiality checks cover the worktree, Git history and final archive. Both workflows passed actionlint. The manual release workflow checks the qualified digest before bundling. Hosted Actions results are recorded in the release approval.

The [upstream architecture notes](ISSUE-2651.md) record the possible native hardware-model entity, manufacturer aliases, identification rules and host-to-model reference. The release makes no change to the plugin's model design.

**Recommendation.** Approve this candidate for a subsequent hosted CI run and release review. Release approval also requires successful hosted runs and a byte-for-byte package comparison.
