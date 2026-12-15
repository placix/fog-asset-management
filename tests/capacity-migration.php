<?php
require __DIR__.'/bootstrap.php';
eval('namespace FOG\\Base; class FOGManagerController {}');
$manager=new \FOG\Plugins\AssetManagement\Managers\AssetManagementManager();
$steps=$manager->schema();
verify(count($steps)===9,'two additive nullable-column steps follow the original seven');
verify(hash('sha256',json_encode(array_slice($steps,0,7)))==='39bf4b733606b153493797c71341f19aeae65fcbe70b1299b3088350156e32d8','previous seven migration statements remain unchanged');
$db=new PDO(getenv('ASSET_TEST_DSN') ?: 'sqlite::memory:',getenv('ASSET_TEST_USER') ?: null,getenv('ASSET_TEST_PASSWORD') ?: null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if ($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') {
    if (strpos($db->query('SELECT DATABASE()')->fetchColumn(),'asset_test_')!==0 || $db->query('SHOW TABLES')->fetchAll()) { throw new RuntimeException('Migration fixture requires an empty asset_test_* database.'); }
}
$db->exec('CREATE TABLE globalSettings (settingKey VARCHAR(255) PRIMARY KEY, settingDesc TEXT, settingValue TEXT, settingCategory TEXT)');
foreach (array_slice($steps,0,7) as $sql) { assetTestSchemaStep($db,$sql); }
$db->exec("INSERT INTO assetType (atCode,atAlias,atDescription) VALUES ('MIGRATION-QA','Migration fixture','Preserve')");
$db->exec("INSERT INTO assetManufacturer VALUES ('migration-qa','[\"Migration fixture manufacturer\"]')");
$db->exec("INSERT INTO assetRule (arManufacturer,arSource,arMode,arPattern,arType) VALUES ('migration-qa','sysproduct','exact','MIGRATION-MODEL','MIGRATION-QA')");
$db->exec("INSERT INTO assetAudit (aaTime,aaActor,aaAction,aaDetail) VALUES ('2026-01-01 00:00:00','fixture','catalog','preserve')");
$db->exec('UPDATE assetState SET asRevision=7,asCursor=42');
$db->exec('CREATE TABLE inventory (iID INTEGER PRIMARY KEY,iOtherTag VARCHAR(50),iOtherTag1 VARCHAR(50),iMem TEXT,iHdmodel TEXT)');
$db->exec("INSERT INTO inventory VALUES (91,'000091','MANUAL','MemTotal: 16000000 kB','Unchanged disk')");
$before=[];
foreach (['assetManufacturer','assetRule','assetAudit','assetState','inventory','globalSettings'] as $table) { $before[$table]=$db->query('SELECT * FROM '.$table)->fetchAll(PDO::FETCH_ASSOC); }
$unmigrated=new \FOG\Plugins\AssetManagement\Util\Repository($db,static function () { return true; },'1=1','migration-fixture');
fails(static function () use ($unmigrated) { $unmigrated->catalog(); },'unapplied capacity schema is refused with an update diagnostic');
foreach (array_slice($steps,7) as $sql) { assetTestSchemaStep($db,$sql); }
$type=$db->query('SELECT * FROM assetType')->fetch(PDO::FETCH_ASSOC);
verify($type['atCode']==='MIGRATION-QA' && $type['atAlias']==='Migration fixture' && $type['atDescription']==='Preserve'
    && $type['atExpectedRamGiB']===null && $type['atExpectedDiskGB']===null,'upgrade preserves existing types and leaves expectations unspecified');
// Native Schema::applyUpdates tolerates duplicate-column 1060 on an interrupted/repeated install.
foreach ($steps as $sql) { assetTestSchemaStep($db,$sql); }
foreach ($before as $table=>$rows) { verify($db->query('SELECT * FROM '.$table)->fetchAll(PDO::FETCH_ASSOC)===$rows,'migration/replay preserves '.$table); }
verify($manager->uninstall() && $db->query('SELECT COUNT(*) FROM assetType')->fetchColumn()==1,'uninstall remains non-destructive');
echo "Non-destructive capacity upgrade and repeated native-style schema application passed.\n";
