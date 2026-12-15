<?php
require __DIR__ . '/bootstrap.php';
$web = $argv[1] ?? '';
$options = '';
// A Windows portable CLI may have no php.ini; command-line -d settings are
// not inherited by child processes. Normal configured PHP needs no additions.
if (!php_ini_loaded_file()) {
    $options = ' -d ' . escapeshellarg('extension_dir=' . ini_get('extension_dir'));
    foreach (['pdo_sqlite', 'gettext', 'mbstring', 'sockets', 'openssl'] as $extension) {
        $options .= ' -d ' . escapeshellarg('extension=' . $extension);
    }
}
$command = escapeshellarg(PHP_BINARY) . $options . ' ' . escapeshellarg(__DIR__ . '/runtime-dispatch.php')
    . ' ' . escapeshellarg($web) . ' export';
exec($command, $lines, $status);
verify($status === 0, 'real dispatcher download exits successfully');
$json = implode("\n", $lines);
$catalog = \FOG\Plugins\AssetManagement\Util\Configuration::decode($json);
verify($catalog === ['version'=>1,'types'=>[],'manufacturers'=>[],'rules'=>[]], 'download is standalone portable JSON with no page wrapper or native inventory');
