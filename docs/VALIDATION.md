# Validation

Validation date **15 December 2026**. Plugin 0.4.9 targets FOG and FOS 1.7.1. The source reference was the untouched official FOG commit `c7eb48301daaa9f69d4614d06c643a12f0590fd2`. Native source tests use a fixture harness and load production FOG declarations, router code, hooks or front-end assets as applicable. They do not start a FOG server or run custom companion plugins.

| Check | Result and scope |
| --- | --- |
| Source integrity | All 19 runtime files and the original license are byte-identical to the existing release baseline. |
| Packaging | The allowlisted archive passed the original validator, byte comparison and Phar verification. Two local builds produced identical SHA-256 digests. Native FOG accepted staged first upload and replacement in an isolated external plugin directory. |
| Schema and lifecycle | SQLite and fresh MariaDB 10.11.19 fixtures exercised schema initialization and data preservation, lifecycle, reconciliation and concurrent changes. The test manager uninstall leaves data intact. |
| Model catalog and resolution | Verified type and alias configuration, all four rule modes, exact precedence, ambiguity and unknown handling, wildcard preview, persisted associations and the optional Lenovo JSON round trip. |
| Host integration | Verified native field maps and links, scoped queries, protected existing values, leading zeros, reconciliation and stale-write handling. |
| API and dispatch | Verified native route declaration, configured-code response, installed plugin declarations, native table dispatcher and scoped fixture requests. |
| PXE | Verified feature toggle and native menu generation including known-model selection, unknown-model fallback, manual choose and unchanged task/multicast batches in fixtures. |
| Web UI and transfer | Chromium fixtures exercised the actual plugin screens, native JavaScript contracts, content policy, role controls, tag editing, import/export, wildcard review and mobile table layout. |
| Core compatibility | Native discovery, namespaces, scripts and permissions passed against official 1.7.1 source without companion plugins. Core emitted dynamic property deprecation notices under PHP 8.3 during some fixture cases. |
| GitHub Actions | Workflow prepared for PHP 8.2 and 8.4. Local fixtures ran with PHP 8.3.36 on Windows. The separate MariaDB tests ran with PHP 8.2.36 on Debian. The hosted workflow has not run. |

## Screenshots

These show the actual plugin UI using stock FOG JavaScript and synthetic fixture inventory. The surrounding navigation is provided by the loopback test page.

- [Asset table and Host Management links](screenshots/assets.png)
- [Device types, hardware models and identification rules](screenshots/models.png)
- [Wildcard preview and model resolution](screenshots/resolution.png)
- [Import and export](screenshots/import-export.png)
- [PXE image filtering setting](screenshots/pxe-settings.png)

## Installed-server acceptance still required

On an isolated official FOG/FOS 1.7.1 installation, exercise native plugin activation, deactivation and database initialization through the installed UI and verify that the assets resolve through the web server. Exercise a guarded upload and direct upgrade with persistent data, followed by deactivation and uninstall. Verify actual login and permissions, cross-site access, the API with a scoped token, settings, and plugin runner scheduling. Compare the official FOG files and FOS artifacts before and after the installation. Exercise iPXE with synthetic hosts and confirm that menu choices still reach the existing native authorization boundary. Full system qualification requires an isolated stock server and boot client. No deployment, image write, firmware action or real-site test was performed.
