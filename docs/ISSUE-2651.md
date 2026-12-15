# Hardware model classification for FOG Issue #2651

The [original discussion](https://github.com/FOGProject/fogproject/issues/2651#issuecomment-7729615538) proposed a shared model catalog as a possible foundation for per-model firmware policies. The [maintainer's reply](https://github.com/FOGProject/fogproject/issues/2651#issuecomment-7734457731) asked for the code or schema. This document maps those ideas to the extracted 0.4.9 implementation.

## Available in the plugin

- [Matcher and rule modes](../assetmanagement/src/Util/ModelMatcher.php) implement literal exact, prefix, suffix and contains matching, with exact precedence and explicit ambiguity for equally ranked rules targeting different codes.
- [Schema and migrations](SCHEMA.md) show how many rules share a logical model code and how manufacturer aliases group SMBIOS identities.
- [Native integration](ARCHITECTURE.md#native-fog-inventory) maps raw Inventory to an administrative model without changing the raw SMBIOS identity. The optional Deploy Image filter consumes the persisted administrative code.

## Clarifications and deviations

| Discussion shorthand | Behavior in 0.4.9 |
| --- | --- |
| A rule can be expressed using its reported model identifier. | Every stored rule references a manufacturer key. Inventory `sysman` must resolve to one of its aliases. The normal editor can infer the manufacturer from discovered inventory or an administrator can supply it. |
| Device Type and Internal Model are presented as separate fields. | The schema stores one configured `assetType.atCode` per classification. It serves as the internal model identifier. The example uses `Notebook` in the description because the schema has no separate category relationship. |
| Wildcards are written with asterisks. | The UI uses asterisks. Stored rules carry a bare pattern and explicit mode. |
| iPXE items can refer to an internal model. | The implemented hook filters the native Deploy Image list by enabled image name prefix `<code>_`. It uses persisted `other2`, not an arbitrary menu condition or immediate SMBIOS match. |
| Model definitions can be exchanged. | The management UI transfers the configuration as JSON. The REST extension only returns configured codes. |

## Possible native design

Consider a dedicated native model entity with a stable ID, display alias and rules. Maintain a distinct category reference if use cases require a narrower and broader hierarchy. A scoped native host/model association would let sites keep both Other Tags for existing purposes. Use the existing matcher as a starting point for deterministic evaluation and explicit unknown or ambiguous states. Native policy consumers could reference a resolved model ID for selection and reporting.

A model association only establishes organizational classification. It must never approve a firmware payload or substitute for compatible device identification, matching and validation by fwupd and LVFS.

## Maintainer feedback and possible native design

The maintainer identified the schema and the pure `ModelMatcher` as references for a native design. The matcher distinguishes an unresolved identifier from an ambiguous set of rules. The proposed native design would use a hardware-model entity with identification rules and manufacturer aliases. A reference from each host to its resolved model would keep both Other Tags available for local use. Core could use that reference to filter the Deploy Image list directly.

The current plugin continues to use Other Tag 1 for the asset number and Other Tag 2 for the configured type code. Its optional menu filter relies on `pathofimage<name>` in the `IPXE_EDIT` batch, an internal detail of `IpxeBootMenu`. The issue remains parked. Version 0.4.10 retains the existing plugin behavior. [Maintainer feedback](https://github.com/FOGProject/fogproject/issues/2651#issuecomment-7739842468)
