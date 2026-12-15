<?php
require __DIR__ . '/bootstrap.php';

use FOG\Plugins\AssetManagement\Util\Assignment;
use FOG\Plugins\AssetManagement\Util\Catalog;
use FOG\Plugins\AssetManagement\Util\ModelMatcher;
use FOG\Plugins\AssetManagement\Util\Repository;

// Minimal base for testing migration SQL; real declarations are checked separately.
eval('namespace FOG\\Base; class FOGManagerController {}');
$manager = new \FOG\Plugins\AssetManagement\Managers\AssetManagementManager();
$dsn = getenv('ASSET_TEST_DSN') ?: 'sqlite::memory:';
$db = new PDO($dsn, getenv('ASSET_TEST_USER') ?: null, getenv('ASSET_TEST_PASSWORD') ?: null);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
    $name = $db->query('SELECT DATABASE()')->fetchColumn();
    if (strpos($name, 'asset_test_') !== 0 || $db->query('SHOW TABLES')->fetchAll()) {
        throw new RuntimeException('MySQL fixture requires an EMPTY database named asset_test_*.');
    }
}
$db->exec('CREATE TABLE globalSettings (settingKey VARCHAR(255) PRIMARY KEY, settingDesc TEXT, settingValue TEXT, settingCategory TEXT)');
foreach ([1, 2] as $pass) {
    foreach ($manager->schema() as $sql) {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $sql = preg_replace('/ ENGINE=InnoDB.*$/s', '', $sql);
            $sql = str_replace('INTEGER AUTO_INCREMENT PRIMARY KEY', 'INTEGER PRIMARY KEY AUTOINCREMENT', $sql);
        }
        assetTestSchemaStep($db, $sql);
    }
}
verify($db->query('SELECT COUNT(*) FROM assetState')->fetchColumn() == 1, 'repeat migrations preserve singleton state');
verify($manager->uninstall(), 'uninstall preserves all data');
$db->exec('CREATE TABLE hosts (hostID INTEGER PRIMARY KEY, hostName TEXT)');
$db->exec('CREATE TABLE inventory (iID INTEGER PRIMARY KEY, iHostID INTEGER, iOtherTag TEXT, iOtherTag1 TEXT,
    iSysman TEXT, iSysproduct TEXT, iSysversion TEXT, iMbproductname TEXT, iSysserial TEXT)');
$insert = $db->prepare('INSERT INTO inventory VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
foreach ([1 => ['', 'A100'], 2 => ['MANUAL', 'A100-ZZ9'], 3 => ['', 'UNKNOWN'], 4 => ['', 'A110-04']] as $id => $values) {
    $db->exec("INSERT INTO hosts VALUES ($id, 'host$id')");
    $insert->execute([$id, $id, '000' . $id, $values[0], 'Northstar Devices', $values[1], '', '', 'serial' . $id]);
}
$repository = new Repository($db, static function ($id) { return $id !== 4; }, 'h.hostID <> 4', 'test-admin');
$catalog = json_decode(file_get_contents(__DIR__ . '/../examples/model-mappings.json'), true, 32, JSON_THROW_ON_ERROR);
Catalog::validate($catalog);
$repository->editCatalog(0, static function () use ($catalog) { return $catalog; });
verify($repository->revision() === 1, 'administrative catalog creation increments revision');
$saved = $repository->catalog();
verify(count($saved['rules']) === count($catalog['rules']), 'relational catalog round trip');
fails(static function () use ($repository, $catalog) {
    $repository->editCatalog(0, static function () use ($catalog) { return $catalog; });
}, 'stale catalog edit rejected');
$bad = $catalog;
$bad['rules'][] = $bad['rules'][0];
fails(static function () use ($bad) { Catalog::validate($bad); }, 'duplicate rules rejected');
$bad = $catalog;
$bad['rules'][] = ['manufacturer' => 'northstar', 'source' => 'sysproduct', 'mode' => 'prefix', 'pattern' => 'A100', 'type' => 'T12'];
fails(static function () use ($bad) { Catalog::validate($bad); }, 'overlapping prefix catalog rejected');
$bad = $catalog;
$bad['rules'][] = ['manufacturer' => 'northstar', 'source' => 'sysproduct', 'mode' => 'prefix', 'pattern' => 'A', 'type' => 'T11'];
fails(static function () use ($bad) { Catalog::validate($bad); }, 'short broad prefix rejected');
$matcher = new ModelMatcher($catalog);
foreach ([[], ['sysman' => []], ['sysman' => "\xff"], ['sysman' => 'Northstar Devices', 'sysproduct' => new stdClass()]] as $inventory) {
    verify($matcher->match($inventory)['status'] === 'unmatched', 'malformed or empty inventory is unassigned');
}
$second = $catalog;
$second['rules'][] = ['manufacturer' => 'bluepeak', 'source' => 'sysproduct', 'mode' => 'exact', 'pattern' => 'A100', 'type' => 'T12'];
verify((new ModelMatcher($second))->match(['sysman' => 'Bluepeak Computing', 'sysproduct' => 'A100'])['internal_type'] === 'T12', 'independent manufacturer rule');
$cross = $catalog;
$cross['rules'][] = ['manufacturer' => 'northstar', 'source' => 'sysversion', 'mode' => 'exact', 'pattern' => 'X', 'type' => 'T12'];
verify((new ModelMatcher($cross))->match(['sysman' => 'Northstar Devices', 'sysproduct' => 'A100', 'sysversion' => 'X'])['status'] === 'ambiguous', 'exact conflicts across source fields are unassigned');
$rows = $repository->rows();
verify(count($rows) === 3, 'overview applies SQL host scope');
$preview = $repository->preview($rows);
verify($preview[1]['proposal']['protected'], 'manual device type flagged in preview');
verify($repository->apply($preview, 1) === 1, 'bulk assigns only known empty type');
$rows = $repository->rows();
verify($rows[0]['deviceType'] === 'T11' && $rows[0]['assetNumber'] === '0001', 'type assigned and leading-zero asset retained');
verify($rows[1]['deviceType'] === 'MANUAL' && $rows[2]['deviceType'] === '', 'manual and unknown types preserved');
verify($repository->apply($repository->preview($rows), 1) === 0, 'repeated reconciliation is idempotent');
verify($repository->apply($repository->preview($rows), 1, true) === 1, 'explicit overwrite authorization applies known mapping');
fails(static function () use ($repository, $preview) { $repository->apply($preview, 1); }, 'stale inventory preview rejected');
fails(static function () use ($repository) { $repository->apply([], 0); }, 'stale mapping revision rejected');
$row = $repository->rows('0001')[0];
fails(static function () use ($repository, $row) { $repository->tags(1, Assignment::fingerprint($row), '0002', 'T11'); }, 'duplicate asset number rejected');
$repository->tags(1, Assignment::fingerprint($row), '00001-A', 'CORRECTED');
$row = $repository->rows('00001-A')[0];
verify($row['assetNumber'] === '00001-A' && $row['deviceType'] === 'CORRECTED', 'explicit manual alphanumeric tag correction');
fails(static function () use ($repository) { $repository->tags(4, '', 'NEW', 'T11'); }, 'write outside host scope rejected');
fails(static function () use ($repository) { $repository->rows('', '', 'DROP TABLE hosts'); }, 'sorting SQL injection rejected');
fails(static function () use ($repository) { $repository->rows('', '', 'hostName', -1); }, 'negative pagination rejected');
verify(count($repository->rows('', 'CORRECTED', 'assetNumber')) === 1, 'type filtering and asset sorting');
$task = new Repository($db, static function () { return true; }, '1=1', 'plugin-task');
verify($task->reconcile() === 1 && $task->reconcile() === 0, 'automatic task assigns new host and repeats safely');
verify($db->query('SELECT COUNT(*) FROM assetAudit')->fetchColumn() >= 5, 'administrative changes audited');
// Atomicity: a stale second item rolls back an earlier valid update in the same bulk.
$db->exec("UPDATE inventory SET iOtherTag1 = '' WHERE iID IN (1, 4)");
$pending = $task->preview($task->rows());
$db->exec("UPDATE inventory SET iSysproduct = 'CHANGED' WHERE iID = 4");
fails(static function () use ($task, $pending) { $task->apply($pending, 1); }, 'concurrent inventory update cancels bulk transaction');
verify($db->query('SELECT iOtherTag1 FROM inventory WHERE iID = 1')->fetchColumn() === '', 'earlier assignment rolled back');
$before = $repository->catalog();
$repository->editCatalog(1, static function ($current) {
    $current['types'][0]['alias'] = 'Revised model alias';
    array_pop($current['rules']);
    return $current;
});
verify(count($repository->catalog()['rules']) === count($before['rules']) - 1, 'rule removal and type update persisted');
verify($db->query('SELECT iOtherTag FROM inventory WHERE iID = 1')->fetchColumn() === '00001-A', 'catalog changes preserve native tags');
echo 'Repository and integrity checks passed (' . $db->getAttribute(PDO::ATTR_DRIVER_NAME) . " fixture; no live FOG).\n";
