> Draft for use after publication. Verify the repository link before sending.

Thanks for asking for the schema and source. We've prepared the full Asset Management plugin for FOG 1.7.1. The schema, matching code, and a small Lenovo example are available in [fog-asset-management](https://github.com/placix/fog-asset-management).

A few details clarify the earlier description. Each stored rule is scoped to a manufacturer key, resolved through aliases of SMBIOS `sysman`. Rules can use `sysproduct`, `sysversion` or `mbproductname`. The matcher supports literal exact, prefix (`20N5*`), suffix (`*S7010`) and contains (`*S7010*`) rules. Exact wins over wildcards. Equally ranked matches pointing at different codes remain ambiguous. The schema stores a single configured type code as the internal model identifier. The friendly alias is a separate field. A category such as Notebook can be expressed in the description in this plugin.

Other Tag 1 (`other1`, `iOtherTag`) records the physical asset number. Other Tag 2 (`other2`, `iOtherTag1`) stores the assigned internal model code. Matching preserves the detected SMBIOS fields. The optional native Deploy Image filter uses the stored Other Tag 2 code to select enabled images with the matching `<code>_` name prefix. The configuration import and export are management UI functions. The authenticated plugin API exposes configured codes.

The model and rule tables plus the deterministic resolution behavior may be useful for a native FOG catalog. A separate native model reference could leave both Other Tags available for existing local uses. Any future firmware policy would still need fwupd and LVFS to validate compatibility and select an applicable payload.
