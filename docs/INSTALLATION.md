# Installation and administration

## Requirements

Use official [FOG 1.7.1](https://github.com/FOGProject/fogproject/releases/tag/1.7.1) or [FOG 1.7.2](https://github.com/FOGProject/fogproject/releases/tag/1.7.2) with the matching FOS release. Asset Management 0.4.10 supports this version range. FOG 1.6.1 is unsupported. Use FOG's supported PHP stack with PDO MySQL and InnoDB. The plugin uses native plugin discovery, the router, permissions, the database connector, the asset-serving path and optionally FOGPluginRunner. It has no Composer runtime dependencies.

## Install

1. Back up the target FOG database and existing plugin directory. Enable Plugin System in native FOG if needed. Use a FOG administrator account.
2. Build the archive with `python scripts/package.py` or obtain the approved release archive. Check the SHA-256 sidecar through a trusted channel, for example `sha256sum -c assetmanagement-0.4.10-fog171-172.tar.gz.sha256`.
3. In Plugin Management, choose the native archive upload action, review the slug `assetmanagement` and version, then confirm. The upload places the package under FOG's configured external `FOG_PLUGIN_DIR`. Native upload requires `FOG_PLUGIN_UI_INSTALL_ENABLED` and write access to the plugin directory through the upstream `bin/fog-plugin-uploads.sh enable` mechanism. Use `bin/fog-plugin-uploads.sh disable` after uploads if required by local policy. For administrator-managed installation, stage the verified `assetmanagement/` directory there with web read access and appropriate ownership. Ensure FOG serves its JavaScript through the native external-plugin asset path.
4. Discover, install and activate through native Plugin Management. Installation applies the nine schema steps. Verify that Asset Management appears, the catalog is empty on a clean install and both scripts load. Check the validation matrix before enabling optional automation or PXE filtering.

## Configure and use

Grant `fogassetmanagement.view` for the UI and catalog API and `fogassetmanagement.manage` to trusted administrators who change configuration. Inventory access also requires `host.view`. Manual tag and reconciliation writes also require `host.edit` within the caller's host scope. Mutations use the native CSRF and role checks. Configure the plugin for sites where the Other Tag fields can be used as described in the [architecture](ARCHITECTURE.md).

- **Assets** searches asset numbers and hostnames, filters by internal code, and opens native Host Management. **Edit tags** preserves string values including leading zeros. Review missing or duplicate inventory in native FOG first.
- **Device Types & Models** manages configured codes and model associations. Select discovered models or enter one identification rule per line. Enter or review the manufacturer when required. For wildcard changes, review the affected models, conflicts and future matches, then explicitly confirm. Use Advanced for manufacturer aliases and alternate SMBIOS sources.
- **Reconciliation** previews a bounded list of up to 100 hosts. Select rows to apply and explicitly approve any replacement of an existing differing value. Refresh an expired or stale preview. With the optional native FOGPluginRunner enabled on the master node, the scheduled task handles empty tags in batches of 100. Its requested interval is 60 seconds after completion, subject to runner scheduling and backlog.
- **Import / Export** transfers catalog JSON, including rules, manufacturer aliases, descriptions and expected capacities. Export the existing catalog before importing. Preview and confirm the merge. Merge is the default and conflicting definitions require explicit approval to overwrite. Restore replaces the entire catalog after review. Import changes configuration atomically and leaves inventory tags in place. JSON formats 1 and 2 are accepted, and exports use format 2. File limit is 1 MiB and the combined definitions limit is 2,000. The [example](../examples/README.md) can be explicitly imported on a disposable install.
- **PXE filtering** is disabled by default. Enable it from the plugin's PXE settings only after checking the native Deploy Image menu in the intended environment. See the [selection and fallback rules](ARCHITECTURE.md#pxe-filtering).

## Upgrade and rollback

Back up the plugin and database, export the catalog, and schedule a maintenance window. Use native upload with the same slug `assetmanagement` and review the reported replacement. Use Plugin Management to apply pending schema steps and restore the intended activation state. Preserve the existing plugin row and `pSchema`. Check permissions, catalog revision and a synthetic host before resuming automation. A package for a different slug needs a separate migration plan.

For code rollback use the previously verified package only when it is compatible with the applied schema. Restore the matching backup using the site's approved database restore procedure if schema rollback is needed. Avoid rolling back unrelated FOG data.

## Deactivate and uninstall

Disable PXE filtering if enabled, then deactivate and uninstall in Plugin Management. Verify the hooks, API and scheduled task are inactive. The plugin's Uninstall method preserves its tables, audit history, PXE setting and native Inventory tags. Archive software separately if required and retain backups. Review every dependent use of the tags before making any separate data-removal decision.
