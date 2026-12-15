<?php
require __DIR__ . '/bootstrap.php';
$web = $argv[1] ?? '';
$options = ' -d error_reporting=24575';
if (!php_ini_loaded_file()) {
    $options .= ' -d ' . escapeshellarg('extension_dir=' . ini_get('extension_dir'));
    foreach (['pdo_sqlite','gettext','mbstring','sockets','openssl'] as $extension) {
        $options .= ' -d ' . escapeshellarg('extension=' . $extension);
    }
}
foreach (['table-success','table-malformed','table-no-host-view','table-denied'] as $scenario) {
    $lines = [];
    exec(escapeshellarg(PHP_BINARY) . $options . ' ' . escapeshellarg(__DIR__ . '/runtime-dispatch.php')
        . ' ' . escapeshellarg($web) . ' ' . escapeshellarg($scenario), $lines, $status);
    verify($status === 0, 'real dispatcher table child completes: ' . $scenario);
    $body = implode("\n", $lines);
    if ($scenario === 'table-denied') { verify(strpos($body, '000123') === false && strpos($body, 'fixture-host') === false, 'native 403 plugin view denial emits no table inventory'); continue; }
    $response = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
    verify(isset($response['draw'],$response['recordsTotal'],$response['recordsFiltered'],$response['data']), 'standalone JSON table envelope without page wrapper');
    if ($scenario === 'table-malformed') { verify(isset($response['error']) && !$response['data'], 'malformed request returns a safe JSON error'); }
    elseif ($scenario === 'table-no-host-view') { verify($response['recordsTotal'] === 0 && !$response['data'], 'native host permission denial hides rows and total count'); }
    else { verify($response['draw'] === 19 && $response['recordsTotal'] === 1 && $response['data'][0]['assetNumber'] === '000123', 'native list dispatcher returns the scoped leading-zero asset'); }
}
