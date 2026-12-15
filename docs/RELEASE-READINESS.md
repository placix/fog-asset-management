# 0.4.9 release readiness

Qualification used starting commit `f62e0e5` on **15 December 2026**. The candidate retains version 0.4.9 and the nine existing schema steps. The first public release includes a targeted correction to the PXE menu filter. It now consumes only image branches authorized by native FOG, including when falling back to the full native set. Native authorization still controls task creation.

## Supported and assessed versions

| Version | Assessment |
| --- | --- |
| Official FOG 1.7.1 and FOS 1.7.1 | Release target. Stock FOG was installed in an isolated Debian 12 VM with schema 554, MariaDB 10.11 and PHP-FPM 8.2 over HTTP. The FOS client and official iPXE ran on a separate private VM link. See the [validation record](VALIDATION.md) for precise results. |
| Official FOG 1.6.1 | Unsupported. Its native manifest checker was run against this package's manifest and refused it because it requires 1.7.1. No installation or compatibility override was attempted. |
| Other FOG/FOS versions | Unqualified. Declared bounds remain 1.7.1. |

## Candidate artifacts

- Native upload archive `assetmanagement-0.4.9-fog171.tar.gz` and matching SHA-256 sidecar. Two local builds produced identical bytes. Digest `3eae2d6f0f381733e08d8821250c91807bac487e37a1588e6962437da9374968`.
- [Release notes](RELEASE-NOTES-0.4.9.md), [GitHub description and topics](GITHUB-REPOSITORY.md) and [Issue #2651 reply draft](ISSUE-2651-REPLY-DRAFT.md).
- [CI](../.github/workflows/ci.yml) and [manual release preparation](../.github/workflows/release.yml), both checked with actionlint. The release workflow bundles approved inputs as an Actions artifact and has read-only repository permissions. Hosted Actions execution is pending.

## Review and approval

The [license review](LICENSE-REVIEW.md) identifies the original MIT notice, the FOG GPLv3 reference source and external dependencies. The runtime comparison checked 19 plugin files against 802 official PHP and JavaScript files and found no matching blocks at its comparison threshold. Obtain written authorization from the rights holder for the full contribution set and any required organizational or legal approval. Retain the existing notice.

The [confidentiality review](PRIVACY.md) covers the candidate and Git history, documentation, tests, examples, screenshots, package and workflows. Release artifacts exclude the lab environment, credentials, operational logs and data. A data owner must approve the public material before it leaves the organization.

**Recommendation.** Hold public distribution pending the rights-holder approval and final owner review of the validation evidence and candidate digest. Run hosted CI on the approved ref before publishing the release package. Publish and send the upstream reply only under the maintainer's explicit authorization.
