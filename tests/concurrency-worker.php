<?php
require __DIR__ . '/bootstrap.php';
$db = new PDO(getenv('ASSET_TEST_DSN'), getenv('ASSET_TEST_USER') ?: null, getenv('ASSET_TEST_PASSWORD') ?: null);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$name = $db->query('SELECT DATABASE()')->fetchColumn();
if (strpos($name, 'asset_test_') !== 0) {
    throw new RuntimeException('Concurrency worker requires a disposable asset_test_* database.');
}
$repository = new \FOG\Plugins\AssetManagement\Util\Repository($db, static function () { return true; }, '1=1', 'concurrent-worker');
if (($argv[1] ?? '') === 'import') {
    $catalog = $repository->catalog();
    $catalog['types'][] = ['code'=>'CONCURRENT-IMPORT','alias'=>$argv[3], 'description'=>''];
    try {
        $repository->importConfiguration($catalog, (int)$argv[2], 'merge', false, true);
        echo json_encode(['imported'=>true]);
    } catch (RuntimeException $error) {
        if ($error->getMessage() !== 'Mappings changed. Preview the import again.') { throw $error; }
        echo json_encode(['stale'=>true]);
    }
    exit;
}
$count = $repository->reconcile();
echo json_encode(['assigned' => $count], JSON_THROW_ON_ERROR);
