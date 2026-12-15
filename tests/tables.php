<?php
ob_start();
require __DIR__ . '/page-actions.php';
use FOG\Plugins\AssetManagement\Util\TableRequest;
use FOG\Plugins\AssetManagement\Util\Repository;
\FOG\Auth\Authorization::$manage = true;

$request = static function (array $data = []): array { return TableRequest::parse($data); };
$base = $repository->table($request());
verify(is_int($base['draw']) && is_int($base['recordsTotal']) && is_int($base['recordsFiltered']) && is_array($base['data']), 'DataTables integer counts and row envelope');
verify(count(array_unique(array_column($base['data'], 'hostID'))) === count($base['data']), 'duplicate inventory cannot duplicate table hosts');
foreach (['{"length":-1}','{"length":500}','{"start":-1}','{"draw":[]}', '{"search":{"value":[]}}',
    '{"search":{"regex":true}}', '{"searchBy":"asset OR 1=1"}', '{"order":[{"column":99,"dir":"asc"}]}',
    '{"order":[{"column":0,"dir":"asc;DELETE"}]}', '{"columns":[]}', '{"searchBuilder":{"criteria":[1]}}',
    'null', '[]', '{', str_repeat('x', 17000)] as $json) {
    if ($json === '[]') { continue; } // Empty options use the safe defaults.
    fails(static function () use ($json) { TableRequest::decode($json); }, 'malformed/unsupported table request rejected');
}
$db->exec("INSERT INTO hosts VALUES (810, 'leading-zero-host')");
$db->exec("INSERT INTO inventory VALUES (810,810,'000123','T11','Northstar Devices','A100','','','')");
$query = ['search'=>['value'=>'000123'], 'searchBy'=>'asset'];
verify(count($repository->table($request($query))['data']) === 1, 'exact leading-zero asset query');
verify($repository->table($request(['search'=>['value'=>'123']]))['recordsFiltered'] === 0, 'numeric-looking asset is not coerced to a leading-zero match');
verify($repository->table($request(['search'=>['value'=>'definitely-missing']]))['recordsFiltered'] === 0, 'empty result count is zero');
$db->exec("INSERT INTO hosts VALUES (811, 'without-inventory')");
verify(in_array(811, array_map('intval', array_column($repository->table($request())['data'],'hostID')), true), 'missing inventory still displays the authorized host');
verify($repository->table($request(['search'=>['value'=>'without-inventory'],'searchBy'=>'hostname']))['recordsFiltered'] === 1, 'hostname search includes a host without inventory');
$insert = $db->prepare('INSERT INTO inventory VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
$insert->execute([812,1,'DUPLICATE-OTHER-ROW','T11','','','','','']);
$duplicate = $repository->table($request(['search'=>['value'=>'DUPLICATE-OTHER-ROW']]));
verify($duplicate['recordsFiltered'] === 1 && (int)$duplicate['data'][0]['inventoryCount'] === 2
    && $duplicate['lookup']['inconsistent'], 'exact search finds a matching duplicate row and exposes inconsistency');
$parameters = ['draw'=>3,'length'=>10,'search'=>['value'=>'000123']];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['action'=>'preview','_csrf'=>'fixture-token','revision'=>$repository->revision(), 'tableRequest'=>json_encode($parameters)];
$post->invoke($page, $repository);
verify(array_column($_SESSION['asset_preview']['rows'],'hostID') === [810], 'native current-page request creates only its explicitly scoped preview');
verify($_SESSION['asset_preview']['rows'][0]['fingerprint'] === \FOG\Plugins\AssetManagement\Util\Assignment::fingerprint($repository->tagRow(810)),
    'native page preview fingerprint matches the original inventory writer contract');
$saved = $_SESSION['asset_preview'];
$repository->table($request(['start'=>10,'length'=>10]));
verify($_SESSION['asset_preview'] === $saved, 'table pagination cannot mutate the saved reconciliation selection/token');
$format = new ReflectionMethod($page, 'tableData'); $format->setAccessible(true);
$safe = $format->invoke($page, $repository, $request());
verify(strpos(json_encode($safe), '<script>alert') === false, 'DataTables cells escape hostile native strings');
$noScope = new Repository($db, static function () { return false; }, '1=0', 'denied');
$empty = $noScope->table($request());
verify($empty['recordsTotal'] === 0 && $empty['recordsFiltered'] === 0 && !$empty['data'], 'deny-all scope hides both rows and counts');
fails(static function () use ($noScope) { $noScope->tagRow(810); }, 'manual editor link cannot bypass host scope');

// Same lookup index as pinned native inventory, synthetic records only.
$db->exec('CREATE INDEX table_fixture_host ON inventory(iHostID)');
$hostInsert = $db->prepare('INSERT INTO hosts VALUES (?, ?)');
$index = 0; $measurements = [];
foreach ([100,1000,10000] as $size) {
    $db->beginTransaction();
    for (; $index < $size; $index++) {
        $id = 10000 + $index;
        $hostInsert->execute([$id, 'synthetic-' . sprintf('%05d', $index % 37)]);
        $insert->execute([$id,$id,'0000' . $index,$index % 2 ? 'T11' : 'T12','Northstar Devices','A100','','','serial-' . $index]);
    }
    $db->commit();
    $events = [];
    $scoped = new Repository($db, static function ($id) { return $id >= 10000 && $id % 10 !== 0; },
        'h.hostID >= 10000 AND h.hostID < 20000 AND h.hostID % 10 <> 0', 'scale-fixture',
        static function ($event, $details) use (&$events) { if ($event === 'database.statement') { $events[] = $details; } });
    $begin = microtime(true);
    $first = $scoped->table($request(['length'=>25]));
    $milliseconds = (microtime(true) - $begin) * 1000;
    verify($first['recordsTotal'] === (int)($size * 0.9) && $first['recordsFiltered'] === $first['recordsTotal']
        && count($first['data']) === 25, 'scoped counts and bounded first page for ' . $size . ' hosts');
    verify(count($events) === 3, 'constant three SQL statements for the table page, no per-row queries');
    $again = $scoped->table($request(['length'=>25]));
    verify(array_column($first['data'],'hostID') === array_column($again['data'],'hostID'), 'deterministic order with repeated hostnames');
    $last = $scoped->table($request(['start'=>$first['recordsTotal'] - 5, 'length'=>10]));
    verify(count($last['data']) === 5 && $scoped->table($request(['start'=>$first['recordsTotal'],'length'=>10]))['data'] === [], 'last and beyond-last page bounds');
    $target = $scoped->table($request(['search'=>['value'=>'0000' . ($size - 1)]]));
    verify($target['recordsFiltered'] === 1 && (int)$target['data'][0]['hostID'] === 10000 + $size - 1, 'exact search reaches the end of the authorized inventory');
    $typed = $scoped->table($request(['type'=>'T11','search'=>['value'=>'synthetic'],'searchBy'=>'hostname',
        'order'=>[['column'=>6,'dir'=>'desc']]]));
    verify($typed['recordsFiltered'] === $size / 2 && count($typed['data']) === 25, 'combined type/hostname filter and server sort');
    $formatted = $format->invoke($page, $scoped, $request(['length'=>25]));
    $bytes = strlen(json_encode($formatted));
    verify($bytes < 32768, 'formatted 25-row response stays below 32 KiB');
    $measurements[] = sprintf('%s %d hosts: %.2f ms, %d bytes, 3 page SQL statements', $db->getAttribute(PDO::ATTR_DRIVER_NAME), $size, $milliseconds, $bytes);
}
ob_end_clean();
echo implode("\n", $measurements) . "\nNative table boundary, scope, search, pagination and reconciliation fixtures passed.\n";
