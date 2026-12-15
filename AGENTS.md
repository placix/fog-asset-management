# Asset Management development

This repository is the authoritative source for generic plugin development, including fixes, migrations, tests, packaging and releases. Keep the plugin independent of deployment environments. Integrators consume explicit, qualified versions and verify package digests.

Use synthetic fixtures and public device identifiers. Review the complete candidate and commit metadata before each commit. Run the confidentiality check described in CONTRIBUTING.md before committing or packaging. Keep local deny lists, logs, qualification records and credentials outside tracked content.

Prepare communication locally. Do not autonomously create or edit GitHub comments or open issues, pull requests or discussions. A request to change code or prepare a release does not authorize public communication. Remote pushes and public releases require explicit authorization for that action.

Reuse the native FOG UI components, layout and bundled framework. Prefer native utilities and public table options. Add plugin styles only for gaps the native UI cannot cover. Avoid parallel controls and dependencies on undocumented FOG markup. Verify layout on both supported FOG releases in light and dark modes and at narrow and wide viewport widths. Follow the conventions of the Bootstrap and DataTables versions bundled by FOG. Check opened, focused, selected and disabled controls in both themes and at narrow and wide widths. Reproduce suspected upstream defects on unmodified FOG before choosing a plugin-scoped fix. Keep browser regression tests for known layout failures and verify that UI changes preserve existing workflows.
