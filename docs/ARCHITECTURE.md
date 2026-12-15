# Architecture and interfaces

## Catalog and matching

The PHP types in `assetmanagement/src` use the `FOG\Plugins\AssetManagement` namespace. `AssetManagementManager` declares ordered FOG migrations. `Repository` handles catalog and scoped inventory persistence, previews, transactions, auditing and the runner cursor. `ModelMatcher` evaluates a catalog without a FOG database connection. `AssetManagementManagement` implements the admin UI and table handlers. The two JavaScript files integrate with native DataTables and the FOG submit controller.

The current data model stores one configured entity in `assetType` for each internal code. Its alias is the friendly model label and its description may describe a category. Rules point to that same code. A distinct normalized table for a device category such as Notebook and its associated models would be a future design change.

Each rule requires a manufacturer key and a source field. Manufacturer aliases resolve the normalized `sysman` value to a key. The ordinary editor uses `sysproduct`, and advanced rules can use `sysversion` or `mbproductname`. The matcher trims input, collapses Unicode whitespace runs to single spaces and applies PHP `strtoupper`. That uppercase conversion provides ASCII case normalization. Invalid UTF-8 or non-string input returns `unmatched/invalid_inventory`. Unknown manufacturer aliases give `unmatched/unknown_manufacturer`. A known manufacturer with no qualifying rule gives `unmatched/no_matching_rule`.

| Editor syntax | Stored mode | Meaning |
| --- | --- | --- |
| `20N5S4430H` | `exact` | Equal to the normalized literal |
| `20N5*` | `prefix` | Starts with the literal |
| `*S7010` | `suffix` | Ends with the literal |
| `*S7010*` | `contains` | Contains the literal |

Portable JSON and DB records store the literal without the stars plus `mode`. Wildcard literals require at least four characters after normalization. Embedded or repeated wildcards outside the four supported forms are rejected. The modes use literal comparison. Exact matches rank above every wildcard, and all wildcards tie. Rule length, source-field order and insertion order confer no priority. Multiple winners with the same code resolve that code. Equally ranked winners with different codes return `ambiguous/conflicting_rules`. Validation and the editor also reject certain conflicting catalog entries before persistence. Unmatched and ambiguous rows receive no automatic assignment.

## Native FOG Inventory

The plugin joins `hosts.hostID` to `inventory.iHostID` and uses the existing Inventory rows. The detected SMBIOS fields and the administrative tags are two distinct sets of data.

| Purpose | FOG Inventory/API property | SQL column |
| --- | --- | --- |
| Hardware manufacturer | `sysman` | `iSysman` |
| Product identifier | `sysproduct` | `iSysproduct` |
| System version | `sysversion` | `iSysversion` |
| Board product | `mbproductname` | `iMbproductname` |
| Physical asset number, Other Tag 1 | `other1` | `iOtherTag` |
| Assigned internal code, Other Tag 2 | `other2` | `iOtherTag1` |

The matcher leaves raw SMBIOS values intact. The UI can explicitly edit both tags. Reconciliation targets Other Tag 2, skips inconsistent inventory and automatically fills only blank values. Manual replacement depends on a reviewed preview, authorization, catalog revision and inventory fingerprint. Existing authorizations and write conditions apply independently of the catalog match. Native Inventory refresh and the plugin's bounded background reconciliation are eventually consistent. The plugin's Assets grid supplies the tag and model view. The optional native Hosts-grid enhancement requires separate core work and is outside this package.

## API and hooks

Authenticated `GET /ext/fogassetmanagement/device-types` under the FOG API base requires `fogassetmanagement.view`. It returns a global configured code registry ordered by code, including unused codes. A response has `protocol` (1), `source` (`fogassetmanagement`), `data` (objects each with `code`) and `recordsTotal`. The upper bound is 2,000 codes. Errors return the applicable 401, 403 or 500 with a small `code` response. This route has no write method and exposes no host inventory. Native inventory API access uses FOG's own permissions and the properties above. The web UI's form and table requests are management-session interfaces.

| Integration | Purpose |
| --- | --- |
| `MAIN_MENU_DATA` and `SUB_MENULINK_DATA` | Asset Management navigation |
| `PERMISSION_REGISTRY_DATA` | View and manage actions |
| `API_PLUGIN_ROUTES` | Authenticated configured-code endpoint |
| `PAGE_JS_FILES` | Native JavaScript loader |
| `IPXE_EDIT` | Optional modification of the native image list |
| FOGPluginRunner | Bounded periodic reconciliation |

Discovery uses the native manifest and plugin class loader. The slug is `assetmanagement`, while the established page node, route segment and permission prefix are `fogassetmanagement`. Preserve both identities. Native discovery can expose ambiguous short names when several plugins define a class named `Repository`. This code uses fully qualified names, and the standalone source checks cover loading this plugin alone. Test additional plugin combinations independently.

## PXE filtering

Enable `FOG_ASSET_PXE_DEVICE_TYPE_FILTER` and native `FOG_IMAGE_LIST_MENU` to apply the registered host's known Other Tag 2 value to the native Deploy Image list. For example, an enabled image named `T580_Lab` matches `T580` with a case-sensitive `T580_` prefix. If the host is unknown, the tag or inventory is missing or ambiguous, the code is unrecognized, or there are no matching images, the hook shows the native list of images already authorized for the operator with an explanation and requires a manual selection. It leaves scheduled task output and multicast batches alone. The filter only reduces the authorized native image choices. FOG retains deployment authorization and task creation. Native authentication and task authorization govern the subsequent path.

Optional consumers may query the code registry or read permitted Inventory tags. Expected RAM and disk capacities are administrative metadata. This plugin neither delivers firmware policy nor changes FOS. Firmware compatibility and validation remain the responsibility of fwupd and LVFS.

The native `IPXE_EDIT` batch uses internal `pathofimage<name>` branch keys. When the expected
branch layout is unavailable, the fallback preserves the native branches and requires manual
selection in a recognized image list. A batch without a list marker passes through unchanged.
