<?php
require __DIR__ . '/run.php';

$hostsBefore = $db->query('SELECT * FROM hosts ORDER BY hostID')->fetchAll(PDO::FETCH_ASSOC);
$inventoryBefore = $db->query('SELECT * FROM inventory ORDER BY iID')->fetchAll(PDO::FETCH_ASSOC);
verify(!$repository->pxeFilterEnabled(), 'new and migrated installations default to disabled PXE filtering');
$revision = $repository->revision();
$repository->savePxeFilter($revision, true);
verify($repository->pxeFilterEnabled() && $repository->revision() === $revision + 1, 'setting commits with revision and is read on reload');
foreach ($manager->schema() as $sql) {
    if (strpos($sql, 'INSERT INTO globalSettings') === 0) { $db->exec($sql); }
}
verify($repository->pxeFilterEnabled(), 'append-only setting seed preserves an existing operator value');
fails(static function () use ($repository, $revision) { $repository->savePxeFilter($revision, false); }, 'stale browser cannot overwrite the setting');
$revision = $repository->revision();
$repository->savePxeFilter($revision, true);
verify($repository->revision() === $revision, 'identical setting save is a no-op');
if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
    $db->exec("CREATE TRIGGER reject_pxe_audit BEFORE INSERT ON assetAudit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture rejection'");
} else {
    $db->exec("CREATE TRIGGER reject_pxe_audit BEFORE INSERT ON assetAudit BEGIN SELECT RAISE(ABORT, 'fixture rejection'); END");
}
try {
    $repository->savePxeFilter($revision, false);
    throw new RuntimeException('Audit failure did not reject the setting transaction.');
} catch (PDOException $expected) { }
$db->exec('DROP TRIGGER reject_pxe_audit');
verify($repository->pxeFilterEnabled() && $repository->revision() === $revision && !$db->inTransaction(), 'audit write failure rolls back the setting and revision');
$repository->savePxeFilter($revision, false);
verify(!$repository->pxeFilterEnabled() && $db->query("SELECT COUNT(*) FROM assetAudit WHERE aaAction='pxe_filter'")->fetchColumn() == 2,
    'disabling persists and both effective changes are audited');
verify($db->query('SELECT * FROM hosts ORDER BY hostID')->fetchAll(PDO::FETCH_ASSOC) === $hostsBefore
    && $db->query('SELECT * FROM inventory ORDER BY iID')->fetchAll(PDO::FETCH_ASSOC) === $inventoryBefore,
    'setting changes do not modify hosts, assignments or native tags');
echo "PXE settings persistence and rollback fixtures passed.\n";
