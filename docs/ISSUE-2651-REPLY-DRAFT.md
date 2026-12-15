> Draft for use after publication. Verify the repository link before sending.

Thank you for taking a look at the catalog. We’ve prepared the full Asset Management plugin as a standalone FOG 1.7.1 project. The source, schema and documentation are available at [fog-asset-management](https://github.com/placix/fog-asset-management).

The most relevant parts for a native model catalog are the schema and nine migrations, the manufacturer-aware rule matcher, and the Inventory integration. The matcher supports exact, prefix, suffix and contains rules. Exact matches take precedence, and conflicting matches at the winning priority stay ambiguous. Each stored rule is scoped to a manufacturer key through its SMBIOS aliases. The current schema uses one logical code per configured model and uses the existing Other Tag 2 for the assignment.

The schema and the optional Lenovo configuration show how multiple MTM rules can resolve one logical record. A native design could give that record its own stable ID and leave both Other Tags available for sites already using them. Firmware compatibility and validation would still come from fwupd and LVFS.