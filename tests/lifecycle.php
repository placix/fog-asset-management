<?php
// Reuse the isolated, empty-database harness; these are lifecycle simulations, not FOS boots.
require __DIR__ . '/run.php';

use FOG\Plugins\AssetManagement\Util\Repository;

$task = new Repository($db, static function () { return true; }, '1=1', 'plugin-task');
$task->reconcile(); // Settle the existing integrity fixture.
$addHost = static function (int $id, string $model, string $type = '', string $manufacturer = 'Northstar Devices') use ($db) {
    $statement = $db->prepare('INSERT INTO hosts VALUES (?, ?)');
    $statement->execute([$id, sprintf('host%06d', $id)]);
    $statement = $db->prepare('INSERT INTO inventory VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $statement->execute([$id, $id, sprintf('%06d-A', $id), $type, $manufacturer, $model, '', '', 'serial' . $id]);
};
$value = static function (int $id, string $column = 'iOtherTag1') use ($db) {
    if (!in_array($column, ['iOtherTag1', 'iOtherTag'], true)) { throw new RuntimeException('Invalid fixture column'); }
    $statement = $db->prepare('SELECT ' . $column . ' FROM inventory WHERE iID = ?');
    $statement->execute([$id]);
    return $statement->fetchColumn();
};
$cursor = static function () use ($db) { return (int)$db->query('SELECT asCursor FROM assetState WHERE asID = 1')->fetchColumn(); };
$db->exec("INSERT INTO hosts VALUES (10, 'full-registration'), (11, 'quick-registration')");
verify($task->reconcile() === 0 && count($task->rows()) === 4, 'registration before inventory: no assignment or fabricated inventory');
$insert = $db->prepare('INSERT INTO inventory VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
$insert->execute([10, 10, '000010-A', '', '', '', '', '', '']);
verify($task->reconcile() === 0 && $value(10) === '', 'full-registration tag row before hardware arrival remains unassigned');
// Simulate the verified service allowlist: FOS hardware refresh omits both native tags.
$db->exec("UPDATE inventory SET iSysman = ' northstar   devices LTD ', iSysproduct = 'A100', iSysserial = 'NEW-SERIAL' WHERE iID = 10");
verify($task->reconcile() === 1 && $value(10) === 'T11', 'persisted full-registration hardware is matched through manufacturer alias');
verify($value(10, 'iOtherTag') === '000010-A', 'FOS-style omitted-tag refresh preserves leading-zero asset');
$insert->execute([11, 11, '', '', 'Northstar Devices', 'A110-04', '', '', 'quick-serial']);
verify($task->reconcile() === 1 && $value(11) === 'T11', 'quick-registration inventory arriving later is classified');
// Native ORM save() writes loaded fields, so a request loaded before assignment can clear it.
$db->exec("UPDATE inventory SET iOtherTag1 = '' WHERE iID = 11");
verify($task->reconcile() === 1 && $value(11) === 'T11', 'later scan repairs empty type left by a stale native inventory save');
$db->exec("UPDATE inventory SET iOtherTag1 = 'MANUAL', iSysproduct = 'A100-ZZ9' WHERE iID = 10");
$auditBefore = (int)$db->query('SELECT COUNT(*) FROM assetAudit')->fetchColumn();
verify($task->reconcile() === 0 && $value(10) === 'MANUAL', 'later refresh preserves manually maintained type');
verify((int)$db->query('SELECT COUNT(*) FROM assetAudit')->fetchColumn() === $auditBefore, 'idempotent scan adds no assignment/audit writes');
$addHost(12, 'UNKNOWN');
$addHost(13, 'A100');
$db->exec("UPDATE inventory SET iSysversion = 'CONFLICT' WHERE iID = 13");
$task->editCatalog($task->revision(), static function ($catalog) {
    $catalog['rules'][] = ['manufacturer' => 'northstar', 'source' => 'sysversion', 'mode' => 'exact', 'pattern' => 'CONFLICT', 'type' => 'T12'];
    return $catalog;
});
verify($task->reconcile() === 0 && $value(12) === '' && $value(13) === '', 'unknown and cross-field ambiguous inventory stays unassigned');
$statuses = array_column(array_column($task->preview($task->rows()), 'proposal'), 'status');
verify(in_array('unmatched', $statuses, true) && in_array('ambiguous', $statuses, true), 'unknown and ambiguous models remain reviewable in overview');
$addHost(14, 'LATE');
$task->reconcile();
verify($value(14) === '', 'missing mapping does not generate a type');
$task->editCatalog($task->revision(), static function ($catalog) {
    $catalog['rules'][] = ['manufacturer' => 'northstar', 'source' => 'sysproduct', 'mode' => 'exact', 'pattern' => 'LATE', 'type' => 'T12'];
    return $catalog;
});
verify($task->reconcile() === 1 && $value(14) === 'T12', 'mapping added after registration is picked up by later scan');
$task->editCatalog($task->revision(), static function ($catalog) {
    foreach ($catalog['rules'] as &$rule) {
        if ($rule['pattern'] === 'LATE') { $rule['type'] = 'T22'; }
    }
    unset($rule);
    return $catalog;
});
verify($task->reconcile() === 0 && $value(14) === 'T12', 'mapping edits do not replace existing assigned types automatically');
// Simulate explicit native web edits: native FOG is allowed to replace both tags.
$db->exec("UPDATE inventory SET iOtherTag = '000014-EDIT', iOtherTag1 = 'WEB-MANUAL' WHERE iID = 14");
verify($task->reconcile() === 0 && $value(14) === 'WEB-MANUAL' && $value(14, 'iOtherTag') === '000014-EDIT', 'native web edit remains authoritative');

// Larger fleet: SQL paging, deterministic asset/type ordering and bounded scans.
for ($id = 100; $id < 340; $id++) { $addHost($id, 'A100'); }
$page0 = $task->rows('', '', 'assetNumber', 0);
$page1 = $task->rows('', '', 'assetNumber', 1);
verify(count($page0) === 100 && count($page1) === 100
    && !array_intersect(array_column($page0, 'inventoryID'), array_column($page1, 'inventoryID')), 'overview paginates larger fleet without duplicate page boundaries');
verify($task->rows('000120-A')[0]['hostID'] == 120, 'exact leading-zero asset search finds intended host');
$sorted = array_column($page1, 'assetNumber');
$expected = $sorted;
sort($expected, SORT_STRING);
verify($sorted === $expected, 'asset sorting happens before SQL pagination');
$filtered = $task->rows('', 'T11', 'deviceType');
verify(count($filtered) > 0 && array_unique(array_column($filtered, 'deviceType')) === ['T11'], 'type filter and ordering retain only matching types');
$scope = new Repository($db, static function ($id) { return $id >= 200; }, 'h.hostID >= 200', 'scoped-fixture');
verify(min(array_column($scope->rows(), 'hostID')) >= 200, 'overview applies scope before page selection');

// Force cursor persistence failure AFTER assignments: all tag/audit changes must roll back.
$names = $db->query("SELECT amNames FROM assetManufacturer WHERE amKey = 'northstar'")->fetchColumn();
$db->exec("UPDATE assetManufacturer SET amNames = 'invalid-json' WHERE amKey = 'northstar'");
$failed = false;
try { $task->reconcile(); } catch (JsonException $error) { $failed = true; }
verify($failed && $cursor() === 0 && $value(100) === '', 'malformed mapping failure preserves tags and cursor for later retry');
$restore = $db->prepare("UPDATE assetManufacturer SET amNames = ? WHERE amKey = 'northstar'");
$restore->execute([$names]);
if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
    $db->exec("CREATE TRIGGER asset_cursor_failure BEFORE UPDATE OF asCursor ON assetState BEGIN SELECT RAISE(ABORT, 'fixture cursor failure'); END");
} else {
    $db->exec("CREATE TRIGGER asset_cursor_failure BEFORE UPDATE ON assetState FOR EACH ROW BEGIN IF NEW.asCursor <> OLD.asCursor THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture cursor failure'; END IF; END");
}
$auditBefore = (int)$db->query('SELECT COUNT(*) FROM assetAudit')->fetchColumn();
$failed = false;
try { $task->reconcile(); } catch (PDOException $error) { $failed = true; }
verify($failed && $cursor() === 0 && $value(100) === '', 'cursor failure rolls back assignment and scan progress together');
verify((int)$db->query('SELECT COUNT(*) FROM assetAudit')->fetchColumn() === $auditBefore, 'cursor failure rolls back corresponding assignment audit');
$db->exec('DROP TRIGGER asset_cursor_failure'); // Only this disposable fixture trigger.
$firstCount = $task->reconcile();
verify($firstCount > 0 && $firstCount <= 100 && $cursor() > 0 && $value(339) === '', 'successful automatic batch is bounded and checkpoints progress');
$savedCursor = $cursor();
$addHost(400, 'A100'); // Inventory committed while the runner is stopped.
verify($value(400) === '' && $cursor() === $savedCursor, 'service interruption leaves pending inventory and cursor intact');
$restarted = new Repository($db, static function () { return true; }, '1=1', 'restarted-task');
$restarted->reconcile();
verify($cursor() > $savedCursor, 'new worker resumes persisted cursor after restart');
for ($cycle = 0; $cycle < 5; $cycle++) { $restarted->reconcile(); }
verify($value(339) === 'T11' && $value(400) === 'T11', 'remaining and newly persisted inventory eventually processed');
$addHost(15, 'A100'); // Lower ID arriving after the cursor passed it; next full scan must find it.
for ($cycle = 0; $cycle < 5; $cycle++) { $restarted->reconcile(); }
verify($value(15) === 'T11', 'delayed low-ID inventory is not missed after wraparound');
$db->exec("INSERT INTO inventory VALUES (401, 12, 'DUPLICATE', '', 'Northstar Devices', 'A100', '', '', 'dup')");
for ($cycle = 0; $cycle < 5; $cycle++) { $restarted->reconcile(); }
verify($value(12) === '' && $value(401) === '', 'duplicate native inventory rows skipped without blocking later hosts');
verify($value(10) === 'MANUAL' && $value(10, 'iOtherTag') === '000010-A', 'all repeated batch cycles preserve maintained type and asset');
echo "Lifecycle/overview simulations passed; no running FOG or physical FOS was used.\n";
