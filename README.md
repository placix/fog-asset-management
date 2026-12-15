# FOG Asset Management

FOG Asset Management classifies registered computers using the SMBIOS data already collected by FOG. Administrators maintain a catalog of logical models and rules, manage physical asset numbers, and review how inventory resolves. Optional filtering narrows FOG's native Deploy Image menu using the assigned model code.

This standalone baseline retains plugin version **0.4.9** and targets **FOG and FOS 1.7.1**. See the [validation report](docs/VALIDATION.md) for the distinction between fixture results and installed-server qualification.

- Manage logical models, aliases, manufacturer aliases, identification rules and optional RAM/disk expectations.
- Preview reconciliation and protect existing manual assignments. Link directly to the native host record.
- Transfer the configuration as JSON and query configured codes through the authenticated read-only API.
- Use the plugin on its own with native FOG services. No additional plugin is declared as a requirement.

[Install and operate](docs/INSTALLATION.md) · [Matching, architecture and API](docs/ARCHITECTURE.md) · [Database schema](docs/SCHEMA.md) · [Develop and release](CONTRIBUTING.md) · [FOG Issue #2651](docs/ISSUE-2651.md)

The [Lenovo example](examples/README.md) is optional. Release clearance and source provenance are recorded in the [release review](docs/RELEASE-REVIEW.md) and [confidentiality review](docs/PRIVACY.md).

[Release notes](docs/RELEASE-NOTES-0.4.9.md) · [License review](docs/LICENSE-REVIEW.md) · [Release readiness](docs/RELEASE-READINESS.md)
