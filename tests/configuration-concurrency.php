<?php
// Runs the existing reconciliation concurrency suite first, on its new disposable DB.
require __DIR__ . '/concurrency.php';
$revision = $repository->revision();
$inventoryBefore = $db->query('SELECT * FROM inventory ORDER BY iID')->fetchAll(PDO::FETCH_ASSOC);
$workers = $pipes = [];
$db->beginTransaction();
$db->exec('UPDATE assetState SET asRevision = asRevision WHERE asID = 1');
try {
    foreach (['First import', 'Second import'] as $alias) {
        $workerPipes = [];
        $process = proc_open([PHP_BINARY, __DIR__ . '/concurrency-worker.php', 'import', (string)$revision, $alias],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $workerPipes);
        if (!is_resource($process)) { throw new RuntimeException('Cannot start import fixture worker.'); }
        fclose($workerPipes[0]); $workers[] = $process; $pipes[] = $workerPipes;
    }
    $deadline = microtime(true) + 10;
    do {
        $q = $observer->prepare('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE INFO = ?');
        $q->execute(['UPDATE assetState SET asRevision = asRevision WHERE asID = 1']);
        $waiting = (int)$q->fetchColumn();
        if ($waiting >= 2) { break; }
        usleep(20000);
    } while (microtime(true) < $deadline);
    verify($waiting === 2, 'two concurrent imports wait on the shared catalog lock');
    $db->commit();
    $results = [];
    foreach ($workers as $i => $process) {
        $output = stream_get_contents($pipes[$i][1]); $errors = stream_get_contents($pipes[$i][2]);
        fclose($pipes[$i][1]); fclose($pipes[$i][2]);
        $status = proc_close($process); unset($workers[$i]);
        if ($status !== 0) { throw new RuntimeException('Import worker failed: ' . $errors); }
        $results[] = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
    }
    verify(count(array_filter($results, static function ($r) { return isset($r['imported']); })) === 1
        && count(array_filter($results, static function ($r) { return isset($r['stale']); })) === 1,
        'one import commits and the other rejects its stale preview');
    verify($repository->revision() === $revision + 1, 'concurrent imports increment revision only once');
    verify($db->query('SELECT * FROM inventory ORDER BY iID')->fetchAll(PDO::FETCH_ASSOC) === $inventoryBefore,
        'concurrent configuration imports do not edit inventory');
} finally {
    if ($db->inTransaction()) { $db->rollBack(); }
    foreach ($workers as $i=>$process) {
        proc_terminate($process); fclose($pipes[$i][1]); fclose($pipes[$i][2]); proc_close($process);
    }
}
echo "Concurrent import fixtures passed (isolated MariaDB).\n";
