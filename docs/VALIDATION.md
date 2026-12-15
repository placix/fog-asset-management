# Validation

**15 December 2026.** The release target is official FOG **1.7.1** with FOS **1.7.1**. The official installer ran from commit `c7eb48301daaa9f69d4614d06c643a12f0590fd2` in an isolated Debian 12 QEMU server with Apache, PHP-FPM 8.2, MariaDB 10.11.19 and native schema 554. A separate BIOS PXE client booted official iPXE and FOS over a private VM link. HTTP was the only exposed web service. The client had no writable disks, and no deployment, capture, multicast or firmware task ran.

## Installed-server checks

| Check | Result |
| --- | --- |
| Native package installation | The native management session accepted the 0.4.9 archive, showed its SHA-256, staged it and committed it. Initial activation created the plugin schema and recorded nine steps. The catalog started empty. |
| Discovery and namespace | The official autoloader loaded the page, manager and hooks. The installed web tier served the external plugin JavaScript. No organization-specific companion plugin was installed or activated. |
| FOS hardware inventory | The official Quick Registration and Inventory path stored synthetic SMBIOS values `LENOVO` and `20N5S4430H` in native Inventory. |
| Automatic model resolution | The native FOGPluginRunner resolved the real FOS row to `T590`. The match used the Lenovo manufacturer alias and `20N5*`. The raw SMBIOS values were preserved. |
| Native Host and Other Tags | The host detail route was reachable. Editing its asset number via the plugin persisted `ASSET-00001` to Other Tag 1 and preserved `T590` in Other Tag 2. |
| iPXE filter | The final package's native Deploy Image listing displayed only the enabled matching test image. It omitted a different model and a disabled image, and required manual selection. No image was selected. |
| Import and export | The administrator imported the optional Lenovo JSON through native preview and confirmation. Export returned both type codes and all four rules. |
| API | A native Bearer token returned configured codes. The same read without authentication returned HTTP 401. |
| Upgrade and data integrity | The final archive replaced the installed 0.4.9 through native upload and upgrade. The export, native host and Inventory tags, rules and audit counts were preserved. |
| Deactivation and uninstall | Native actions reset activation, installed state and the schema counter. Catalog, audit and Inventory remained present. The task table stayed empty. |
| Official components | The installed Core PHP/JS files and the FOS kernel/init hashes matched the pre-plugin baseline at the end of the run. |

The initial guest disk filled during stock schema initialization. Expanding it and using a fresh disposable database allowed the official installation to complete. The initial storage script import also required the cloud guest to permit the FOG storage service to use its own local SFTP endpoint. The restriction remained specific to the service account and private lab address. The native **Import from the master node** action imported the stock scripts before successful FOS inventory. No FOG or FOS source modifications were applied.

## Automated checks

| Check | Scope |
| --- | --- |
| PHP and JavaScript suite | 1,060 passing checks on the final package, including model resolution, role and CSRF fixtures, the administrative UI, transfer, API, core discovery, package reader and native package staging. Some upstream Core PHP 8.3 fixtures emitted dynamic-property deprecation notices. |
| Matching and fallback | Fixtures cover exact, prefix, suffix and contains syntax, normalization, manufacturer boundaries, exact priority, cross-code ties, unknown models and conflict previews. Live inventory acceptance used a Lenovo prefix. Native iPXE fixtures verify that filtered and fallback lists preserve the authorized native choices. |
| MariaDB | Separate fresh databases passed persistence, lifecycle, reconciliation and concurrent import tests. SQLite fixtures also passed. |
| Browser | Chromium-based loopback fixture exercised real plugin pages, native FOG JavaScript, responsive views, policies and form flows. The test waits for DataTables initialization before using its API after navigation. |
| Build and workflows | Two local builds produced identical bytes. Both workflows passed actionlint. GitHub-hosted CI has not yet run. |
| FOG 1.6.1 | Ran the official 1.6.1 native manifest compatibility check. It refused this version because 1.7.1 is required. No operational compatibility is claimed. |

## Screenshots

The committed screenshots were captured from the unchanged UI using native FOG JavaScript and synthetic fixture inventory:

- [Assets and Host Management links](screenshots/assets.png)
- [Device types, hardware models and identification rules](screenshots/models.png)
- [Wildcard preview and model resolution](screenshots/resolution.png)
- [Import and export](screenshots/import-export.png)
- [PXE image filtering setting](screenshots/pxe-settings.png)

The installed-lab acceptance covers one BIOS client and an administrator. UEFI and physical hardware, installed delegated multi-site accounts, and operating deployments remain outside the observed matrix. Native authorization tests and synthetic restricted image branches cover the relevant permission boundaries at fixture level.
