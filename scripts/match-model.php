<?php

declare(strict_types=1);

require_once __DIR__ . '/../assetmanagement/src/Util/ModelMatcher.php';

use FOG\Plugins\AssetManagement\Util\ModelMatcher;

if ($argc < 4) {
    fwrite(STDERR, "Usage: php scripts/match-model.php <catalog.json> <manufacturer> <system_product> [system_version]\n");
    exit(2);
}
try {
    $json = file_get_contents($argv[1]);
    if ($json === false) {
        throw new RuntimeException('Cannot read catalog file.');
    }
    $catalog = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    $matcher = new ModelMatcher($catalog);
    $result = $matcher->match([
        'sysman' => $argv[2],
        'sysproduct' => $argv[3],
        'sysversion' => $argv[4] ?? '',
    ]);
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    exit($result['status'] === 'matched' ? 0 : 1);
} catch (Throwable $error) {
    fwrite(STDERR, 'Error: ' . $error->getMessage() . "\n");
    exit(2);
}
