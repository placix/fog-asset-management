<?php
namespace FOG\Plugins\AssetManagement\Managers;

class AssetManagementManager extends \FOG\Base\FOGManagerController
{
    public $tablename = 'assetType';

    public function createSql()
    {
        return $this->schema()[0];
    }

    /** Ordered append-only migrations; FOG tracks the count in plugins.pSchema. */
    public function schema()
    {
        $tail = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin';
        return [
            'CREATE TABLE IF NOT EXISTS assetType (atID INTEGER AUTO_INCREMENT PRIMARY KEY,
                atCode VARCHAR(64) NOT NULL UNIQUE, atAlias VARCHAR(255) NOT NULL, atDescription TEXT NOT NULL)' . $tail,
            'CREATE TABLE IF NOT EXISTS assetManufacturer (amKey VARCHAR(64) PRIMARY KEY, amNames TEXT NOT NULL)' . $tail,
            'CREATE TABLE IF NOT EXISTS assetRule (arID INTEGER AUTO_INCREMENT PRIMARY KEY,
                arManufacturer VARCHAR(64) NOT NULL, arSource VARCHAR(32) NOT NULL,
                arMode VARCHAR(8) NOT NULL, arPattern VARCHAR(255) NOT NULL, arType VARCHAR(64) NOT NULL)' . $tail,
            'CREATE TABLE IF NOT EXISTS assetState (asID INTEGER PRIMARY KEY, asRevision INTEGER NOT NULL,
                asCursor INTEGER NOT NULL DEFAULT 0)' . $tail,
            'INSERT INTO assetState (asID, asRevision) SELECT 1, 0 WHERE NOT EXISTS (SELECT 1 FROM assetState WHERE asID = 1)',
            'CREATE TABLE IF NOT EXISTS assetAudit (aaID INTEGER AUTO_INCREMENT PRIMARY KEY,
                aaTime DATETIME NOT NULL, aaActor VARCHAR(64) NOT NULL, aaAction VARCHAR(32) NOT NULL,
                aaDetail TEXT NOT NULL)' . $tail,
            "INSERT INTO globalSettings (settingKey, settingDesc, settingValue, settingCategory)
                SELECT 'FOG_ASSET_PXE_DEVICE_TYPE_FILTER', 'Filter PXE images by internal device type', '0', 'Asset Management'
                WHERE NOT EXISTS (SELECT 1 FROM globalSettings WHERE settingKey = 'FOG_ASSET_PXE_DEVICE_TYPE_FILTER')",
            'ALTER TABLE assetType ADD COLUMN atExpectedRamGiB DECIMAL(12,3) NULL DEFAULT NULL',
            'ALTER TABLE assetType ADD COLUMN atExpectedDiskGB DECIMAL(12,3) NULL DEFAULT NULL',
        ];
    }

    public function install()
    {
        $result = \FOG\Items\Schema::applyUpdates($this->schema(), 0);
        return $result['error'] === null;
    }

    public function uninstall()
    {
        return true;
    }
}
