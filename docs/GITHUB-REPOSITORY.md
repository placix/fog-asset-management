# GitHub repository setup

**Repository** `placix/fog-asset-management`

**Description** Asset management plugin for FOG Project with SMBIOS model classification, native inventory tags, and optional iPXE image filtering.

**Topics** `fog-project`, `fog-plugin`, `asset-management`, `hardware-inventory`, `smbios`, `ipxe`, `php`

After approval, use the reviewed commit for the repository's initial public branch and the `v0.4.9` release. Run **Prepare release candidate** on the approved ref. It reuses CI and verifies the checksum before bundling the native upload archive and release notes. The workflow has read-only repository permissions and yields an Actions artifact. Prepare a GitHub release draft with the exact package, checksum, and [release notes](RELEASE-NOTES-0.4.9.md). Compare the artifact against the qualification digest and obtain final approval before publishing. See [GitHub release management](https://docs.github.com/en/repositories/releasing-projects-on-github/managing-releases-in-a-repository).
