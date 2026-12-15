<?php

declare(strict_types=1);

require_once __DIR__ . '/../assetmanagement/src/Util/ModelMatcher.php';

use FOG\Plugins\AssetManagement\Util\ModelMatcher;

$catalog = json_decode(file_get_contents(__DIR__ . '/../examples/model-mappings.json'), true, 512, JSON_THROW_ON_ERROR);
$matcher = new ModelMatcher($catalog);
$passed = 0;

function check(bool $condition, string $description): void
{
    global $passed;
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $description);
    }
    echo 'PASS: ' . $description . "\n";
    $passed++;
}

foreach (['A100', 'A100-ZZ9', 'A110-04'] as $model) {
    $result = $matcher->match(['sysman' => 'Northstar Devices', 'sysproduct' => $model]);
    check($result['status'] === 'matched' && $result['internal_type'] === 'T11', 'multiple model identifiers: ' . $model);
}
$result = $matcher->match(['sysman' => '  northstar   devices LTD  ', 'sysproduct' => ' a100  ']);
check($result['status'] === 'matched' && $result['internal_type'] === 'T11', 'manufacturer aliases and normalized whitespace/case');
$result = $matcher->match(['sysman' => 'Bluepeak Computing', 'sysproduct' => 'A100']);
check($result['status'] === 'unmatched', 'different manufacturer does not inherit rules');
$result = $matcher->match(['sysman' => 'Northstar Devices', 'sysversion' => 'Workstation A']);
check($result['status'] === 'matched' && $result['internal_type'] === 'T11', 'alternate FOS inventory source');
$result = $matcher->match(['sysman' => 'Northstar Devices', 'sysproduct' => 'UNKNOWN']);
check($result['status'] === 'unmatched', 'unknown model is not classified');
$result = $matcher->match(['sysman' => 'Unknown Inc.', 'sysproduct' => 'A100']);
check($result['status'] === 'unmatched', 'unknown manufacturer is not classified');

$conflict = $catalog;
$conflict['rules'][] = ['manufacturer' => 'northstar', 'source' => 'sysproduct', 'mode' => 'exact', 'pattern' => 'A100', 'type' => 'T12'];
$result = (new ModelMatcher($conflict))->match(['sysman' => 'Northstar Devices', 'sysproduct' => 'A100']);
check($result['status'] === 'ambiguous', 'conflicting exact rules are rejected');

$precedence = $catalog;
$precedence['rules'][] = ['manufacturer' => 'northstar', 'source' => 'sysproduct', 'mode' => 'prefix', 'pattern' => 'A100', 'type' => 'T12'];
$result = (new ModelMatcher($precedence))->match(['sysman' => 'Northstar Devices', 'sysproduct' => 'A100']);
check($result['status'] === 'matched' && $result['internal_type'] === 'T11', 'exact outranks prefix');
$result = (new ModelMatcher($precedence))->match(['sysman' => 'Northstar Devices', 'sysproduct' => 'A100-ZZ9']);
check($result['status'] === 'ambiguous', 'overlapping prefixes cannot silently choose a type');

$invalid = $catalog;
$invalid['rules'][] = ['manufacturer' => 'northstar', 'source' => 'sysproduct', 'mode' => 'prefix', 'pattern' => '   ', 'type' => 'T11'];
$rejected = false;
try {
    new ModelMatcher($invalid);
} catch (InvalidArgumentException $error) {
    $rejected = true;
}
check($rejected, 'empty matching pattern rejected');

$aliasCollision = $catalog;
$aliasCollision['manufacturers'][1]['names'][] = 'Northstar Devices';
$rejected = false;
try {
    new ModelMatcher($aliasCollision);
} catch (InvalidArgumentException $error) {
    $rejected = true;
}
check($rejected, 'colliding manufacturer aliases rejected');

echo "All {$passed} matcher checks passed.\n";
