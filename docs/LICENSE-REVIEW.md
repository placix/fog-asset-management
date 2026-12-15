# License and release clearance for 0.4.9

## Source and notices

The extracted project carries [its original MIT notice](../LICENSE), copyright 2026 FOG Asset Management contributors. The native archive includes that complete notice. The extracted version and runtime are tied to the release baseline by the verified package digest recorded in [Release review](RELEASE-REVIEW.md). The initial standalone commit records the extraction. It supplies no evidence about the identity or authorization of every original contributor.

| Material | Provenance and disposition |
| --- | --- |
| `assetmanagement/config` and `assetmanagement/src` | Extracted plugin manifest, manager and schema, hooks, UI, matcher, persistence, inventory reconciliation and route code. They use the official FOG APIs. |
| `assetmanagement/js` | Extracted plugin JavaScript integrating with the JavaScript supplied by the administrator's FOG installation. No library bundle is included. |
| `tests` and `examples` | Extracted and sanitized fixtures plus standalone verification and examples. The native-source suites execute public upstream FOG declarations, assets and the harness in a separately obtained checkout. |
| `scripts`, `docs` and `.github` | Standalone packaging, validation, release preparation and project documentation. CI actions run externally. |
| Screenshots | Captured from synthetic fixture inventory using the plugin and FOG UI assets. Review any upstream branding and confirm the right to redistribute these screenshots as part of release clearance. |

No file identified as a copied FOG Core source file is shipped in this package. Native API names, schema bindings, UI method calls and lifecycle callbacks are used for interoperability. The code review and text comparison can flag matching code regions for investigation. They cannot establish original authorship or rule out adapted snippets. Obtain the contribution records or a written confirmation from the organization that controls the original implementation. If copied upstream code is identified, document its source, preserve the applicable notices and determine the resulting distribution terms before shipping.

## Dependencies

| Dependency | Used for | Distribution |
| --- | --- | --- |
| [FOG 1.7.1](https://github.com/FOGProject/fogproject/blob/c7eb48301daaa9f69d4614d06c643a12f0590fd2/LICENSE) | Runtime hosting, plugin loader, native interfaces and optional runner. | Upstream GPLv3. Supplied by the installation. |
| [FOS 1.7.1](https://github.com/FOGProject/fos/releases/tag/1.7.1) | Booted inventory client. | Separate upstream distribution containing multiple components and notices. No FOS payload in this archive. |
| [PHP 8.x](https://www.php.net/license/3_01.txt), PDO and [MariaDB Server](https://mariadb.com/kb/en/mariadb-license/) | PHP runtime and persistent data. | PHP License 3.01 for the tested PHP releases. MariaDB Server GPLv2. Supplied by the installation. |
| [Python](https://docs.python.org/3/license.html), [Node.js](https://github.com/nodejs/node/blob/main/LICENSE) and [Chromium](https://chromium.googlesource.com/chromium/src/+/main/LICENSE) | Build, fixture and optional browser tooling. | PSF terms, MIT plus component notices, and BSD-style plus component notices, respectively. The local browser run uses separately installed Google Chrome under its own distribution terms. None of these tools is bundled. |
| [Checkout](https://github.com/actions/checkout/blob/v4/LICENSE), [Setup Python](https://github.com/actions/setup-python/blob/v5/LICENSE), [Setup Node](https://github.com/actions/setup-node/blob/v4/LICENSE), [Setup PHP](https://github.com/shivammathur/setup-php/blob/v2/LICENSE), [Upload Artifact](https://github.com/actions/upload-artifact/blob/v4/LICENSE) and [Download Artifact](https://github.com/actions/download-artifact/blob/v4/LICENSE) | GitHub-hosted CI and release preparation. | MIT for the action implementations. Consumed on GitHub and excluded from the archive. |

The archive includes no Composer or npm dependencies. Retain the component notices of upstream distributions if their files are later included in anything that is redistributed.

## Approval recommendation

Keep the existing license and notice. Before the first public release, obtain written approval from the original rights holder or authorized organizational representative covering employee and contractor contributions, the approved public maintainer account and license, and permission to publish the complete candidate and its documentation. Resolve any contributor or third-party rights questions against the original contribution records. Retain the approval outside the public repository. Where source provenance stays unresolved, hold the release for a review by the organization's legal or open-source approval contact.

For a proposed FOG Core contribution, identify the individual portions and their authorship, preserve the MIT notice where required, and submit under the upstream project's contribution and licensing rules after approval. MIT terms can be compatible with GPLv3 for independently authored, eligible code. That compatibility does not grant rights to publish someone else's implementation or determine the license of a combined work. Confirm the upstream maintainers' preferred design, attribution and contribution process before submitting. [GNU GPLv3 compatibility guide](https://www.gnu.org/licenses/quick-guide-gplv3.pdf#page=4) · [SPDX MIT notice](https://spdx.org/licenses/MIT.html)
