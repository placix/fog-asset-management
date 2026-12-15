<?php
// Synthetic native rows only; also runs with a fresh isolated asset_test_* MariaDB fixture.
ob_start();
require __DIR__ . '/page-actions.php';
use FOG\Plugins\AssetManagement\Util\Assignment;
use FOG\Plugins\AssetManagement\Util\Catalog;
use FOG\Plugins\AssetManagement\Util\TableRequest;

if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
    // Match the pinned native DDL and demonstrate safety without strict SQL mode.
    $db->exec('ALTER TABLE inventory MODIFY iOtherTag VARCHAR(50) CHARACTER SET utf8mb3 NOT NULL, MODIFY iOtherTag1 VARCHAR(50) CHARACTER SET utf8mb3 NOT NULL');
    $db->exec("SET SESSION sql_mode = ''");
}
$db->exec('CREATE TABLE hostMAC (hmID INTEGER PRIMARY KEY, hmHostID INTEGER, hmMAC TEXT, hmPrimary INTEGER)');
$db->exec("INSERT INTO hosts VALUES (901, 'native-association-fixture')");
$db->exec("INSERT INTO inventory VALUES (1901,901,'000042-A','MANUAL','Fixture maker','Unknown','','','native-serial')");
$db->exec("INSERT INTO hostMAC VALUES (1,901,'02:00:00:00:09:01',1),(2,901,'02:00:00:00:09:02',0)");
$macs = $db->query('SELECT * FROM hostMAC ORDER BY hmID')->fetchAll(PDO::FETCH_ASSOC);
$row = $repository->tagRow(901);
verify((int)$row['inventoryID'] === 1901 && $row['assetNumber'] === '000042-A' && $row['deviceType'] === 'MANUAL',
    'native iHostID association uses host ID, not inventory ID or a primary MAC');
verify($repository->table(TableRequest::parse(['search'=>['value'=>'000042-A']]))['recordsFiltered'] === 1,
    'additional MAC associations do not duplicate an inventory result');
verify(Catalog::inventoryTag(' 000042-A ') === ' 000042-A ', 'inventory validation preserves exact supplied text');
verify(TableRequest::parse(['search'=>['value'=>' 000042-A '], 'type'=>' MANUAL '])['value'] === ' 000042-A ',
    'table adapter does not trim an exact inventory search');
$unicode = str_repeat('界', 50);
$repository->tags(901, Assignment::fingerprint($row), str_repeat('0', 50), $unicode);
$row = $repository->tagRow(901);
verify($row['assetNumber'] === str_repeat('0', 50) && $row['deviceType'] === $unicode,
    '50-character native tags round trip without numeric coercion or byte truncation');
verify($repository->table(TableRequest::parse(['type'=>$unicode]))['recordsFiltered'] === 1,
    'native type filtering accepts 50 multibyte characters');
$audit = $db->query('SELECT COUNT(*) FROM assetAudit')->fetchColumn();
foreach ([[str_repeat('A',51),$unicode],[str_repeat('0',50),str_repeat('界',51)]] as [$asset,$type]) {
    try { $repository->tags(901, Assignment::fingerprint($row), $asset, $type); throw new RuntimeException('Accepted oversized tag'); }
    catch (InvalidArgumentException $error) { verify(strpos($error->getMessage(),'50 characters') !== false, 'oversized native tag fails before SQL truncation'); }
    verify($repository->tagRow(901) === $row && $db->query('SELECT COUNT(*) FROM assetAudit')->fetchColumn() == $audit,
        'refused native write preserves values, associations and audit');
}
verify($db->query('SELECT * FROM hostMAC ORDER BY hmID')->fetchAll(PDO::FETCH_ASSOC) === $macs,
    'tag editing never replaces primary or additional MAC associations');
if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
    try {
        $repository->tags(901, Assignment::fingerprint($row), '000042', "\xF0\x9F\x94\x8B");
        throw new RuntimeException('Accepted lossy native charset conversion');
    } catch (RuntimeException $error) {
        verify(strpos($error->getMessage(),'rolled back') !== false, 'non-strict native charset replacement is detected and rolled back');
    }
    verify($repository->tagRow(901) === $row && !$db->inTransaction(), 'lossy native charset conversion preserves both original tags');
}
$longCode = str_repeat('L',51);
$repository->editCatalog($repository->revision(), static function ($catalog) use ($longCode) {
    $catalog['types'][]=['code'=>$longCode,'alias'=>'Retained long definition','description'=>''];
    $catalog['manufacturers'][]=['id'=>'length-fixture','names'=>['Length fixture']];
    $catalog['rules'][]=['manufacturer'=>'length-fixture','source'=>'sysproduct','mode'=>'exact','pattern'=>'LENGTH-MODEL','type'=>$longCode];
    return $catalog;
});
$db->exec("INSERT INTO hosts VALUES (902,'oversized-assignment-fixture')");
$db->exec("INSERT INTO inventory VALUES (1902,902,'000902','','Length fixture','LENGTH-MODEL','','','hardware-preserved')");
$before = $db->query('SELECT * FROM inventory ORDER BY iID')->fetchAll(PDO::FETCH_ASSOC);
$cursor = $db->query('SELECT asCursor FROM assetState WHERE asID=1')->fetchColumn();
try { $repository->reconcile(); throw new RuntimeException('Accepted oversized assignment'); }
catch (InvalidArgumentException $error) { verify(strpos($error->getMessage(),'50 characters') !== false, 'automatic assignment refuses an oversized retained type definition'); }
verify($db->query('SELECT * FROM inventory ORDER BY iID')->fetchAll(PDO::FETCH_ASSOC) === $before
    && $db->query('SELECT asCursor FROM assetState WHERE asID=1')->fetchColumn() == $cursor && !$db->inTransaction(),
    'failed assignment rolls back its full batch and cursor without changing hardware inventory');
verify(in_array($longCode,array_column($repository->catalog()['types'],'code'),true), 'existing catalog definitions are retained without conversion');
ob_end_clean();
echo "Native inventory boundaries and MAC preservation passed.\n";
