<?php
// Synthetic fixture: commits, rollback and safe diagnostics, not an installed FOG request.
ob_start();
require __DIR__ . '/page-actions.php';
$events = [];
$instrumented = new \FOG\Plugins\AssetManagement\Util\Repository($db,
    static function ($id) { return $id !== 4; }, 'h.hostID <> 4', 'fixture',
    static function ($event, $detail) use (&$events) { $events[] = [$event, $detail]; });
$instrumented->saveModels($instrumented->revision(), 'PERSIST', 'Private alias', [], [],
    ['Private model'], 'Private manufacturer', true);
$fresh = new \FOG\Plugins\AssetManagement\Util\Repository($db, static function ($id) { return true; }, '1=1', 'fixture');
verify(in_array('PERSIST', array_column($fresh->catalog()['types'], 'code'), true), 'new repository reload sees committed type');
verify(in_array('PRIVATE MODEL', array_column($fresh->catalog()['rules'], 'pattern'), true), 'new repository reload sees committed mapping');
$row = $instrumented->rows()[0];
$instrumented->tags((int)$row['hostID'], \FOG\Plugins\AssetManagement\Util\Assignment::fingerprint($row), '000PRIVATE', $row['deviceType']);
$raw = $db->query('SELECT iOtherTag, iOtherTag1 FROM inventory WHERE iID = ' . (int)$row['inventoryID'])->fetch(PDO::FETCH_ASSOC);
verify($raw['iOtherTag'] === '000PRIVATE' && $raw['iOtherTag1'] === $row['deviceType'], 'asset edit commits to original native inventory row');
$row = $instrumented->rows()[0];
$instrumented->tags((int)$row['hostID'], \FOG\Plugins\AssetManagement\Util\Assignment::fingerprint($row), $row['assetNumber'], 'PRIVATE_TYPE');
verify($fresh->rows()[0]['deviceType'] === 'PRIVATE_TYPE', 'type edit reloads from original native field');
$revision = $fresh->revision();
fails(static function () use ($instrumented, $revision) {
    $instrumented->editCatalog($revision, static function () { throw new RuntimeException('private-error'); });
}, 'failed catalog edit is rolled back');
verify($fresh->revision() === $revision && !$db->inTransaction(), 'rollback leaves no open transaction or revision change');
$names = array_column($events, 0);
verify(count(array_filter($names, static function ($name) { return $name === 'transaction.committed'; })) === 3
    && in_array('transaction.rolled_back', $names, true), 'diagnostics distinguish committed and rolled back transactions');
$logged = json_encode($events);
foreach (['Private', '000PRIVATE', 'PRIVATE_TYPE', 'private-error', 'fixture-token'] as $secret) {
    verify(strpos($logged, $secret) === false, 'diagnostics exclude submitted values and exception text');
}
$brokenSink = new \FOG\Plugins\AssetManagement\Util\Repository($db, static function ($id) { return true; }, '1=1', 'fixture',
    static function () { throw new RuntimeException('logger failed'); });
$brokenSink->editCatalog($revision, static function ($catalog) { return $catalog; });
verify($fresh->revision() === $revision + 1, 'diagnostic sink failure cannot prevent commit');
$row = $instrumented->rows()[0];
$mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
$db->exec($mysql
    ? "CREATE TRIGGER diagnostic_failure BEFORE INSERT ON assetAudit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'private-error'"
    : "CREATE TRIGGER diagnostic_failure BEFORE INSERT ON assetAudit BEGIN SELECT RAISE(ABORT, 'private-error'); END");
fails(static function () use ($instrumented, $row) {
    $instrumented->tags((int)$row['hostID'], \FOG\Plugins\AssetManagement\Util\Assignment::fingerprint($row), 'FAILED_WRITE', 'FAILED_WRITE');
}, 'real SQL audit failure rejects tag update');
$db->exec('DROP TRIGGER diagnostic_failure');
verify($fresh->rows()[0]['assetNumber'] === '000PRIVATE' && !$db->inTransaction(), 'SQL error rolls back earlier native row update');
verify(in_array('database.failed', array_column($events, 0), true)
    && strpos(json_encode($events), 'private-error') === false, 'SQLSTATE diagnostics exclude driver error text');
if ($mysql) {
    $reader = new PDO(getenv('ASSET_TEST_DSN'), getenv('ASSET_TEST_USER') ?: null, getenv('ASSET_TEST_PASSWORD') ?: null);
    verify($reader->query("SELECT COUNT(*) FROM assetRule WHERE arPattern = 'PRIVATE MODEL'")->fetchColumn() == 1,
        'separate MariaDB connection sees committed mapping');
    verify($reader->query('SELECT iOtherTag1 FROM inventory WHERE iID = ' . (int)$row['inventoryID'])->fetchColumn() === 'PRIVATE_TYPE',
        'separate MariaDB connection sees committed native tag');
}
\FOG\Auth\Authorization::$hostView = false;
$_GET = [];
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();
$page->index();
$html = ob_get_clean();
verify(strpos($html, '000PRIVATE') === false && strpos($html, 'PRIVATE_TYPE') === false, 'page hides native inventory without host.view');
\FOG\Auth\Authorization::$hostView = true;
ob_end_clean();
echo "Persistence diagnostics fixtures passed.\n";
