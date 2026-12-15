<?php
// Requires a NEW empty MariaDB fixture database; the lifecycle harness enforces this.
if (strpos(getenv('ASSET_TEST_DSN') ?: '', 'mysql:') !== 0) {
    exit("Usage: ASSET_TEST_DSN=mysql:... php tests/concurrency.php (new empty asset_test_* database)\n");
}
require __DIR__ . '/lifecycle.php';

$db->exec('UPDATE assetState SET asCursor = 0 WHERE asID = 1');
$db->exec("UPDATE inventory SET iOtherTag1 = '' WHERE iID >= 100 AND iID < 340");
$expectedRows = $db->query('SELECT i.iID FROM inventory i INNER JOIN hosts h ON h.hostID = i.iHostID
    WHERE NOT EXISTS (SELECT 1 FROM inventory d WHERE d.iHostID = i.iHostID AND d.iID <> i.iID)
    ORDER BY i.iID LIMIT 200')->fetchAll(PDO::FETCH_COLUMN);
$expectedCursor = (int)end($expectedRows);
$workers = [];
$pipes = [];
$db->beginTransaction();
$db->exec('UPDATE assetState SET asRevision = asRevision WHERE asID = 1');
try {
    for ($i = 0; $i < 2; $i++) {
        $workerPipes = [];
        // Argument-array proc_open avoids a shell; this command runs only fixture code.
        $process = proc_open([PHP_BINARY, __DIR__ . '/concurrency-worker.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $workerPipes);
        if (!is_resource($process)) { throw new RuntimeException('Cannot start fixture worker.'); }
        fclose($workerPipes[0]);
        $workers[] = $process;
        $pipes[] = $workerPipes;
    }
    $observer = new PDO(getenv('ASSET_TEST_DSN'), getenv('ASSET_TEST_USER') ?: null, getenv('ASSET_TEST_PASSWORD') ?: null);
    $observer->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $deadline = microtime(true) + 10;
    $blocked = 0;
    while (microtime(true) < $deadline) {
        $statement = $observer->prepare('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE INFO = ?');
        $statement->execute(['UPDATE assetState SET asRevision = asRevision WHERE asID = 1']);
        $blocked = (int)$statement->fetchColumn();
        if ($blocked >= 2) { break; }
        usleep(20000);
    }
    verify($blocked === 2, 'two real workers contend for the plugin singleton lock');
    $db->commit();
    foreach ($workers as $i => $process) {
        $output = stream_get_contents($pipes[$i][1]);
        $errors = stream_get_contents($pipes[$i][2]);
        fclose($pipes[$i][1]);
        fclose($pipes[$i][2]);
        $exit = proc_close($process);
        unset($workers[$i]);
        verify($exit === 0 && isset(json_decode($output, true)['assigned']), 'concurrent worker completes without stale-preview failure: ' . $errors);
    }
    verify((int)$db->query('SELECT asCursor FROM assetState WHERE asID = 1')->fetchColumn() === $expectedCursor,
        'concurrent workers advance two distinct batches without cursor regression');
    $duplicates = $db->query("SELECT aaDetail, COUNT(*) AS n FROM assetAudit WHERE aaActor = 'concurrent-worker'
        GROUP BY aaDetail HAVING COUNT(*) > 1")->fetchAll();
    verify(!$duplicates, 'concurrent assignments do not duplicate assignment audit records');
} finally {
    if ($db->inTransaction()) { $db->rollBack(); }
    foreach ($workers as $i => $process) {
        proc_terminate($process);
        fclose($pipes[$i][1]);
        fclose($pipes[$i][2]);
        proc_close($process);
    }
}
echo "Two-process MariaDB reconciliation passed; no FOG service was started.\n";
