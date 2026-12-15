# Provenance, privacy and license review

## Source and changes

The source is the current Asset Management 0.4.9 implementation. The 19 runtime files and original MIT notice were verified byte for byte against the existing 20-file package whose SHA-256 is `30e84c77e87b6f3fa93eb26961c5702ea1af2eae11934fece4db50f406fcf01b`. The input did not expose a Git commit for the component, so the verified archive digest is the provenance anchor.

The manifest, schema, native permission names and migration order are unchanged. During final qualification, two runtime files were corrected so the PXE filter only consumes the image branches authorized by native FOG. The baseline digest above identifies the extracted source, and the final candidate has its own checksum. The extraction replaces organization-specific instructions and package paths, retains the low-level synthetic fixture, adds public Lenovo import data, and substitutes neutral or public identifiers in representative tests. The test that directly loads a separate internal consumer was excluded. The independent build retains the original package validator and updates its default input path. Native package and example checks supplement the upstream source and existing fixture tests.

The inclusion list covers runtime, original license, relevant tests and fixtures, development configuration, scripts and new docs. Historical reports, audits, database exports, production configuration and screenshots, installer bootstrap code, third-party tools, and archived internal packages were outside the inclusion list. The locally built release package holds only the 20 allowlisted files.

## License review

The source supplied an MIT license with a 2026 contributors notice. It is preserved in the repository and copied intact into the package. The scoped source review identified custom PHP and JavaScript calling upstream APIs and tests loading a separate official reference checkout. The package carries no FOG Core source, FOS binaries, Composer dependencies or third-party JavaScript bundles. The PHPStan configuration is development-only. The official FOG release carries a GPLv3 license. [FOG 1.7.1 license](https://github.com/FOGProject/fogproject/blob/c7eb48301daaa9f69d4614d06c643a12f0590fd2/LICENSE)

Proposed licensing is to retain MIT for independently authored plugin code after confirming ownership and contribution authorization. MIT notice terms can coexist with GPLv3 when eligible MIT code is incorporated into upstream FOG. An authorship or derivation review must identify any copied upstream implementation and preserve its required notices and terms. The existing notice and API usage do not by themselves establish the rights to release the complete plugin. [GNU license compatibility guidance](https://www.gnu.org/licenses/quick-guide-gplv3.pdf#page=4)

## Release gates

Obtain the rights holders' confirmation for public distribution and approval of the license proposal. Review the recorded installed-server acceptance on isolated stock FOG/FOS 1.7.1 and the clean snapshot. Run hosted CI on the approved ref before publication. The intended maintainer must authorize repository creation, external pushes, releases and the issue reply separately.

See the [license and dependency review](LICENSE-REVIEW.md), [confidentiality review](PRIVACY.md) and [final readiness assessment](RELEASE-READINESS.md).
