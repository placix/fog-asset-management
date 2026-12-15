# Database schema

The [manager's schema array](../assetmanagement/src/Managers/AssetManagementManager.php) is the authoritative executable SQL. The table definitions below describe the final schema after all nine steps. All five plugin tables use InnoDB, `utf8mb4` and `utf8mb4_bin`. Columns are required unless stated otherwise.

| Table | Columns and constraints |
| --- | --- |
| `assetType` | `atID INTEGER AUTO_INCREMENT PRIMARY KEY`, `atCode VARCHAR(64) UNIQUE`, `atAlias VARCHAR(255)`, `atDescription TEXT`, `atExpectedRamGiB DECIMAL(12,3) NULL DEFAULT NULL`, `atExpectedDiskGB DECIMAL(12,3) NULL DEFAULT NULL` |
| `assetManufacturer` | `amKey VARCHAR(64) PRIMARY KEY`, `amNames TEXT` (JSON array of aliases) |
| `assetRule` | `arID INTEGER AUTO_INCREMENT PRIMARY KEY`, `arManufacturer VARCHAR(64)`, `arSource VARCHAR(32)`, `arMode VARCHAR(8)`, `arPattern VARCHAR(255)`, `arType VARCHAR(64)` |
| `assetState` | `asID INTEGER PRIMARY KEY`, `asRevision INTEGER`, `asCursor INTEGER DEFAULT 0` |
| `assetAudit` | `aaID INTEGER AUTO_INCREMENT PRIMARY KEY`, `aaTime DATETIME`, `aaActor VARCHAR(64)`, `aaAction VARCHAR(32)`, `aaDetail TEXT` |

Logical references `assetRule.arManufacturer → assetManufacturer.amKey` and `assetRule.arType → assetType.atCode` are validated by the catalog, with no SQL foreign keys. Native FOG owns `hosts` and `inventory`. An inventory tag may contain arbitrary manually entered text. The operations that depend on a known code check it against the catalog. There is no plugin-owned copy of Inventory. `assetState` has singleton ID 1. Its revision protects concurrent catalog changes and its cursor bounds reconciliation traversals. `assetAudit` records administrative changes and should be treated as operational data.

| Step | Migration |
| --- | --- |
| 1 | Create `assetType` with the ID, code, alias and description fields. |
| 2 | Create `assetManufacturer`. |
| 3 | Create `assetRule`. |
| 4 | Create `assetState`. |
| 5 | Insert the singleton revision row if absent. |
| 6 | Create `assetAudit`. |
| 7 | Insert disabled `FOG_ASSET_PXE_DEVICE_TYPE_FILTER` in native `globalSettings` if absent. |
| 8 | Add nullable expected RAM in GiB. |
| 9 | Add nullable expected disk capacity in decimal GB. |

FOG records the applied step count in `plugins.pSchema`. Append future migrations and preserve the existing step order. On upgrades, retain the native row and apply pending steps as described in [Installation](INSTALLATION.md). Preserve the native inventory tags, settings and catalog data on uninstall.
