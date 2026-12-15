<?php
// Pure format and real repository fixture tests, never a running FOG database.
require __DIR__ . '/run.php';
use FOG\Plugins\AssetManagement\Util\Configuration;
use FOG\Plugins\AssetManagement\Util\Repository;

$nativeBefore = $db->query('SELECT * FROM inventory ORDER BY iID')->fetchAll(PDO::FETCH_ASSOC);
$hostsBefore = $db->query('SELECT * FROM hosts ORDER BY hostID')->fetchAll(PDO::FETCH_ASSOC);
$db->exec('CREATE TABLE hostMAC (hmID INTEGER PRIMARY KEY, hmHostID INTEGER, hmMAC VARCHAR(32))');
$db->exec("INSERT INTO hostMAC VALUES (1,1,'00:11:22:33:44:55')");
$macBefore = $db->query('SELECT * FROM hostMAC')->fetchAll(PDO::FETCH_ASSOC);
$empty = ['version' => 1, 'types' => [], 'manufacturers' => [], 'rules' => []];
verify(Configuration::decode(Configuration::encode($empty)) === $empty, 'empty configuration round trip');
$incoming = Configuration::canonical($repository->catalog());
$incoming['types'][] = ['code' => '000Ü-A', 'alias' => 'München 東京 <model>', 'description' => 'Portable α/β'];
$incoming['manufacturers'][] = ['id' => 'maker-ü', 'names' => ['Märker', 'Maker Alias', '株式会社']];
foreach ([['sysproduct','exact','000ABC'], ['sysproduct','exact','X-SECOND'],
    ['sysversion','prefix','ABCD'], ['mbproductname','exact','東京-001']] as $rule) {
    $incoming['rules'][] = ['manufacturer' => 'maker-ü', 'source' => $rule[0], 'mode' => $rule[1],
        'pattern' => $rule[2], 'type' => '000Ü-A'];
}
$json = Configuration::encode($incoming);
$portable = Configuration::decode($json);
verify(Configuration::encode($portable) === $json, 'complete deterministic export/import round trip');
verify(strpos($json, 'München 東京') !== false && strpos($json, '000ABC') !== false, 'Unicode and alphanumeric strings preserved');
verify(count(array_filter($portable['rules'], static function ($r) { return $r['type'] === '000Ü-A'; })) === 4, 'multiple exact, prefix and advanced-source rules retained');
foreach (['inventoryID', 'hostID', 'iOtherTag', 'aaDetail', '_csrf', 'password', 'atID', 'arID'] as $field) {
    verify(strpos($json, '"' . $field . '"') === false, 'export excludes private/generated field ' . $field);
}
foreach (['null', '[]', '{bad', str_repeat(' ', Configuration::MAX_BYTES + 1), "\xff",
    str_replace('"version": 2', '"version": 999', $json),
    str_replace('"version": 2', '"version": "2"', $json),
    str_replace('"version": 2', '"version": 2, "version": 2', $json),
    str_replace('"version": 2', '"version": 2, "vers\\u0069on": 2', $json),
    str_replace('"format":', '"unsupported": true, "format":', $json)] as $bad) {
    fails(static function () use ($bad) { Configuration::decode($bad); }, 'malformed/oversized/unsupported/duplicate JSON rejected');
}
foreach (['types' => ['code' => 'X', 'alias' => 'X', 'description' => '', 'databaseID' => 1],
    'manufacturers' => ['id' => 'X', 'names' => ['X'], 'unsupported' => true],
    'rules' => ['manufacturer' => 'maker-ü', 'source' => 'sysproduct', 'mode' => 'exact', 'pattern' => 'X', 'type' => '000Ü-A', 'id' => 7]] as $section => $record) {
    $document = json_decode($json, true);
    $document[$section][] = $record;
    fails(static function () use ($document) { Configuration::decode(json_encode($document)); }, 'unsupported definition fields rejected: ' . $section);
}
$document = json_decode(Configuration::encode($empty), true);
$document['types'] = (object)[];
fails(static function () use ($document) { Configuration::decode(json_encode($document)); }, 'objects cannot replace section arrays');
$tooMany = $empty;
for ($i = 0; $i <= Configuration::MAX_ENTRIES; $i++) { $tooMany['types'][] = ['code' => 'T'.$i, 'alias' => 'T', 'description' => '']; }
fails(static function () use ($tooMany) { Configuration::encode($tooMany); }, 'definition limit enforced');
foreach (['duplicateType', 'duplicateManufacturer', 'aliasCollision', 'duplicateRule', 'shortPrefix', 'overlap', 'missingReference', 'badSource', 'badMode'] as $case) {
    $bad = $incoming;
    if ($case === 'duplicateType') { $bad['types'][] = $bad['types'][0]; }
    if ($case === 'duplicateManufacturer') { $bad['manufacturers'][] = $bad['manufacturers'][0]; }
    if ($case === 'aliasCollision') { $bad['manufacturers'][] = ['id' => 'other', 'names' => ['mÄrker', 'Maker Alias']]; }
    if ($case === 'duplicateRule') { $bad['rules'][] = $bad['rules'][0]; }
    if ($case === 'shortPrefix') { $bad['rules'][] = ['manufacturer'=>'maker-ü','source'=>'sysproduct','mode'=>'prefix','pattern'=>'A','type'=>'000Ü-A']; }
    if ($case === 'overlap') {
        foreach (['LONG', 'LONGER'] as $pattern) { $bad['rules'][] = ['manufacturer'=>'maker-ü','source'=>'sysproduct','mode'=>'prefix','pattern'=>$pattern,'type'=>'000Ü-A']; }
    }
    if ($case === 'missingReference') { $bad['rules'][0]['type'] = 'missing'; }
    if ($case === 'badSource') { $bad['rules'][0]['source'] = 'executable'; }
    if ($case === 'badMode') { $bad['rules'][0]['mode'] = 'regex'; }
    fails(static function () use ($bad) { Configuration::encode($bad); }, 'invalid definition rejected: ' . $case);
}
fails(static function () { Configuration::upload(['error' => UPLOAD_ERR_INI_SIZE]); }, 'failed upload rejected');
fails(static function () { Configuration::upload(['error' => UPLOAD_ERR_OK, 'tmp_name' => __FILE__]); }, 'local path cannot impersonate HTTP upload');
$snapshot = $repository->configurationSnapshot();
$before = Configuration::encode($snapshot['catalog']);
$revision = $snapshot['revision'];
$auditBefore = $db->query('SELECT COUNT(*) FROM assetAudit')->fetchColumn();
$plan = Configuration::plan($snapshot['catalog'], $portable);
verify(!$plan['blocked'] && $plan['counts']['added'] === 6, 'merge preview adds type, manufacturer and four rules');
verify($repository->revision() === $revision && Configuration::encode($repository->catalog()) === $before
    && $db->query('SELECT COUNT(*) FROM assetAudit')->fetchColumn() === $auditBefore, 'preview and export do not modify database');
$repository->importConfiguration($portable, $revision, 'merge', false, true);
verify(Configuration::encode($repository->catalog()) === $json, 'merge persists complete configuration');
$unchangedRevision = $repository->revision();
$same = $repository->importConfiguration($portable, $unchangedRevision, 'merge', false, true);
verify(!$same['changed'] && $repository->revision() === $unchangedRevision, 'identical merge does not increment revision');
$same = $repository->importConfiguration($portable, $unchangedRevision, 'restore', false, true);
verify(!$same['changed'] && $repository->revision() === $unchangedRevision, 'identical restore does not increment revision');
$conflict = $portable;
$conflict['types'][0]['alias'] = 'Changed alias';
$plan = Configuration::plan($portable, $conflict);
verify($plan['blocked'] && $plan['counts']['conflicting'] === 1, 'conflicting type detected before writing');
fails(static function () use ($repository, $conflict, $unchangedRevision) {
    $repository->importConfiguration($conflict, $unchangedRevision, 'merge', false, true);
}, 'unreviewed conflict rejected');
$repository->importConfiguration($conflict, $unchangedRevision, 'merge', true, true);
verify(in_array('Changed alias', array_column($repository->catalog()['types'], 'alias'), true), 'reviewed merge conflict overwritten explicitly');
$ruleConflict = $conflict;
$ruleConflict['rules'][0]['type'] = $conflict['types'][1]['code'];
if ($ruleConflict['rules'][0]['type'] === $conflict['rules'][0]['type']) { $ruleConflict['rules'][0]['type'] = $conflict['types'][0]['code']; }
verify(Configuration::plan($conflict, $ruleConflict)['counts']['conflicting'] === 1, 'conflicting semantic rule detected');
$aliasConflict = $empty;
$aliasConflict['manufacturers'][] = ['id' => 'different-maker', 'names' => ['Maker Alias']];
verify(Configuration::plan($conflict, $aliasConflict)['blocked'], 'combined manufacturer alias ownership conflict blocks merge');
$revision = $repository->revision();
fails(static function () use ($repository, $empty, $revision) { $repository->importConfiguration($empty, $revision, 'restore', false, false); }, 'restore requires explicit confirmation');
verify(Configuration::plan($repository->catalog(), $empty, 'restore')['counts']['removed'] > 0, 'restore preview lists removals');
$before = Configuration::encode($repository->catalog());
$mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
$db->exec($mysql ? "CREATE TRIGGER import_failure BEFORE INSERT ON assetAudit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture failure'"
    : "CREATE TRIGGER import_failure BEFORE INSERT ON assetAudit BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
fails(static function () use ($repository, $empty, $revision) { $repository->importConfiguration($empty, $revision, 'restore', false, true); }, 'audit failure rolls back full restore');
$db->exec('DROP TRIGGER import_failure');
verify(Configuration::encode($repository->catalog()) === $before && $repository->revision() === $revision, 'rollback restores removed types, manufacturers, rules and revision');
$repository->editCatalog($revision, static function ($catalog) { return $catalog; });
fails(static function () use ($repository, $portable, $revision) { $repository->importConfiguration($portable, $revision, 'restore', false, true); }, 'concurrent configuration revision rejects stale import');
$repository->importConfiguration($empty, $repository->revision(), 'restore', false, true);
verify(Configuration::encode($repository->catalog()) === Configuration::encode($empty), 'complete restore can remove all configuration definitions');
$repository->importConfiguration($portable, $repository->revision(), 'merge', false, true);
verify(Configuration::encode($repository->catalog()) === $json, 'import into empty catalog ignores original generated IDs');
verify($db->query('SELECT * FROM inventory ORDER BY iID')->fetchAll(PDO::FETCH_ASSOC) === $nativeBefore
    && $db->query('SELECT * FROM hosts ORDER BY hostID')->fetchAll(PDO::FETCH_ASSOC) === $hostsBefore
    && $db->query('SELECT * FROM hostMAC')->fetchAll(PDO::FETCH_ASSOC) === $macBefore, 'all imports preserve native inventory, hosts and MAC addresses byte-for-byte');
verify($db->query("SELECT COUNT(*) FROM assetAudit WHERE aaAction='configuration_import'")->fetchColumn() >= 4, 'successful configuration changes audited');
$otherDb = new PDO(getenv('ASSET_CONFIG_TARGET_DSN') ?: 'sqlite::memory:', getenv('ASSET_TEST_USER') ?: null,
    getenv('ASSET_TEST_PASSWORD') ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ($otherDb->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
    if (strpos($otherDb->query('SELECT DATABASE()')->fetchColumn(), 'asset_test_') !== 0
        || $otherDb->query('SHOW TABLES')->fetchAll()) { throw new RuntimeException('Target fixture must be an empty asset_test_* database.'); }
}
$otherDb->exec('CREATE TABLE globalSettings (settingKey VARCHAR(255) PRIMARY KEY, settingDesc TEXT, settingValue TEXT, settingCategory TEXT)');
foreach ($manager->schema() as $sql) {
    if ($otherDb->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $sql = str_replace('INTEGER AUTO_INCREMENT PRIMARY KEY', 'INTEGER PRIMARY KEY AUTOINCREMENT', preg_replace('/ ENGINE=InnoDB.*$/s', '', $sql));
    }
    assetTestSchemaStep($otherDb, $sql);
}
$other = new Repository($otherDb, static function ($id) { return false; }, '1=0', 'target-fixture');
$other->editCatalog(0, static function ($catalog) { $catalog['types'][] = ['code'=>'UNRELATED','alias'=>'Unrelated','description'=>'']; return $catalog; });
$other->importConfiguration(Configuration::decode($json), $other->revision(), 'restore', false, true);
verify(Configuration::encode($other->catalog()) === $json, 'backup transfers to independent database with different numeric IDs');
echo "Configuration format and repository fixtures passed (" . $db->getAttribute(PDO::ATTR_DRIVER_NAME) . "; no live browser).\n";
