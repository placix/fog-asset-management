<?php
declare(strict_types=1);
require __DIR__ . '/../scripts/validate-package.php';

$passed = 0;
function packageCheck(bool $condition, string $message): void
{
    global $passed;
    if (!$condition) { throw new RuntimeException('FAIL: ' . $message); }
    $passed++;
    echo 'PASS: ' . $message . "\n";
}

/** Construct raw headers so unsafe paths/link types are tested before any tar reader normalizes them. */
function tarMember(string $name, string $content = '', string $type = '0', string $link = '', string $prefix = ''): string
{
    $size = strlen($content);
    $header = str_pad($name, 100, "\0") . sprintf("%07o\0", 0644)
        . sprintf("%07o\0", 0) . sprintf("%07o\0", 0) . sprintf("%011o\0", $size)
        . sprintf("%011o\0", 0) . str_repeat(' ', 8) . $type . str_pad($link, 100, "\0")
        . "ustar\00000" . str_repeat("\0", 64) . sprintf("%07o\0", 0)
        . sprintf("%07o\0", 0) . str_pad($prefix, 155, "\0") . str_repeat("\0", 12);
    if (strlen($header) !== 512) { throw new RuntimeException('Invalid fixture header size.'); }
    $header = substr_replace($header, sprintf('%06o', array_sum(unpack('C*', $header))) . "\0 ", 148, 8);
    return $header . $content . str_repeat("\0", (512 - $size % 512) % 512);
}

function rejectsTar(string $tar, string $message): void
{
    $file = tempnam(sys_get_temp_dir(), 'asset-package-test-');
    if ($file === false) { throw new RuntimeException('Cannot create fixture file.'); }
    try {
        file_put_contents($file, gzencode($tar));
        $rejected = false;
        try { PluginPackage::validate($file); } catch (Throwable $error) { $rejected = true; }
        packageCheck($rejected, $message);
    } finally {
        unlink($file);
    }
}

$project = dirname(__DIR__);
$archive = $argv[1] ?? $project . '/dist/assetmanagement-0.4.10-fog171-172.tar.gz';
$hashes = PluginPackage::validate($archive);
packageCheck(count($hashes) === 20, 'exactly twenty required regular files under one plugin directory');
$contents = [];
foreach (PluginPackage::files() as $relative) {
    $source = $relative === 'assetmanagement/LICENSE' ? $project . '/LICENSE' : $project . '/' . $relative;
    $contents[$relative] = file_get_contents($source);
    packageCheck(hash_equals(hash_file('sha256', $source), $hashes[$relative]), 'packaged bytes match source: ' . $relative);
}
$phar = new PharData($archive, 0, null, Phar::TAR | Phar::GZ);
$readableFiles = 0;
foreach (new RecursiveIteratorIterator($phar) as $entry) {
    if ($entry->isFile()) { $readableFiles++; }
}
packageCheck($readableFiles === count(PluginPackage::files())
    && $phar['assetmanagement/config/plugin.config.php']->getContent() === $contents['assetmanagement/config/plugin.config.php'],
    'archive is readable by PharData, the FOG upload reader, with the expected manifest');
$root = tarMember('assetmanagement/', '', '5');
$members = [];
foreach ($contents as $name => $content) { $members[$name] = tarMember($name, $content); }
$end = str_repeat("\0", 1024);
$tar = $root . implode('', $members);

rejectsTar($tar . tarMember('LICENSE', $contents['assetmanagement/LICENSE']) . $end, 'regression: top-level LICENSE rejected');
rejectsTar($tar . tarMember('README.md', 'development README') . $end, 'top-level repository file rejected');
rejectsTar($tar . tarMember('other/', '', '5') . $end, 'second top-level directory rejected');
foreach (['/assetmanagement/unsafe', 'C:/assetmanagement/unsafe', '\\\\server\\share\\unsafe',
    'assetmanagement/../LICENSE', 'assetmanagement/./LICENSE', 'assetmanagement//LICENSE',
    'assetmanagement\\LICENSE'] as $unsafe) {
    rejectsTar($tar . tarMember($unsafe, 'unsafe') . $end, 'unsafe archive path rejected: ' . $unsafe);
}
rejectsTar($tar . tarMember('assetmanagement/LICENSE', 'unsafe', '0', '', '..') . $end, 'traversal in ustar prefix rejected');
foreach (['1' => 'hardlink', '2' => 'symlink', '6' => 'FIFO', 'x' => 'PAX path override', 'L' => 'GNU long name'] as $type => $label) {
    rejectsTar($tar . tarMember('assetmanagement/unsafe', '', (string)$type, 'LICENSE') . $end, $label . ' rejected');
}
foreach (['tests/fixture.php', '.git/config', 'docs/DEVELOPMENT.md', 'src/Util/Unrelated.php'] as $extra) {
    rejectsTar($tar . tarMember('assetmanagement/' . $extra, 'unrelated') . $end, 'unexpected development file rejected: ' . $extra);
}
rejectsTar($tar . $members['assetmanagement/LICENSE'] . $end, 'duplicate member rejected');
$manifestName = 'assetmanagement/config/plugin.config.php';
$manifest = $contents[$manifestName];
$withoutManifest = $members;
unset($withoutManifest[$manifestName]);
rejectsTar($root . implode('', $withoutManifest) . $end, 'missing manifest rejected');
$withoutLicense = $members;
unset($withoutLicense['assetmanagement/LICENSE']);
rejectsTar($root . implode('', $withoutLicense) . $end, 'missing license rejected');
foreach ([
    str_replace("'name' => 'assetmanagement'", "'name' => 'differentplugin'", $manifest) => 'manifest name mismatch',
    str_replace("'version' => '0.4.10'", "'version' => '9.9.9'", $manifest) => 'manifest version mismatch',
    "<?php \$fog_plugin = ['name' => 'assetmanagement' 'version' => '0.4.8'];" => 'invalid PHP syntax',
    $manifest . "\nexit('Manifest executed');" => 'executable manifest suffix',
] as $badManifest => $label) {
    rejectsTar($root . implode('', $withoutManifest) . tarMember($manifestName, $badManifest) . $end, $label . ' rejected without executing PHP');
}
rejectsTar(substr_replace($tar, 'X', 0, 1) . $end, 'invalid header checksum rejected');
rejectsTar(substr($tar, 0, -30), 'truncated archive rejected');
rejectsTar($tar . $end . tarMember('LICENSE', 'hidden'), 'members hidden after end marker rejected');
echo "Packaging validation: $passed checks passed.\n";
