<?php
// Reuse the isolated repository/page harness; no native FOG request or browser is started.
ob_start();
require __DIR__ . '/page-actions.php';

$hostInsert = $db->prepare('INSERT INTO hosts VALUES (?, ?)');
$inventoryInsert = $db->prepare('INSERT INTO inventory VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
foreach ([
    [10, 'native-target', '150511', 'TYPE-A'], [11, '150511-hostname', 'OTHER', 'TYPE-B'],
    [12, 'leading-first', '000123', 'TYPE-A'], [13, 'leading-second', '000123', 'TYPE-B'],
    [14, 'plain-number', '123', 'TYPE-A'], [16, '<script>unsafe-host</script>', 'HOSTILE', ''],
] as [$id, $name, $asset, $type]) {
    $hostInsert->execute([$id, $name]);
    $inventoryInsert->execute([$id, $id, $asset, $type, 'Example Systems', '40AA', '', '', 'serial' . $id]);
}
$db->exec("UPDATE inventory SET iOtherTag = '000123' WHERE iHostID = 4");
$inventoryInsert->execute([17, 999, 'ORPHAN', '', '', '', '', '', '']);
$hostInsert->execute([18, 'no-inventory']);
$render = static function (array $query) use ($page): string {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = $query;
    ob_start();
    $page->index();
    return ob_get_clean();
};
verify(array_column($repository->rows('150511', '', 'hostName', 0, 'asset'), 'hostID') == [10], 'exact asset search does not fall through to matching hostnames');
verify(array_column($repository->rows('150511', '', 'hostName', 0, 'hostname'), 'hostID') == [11], 'explicit hostname search remains available');
verify(count($repository->rows('150511', '', 'hostName', 0, 'all')) === 2, 'legacy combined search remains selectable');
verify(array_column($repository->rows('000123', '', 'hostName', 0, 'asset'), 'hostID') == [12, 13], 'leading-zero exact lookup excludes numeric equivalent and out-of-scope host');
verify($repository->assetLookup('000123') === ['hosts' => 2, 'records' => 2, 'inconsistent' => false], 'duplicate counts include only visible registered hosts');
verify($repository->assetLookup('ORPHAN') === ['hosts' => 0, 'records' => 0, 'inconsistent' => false], 'orphan inventory is not a registered-host lookup result');
verify(!in_array(18, array_map('intval', array_column($repository->rows(), 'hostID')), true), 'host without inventory is not fabricated into an asset result');
verify($repository->assetLookup('MISSING') === ['hosts' => 0, 'records' => 0, 'inconsistent' => false], 'missing asset returns no fabricated host');
fails(static function () use ($repository) { $repository->rows('', '', 'hostName', 0, 'asset OR 1=1'); }, 'search mode allowlist rejects crafted query input');
$html = $render(['search' => '150511', 'id' => '4']);
verify(strpos($html, 'href="../management/index.php?node=host&sub=edit&id=10"') !== false, 'registered hostname links to its actual native FOG host ID');
verify(strpos($html, 'sub=edit&id=4"') === false && strpos($html, 'sub=edit&id=11"') === false, 'crafted host ID and hostname collision cannot introduce other links');
verify(strpos($html, 'One registered host in your scope') !== false, 'unique asset result is identified clearly');
verify(strpos($html, 'data-request=') !== false && strpos($html, '150511') !== false, 'pagination retains exact search mode and asset string');
$html = $render(['search' => 'MISSING']);
verify(strpos($html, 'No registered hosts in your scope have this asset number.') !== false
    && strpos($html, 'node=host&sub=edit') === false, 'missing asset produces an explicit message without native host links');
$html = $render(['search' => '000123']);
verify(strpos($html, 'duplicate or inconsistent inventory records') !== false
    && strpos($html, 'sub=edit&id=12"') !== false && strpos($html, 'sub=edit&id=13"') !== false,
    'duplicate asset displays both visible host choices and a warning');
verify(strpos($html, 'No host is selected automatically.') !== false && strpos($html, 'sub=edit&id=4"') === false,
    'ambiguous asset does not auto-select or expose an inaccessible host');
$html = $render(['search' => '000123', 'type' => 'TYPE-A']);
verify(strpos($html, 'duplicate or inconsistent inventory records') !== false
    && strpos($html, 'sub=edit&id=13"') === false, 'type filtering cannot hide ambiguity in the underlying exact lookup');
$html = $render(['search' => '150511', 'page' => '1']);
verify(strpos($html, 'id=10') !== false && strpos($html, '>Next</a>') === false, 'legacy page URL does not override the native table request');
\FOG\Auth\Authorization::$hostView = false;
$html = $render(['search' => '150511']);
verify(strpos($html, 'native-target') === false && strpos($html, 'node=host&sub=edit') === false,
    'plugin permission alone does not disclose native host inventory without host.view');
\FOG\Auth\Authorization::$hostView = true;
$html = $render(['search' => 'HOSTILE']);
verify(strpos($html, '<script>unsafe-host</script>') === false && strpos($html, '&lt;script&gt;unsafe-host') !== false,
    'linked hostnames remain HTML-escaped');
// Simulate duplicate native rows for the same host as a separate inconsistency.
$inventoryInsert->execute([19, 14, '123', '', 'Example Systems', '40AA', '', '', 'duplicate']);
verify($repository->assetLookup('123') === ['hosts' => 1, 'records' => 2, 'inconsistent' => true], 'one host with duplicate inventory is detected as inconsistent');
verify(strpos($render(['search' => '123']), 'duplicate or inconsistent inventory records') !== false,
    'duplicate inventory rows also produce a visible warning');
$db->exec("UPDATE inventory SET iOtherTag = 'OTHER-TAG' WHERE iID = 19");
verify($repository->assetLookup('123')['inconsistent']
    && strpos($render(['search' => '123']), 'duplicate or inconsistent inventory records') !== false,
    'contradictory tags on multiple inventory rows for one host are also flagged');
\FOG\Auth\Authorization::$manage = true;
$_SERVER['REQUEST_METHOD'] = 'POST';
$submit(['action' => 'preview', 'search' => '150511', 'searchBy' => 'asset', 'type' => '', 'sort' => 'hostName', 'page' => 0]);
verify(array_column($_SESSION['asset_preview']['rows'], 'hostID') === [10], 'reconciliation preview uses the displayed exact search semantics');
verify($db->query('SELECT iOtherTag FROM inventory WHERE iHostID = 10')->fetchColumn() === '150511', 'lookup and native navigation do not modify inventory');
echo "Host navigation/search fixtures passed; native authorization dependencies are mocked.\n";
ob_end_flush();
