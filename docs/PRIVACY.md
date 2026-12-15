# Confidentiality review

The candidate was assembled from a source allowlist. It includes the complete generic plugin runtime and original license. The extraction excluded existing deployment metadata, operational configuration, raw inventory, GLPI data, old reports, existing screenshots, local paths and archives, and unrelated plugins. Test labels and model strings that resembled internal identifiers were replaced with synthetic values or illustrative Lenovo strings already published in the issue. Asset numbers in the documentation are fictional. The browser evidence was re-created from synthetic data in the loopback fixtures.

Before the initial commit, the candidate files and the decompressed package members were screened with Gitleaks 8.24.2 and a separate review of addresses, hostnames, file paths, identifier literals, fixture data and the exact archive contents. PNG screenshots were visually inspected and checked for metadata chunks. See [Release review](RELEASE-REVIEW.md) for the source provenance and approval gates. The public reviewer should still confirm business-specific terminology against the organization's confidentiality requirements.

## Final candidate

The final review covers reachable Git commits and reflogs, tracked source, documentation, tests, fixtures, CI and release workflows, example data, the five PNGs, and all 20 extracted archive members. Git object integrity and the local reference inventory were checked. The public commit identities use a generic contributor name and an example domain. The local repository has no remote or public tags. No system credentials, VM images, operational logs, raw inventory or local Git configuration belong in the repository export.
