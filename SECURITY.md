# Security

Report vulnerabilities privately through GitHub private vulnerability reporting once the project is public and the channel is enabled. Until then, contact the project maintainer privately. Include the plugin and FOG versions, the affected interface and sanitized reproduction details. Keep live credentials, exports and real host identifiers out of reports.

Plugin version 0.4.10 supports FOG 1.7.1 and 1.7.2. FOG 1.7.2 requires HTTPS for Bearer tokens on its versioned API by default. Use native role, host scope and CSRF controls. Review any role grants and Other Tag usage before enabling reconciliation. Firmware and deployment authorization are outside the responsibility of Asset Management.