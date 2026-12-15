<?php
require_once __DIR__ . '/schema-fixture.php';
spl_autoload_register(static function ($class) {
    $prefix = 'FOG\\Plugins\\AssetManagement\\';
    if (strpos($class, $prefix) === 0) {
        require __DIR__ . '/../assetmanagement/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

function verify($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
    echo 'PASS: ' . $message . "\n";
}

function fails(callable $work, string $message): void
{
    try {
        $work();
    } catch (InvalidArgumentException | RuntimeException $error) {
        verify(true, $message);
        return;
    }
    throw new RuntimeException('FAIL: ' . $message);
}
