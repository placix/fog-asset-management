<?php
declare(strict_types=1);

use FOG\Items\Plugin;

require __DIR__ . '/bootstrap.php';

[$script, $web, $archive] = $argv;
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'asset-native-package-' . bin2hex(random_bytes(8));
if (!mkdir($work, 0700) || !mkdir($work . '/plugins', 0700) || !mkdir($work . '/cache', 0700)) {
    throw new RuntimeException('Cannot initialize a private fixture directory.');
}
define('DS', DIRECTORY_SEPARATOR);
define('BASEPATH', realpath($web) . DS);
define('FOG_PLUGIN_DIR', $work . '/plugins');
define('FOG_CACHE_DIR', $work . '/cache');
define('FOG_VERSION', $argv[3] ?? '1.7.1');
if (!function_exists('_')) {
    function _($message) { return $message; }
}
require $web . '/commons/init.php';
spl_autoload_register(static function (string $class) use ($web): void {
    if (strpos($class, 'FOG\\') !== 0) { return; }
    $path = $web . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($path)) { require $path; }
});
try {
    for ($pass = 0; $pass < 2; $pass++) {
        $staged = Plugin::stageArchive($archive);
        verify(!isset($staged['error']), 'native FOG stages the archive: ' . ($staged['error'] ?? 'accepted'));
        verify($staged['name'] === 'assetmanagement' && $staged['files'] === 20
            && $staged['sha256'] === hash_file('sha256', $archive), 'native review shows slug, files and checksum');
        verify($staged['upgrade'] === ($pass === 1), 'native review distinguishes new upload from replacement');
        $committed = Plugin::commitStaged($staged['token']);
        verify(($committed['name'] ?? null) === 'assetmanagement' && $committed['upgrade'] === ($pass === 1),
            'native commit places the new or replacement package in the isolated external root');
        verify(is_file(FOG_PLUGIN_DIR . '/assetmanagement/js/fog.fogassetmanagement.list.js'),
            'expected plugin assets are present after native commit');
    }
} finally {
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        if ($item->isDir() && !$item->isLink()) { rmdir($item->getPathname()); }
        else { unlink($item->getPathname()); }
    }
    rmdir($work);
}
