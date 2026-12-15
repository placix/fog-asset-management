<?php
require __DIR__ . '/run.php';

use FOG\Plugins\AssetManagement\Util\ModelMatcher;

$insertHost = $db->prepare('INSERT INTO hosts VALUES (?, ?)');
$insertInventory = $db->prepare('INSERT INTO inventory VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
foreach ([
    [10, 'Example Systems', '40AA', 'MANUAL'], [11, ' EXAMPLE  SYSTEMS ', '40AA', ''],
    [12, 'Example Systems', '40AB', ''], [13, 'Other Manufacturer', '40AA', ''],
    [14, '', 'UNRESOLVED', ''], [15, 'UNKNOWN', '40UN', ''],
    [16, 'Single Vendor', 'Q100', ''], [17, 'Single Vendor', 'Q200', ''], [18, 'Single Vendor', '', ''],
] as [$id, $manufacturer, $model, $type]) {
    $insertHost->execute([$id, 'mapping-test-' . $id]);
    $insertInventory->execute([$id, $id, sprintf('%06d-A', $id), $type, $manufacturer, $model, '', '', 'serial' . $id]);
}
$find = static function (array $models, string $manufacturer, string $model): array {
    foreach ($models as $entry) {
        if (\FOG\Plugins\AssetManagement\Util\Catalog::normalize($entry['manufacturer'])
            === \FOG\Plugins\AssetManagement\Util\Catalog::normalize($manufacturer) && $entry['model'] === $model) { return $entry; }
    }
    throw new RuntimeException('Missing discovered model fixture.');
};
$models = $repository->discoveredModels();
$aliasDiscovery = \FOG\Plugins\AssetManagement\Util\ModelMappings::discover([
    ['manufacturer' => 'Northstar Devices', 'model' => 'ALIAS-DEMO', 'hostCount' => 1],
    ['manufacturer' => 'Northstar Devices Ltd', 'model' => 'ALIAS-DEMO', 'hostCount' => 1],
], $repository->catalog());
verify(!array_filter($aliasDiscovery, static function ($row) { return $row['review']; }), 'configured manufacturer aliases do not create false cross-manufacturer ambiguity');
$a = $find($models, 'Example Systems', '40AA');
verify($a['hostCount'] === 2, 'discovery combines insignificant manufacturer whitespace and case');
verify($a['review'] && $a['status'] === 'unmatched', 'same model across manufacturers requires explicit review');
verify(!$find($models, '', 'UNRESOLVED')['available'], 'missing manufacturer is unavailable for ordinary assignment');
verify(!$find($models, 'UNKNOWN', '40UN')['available'], 'placeholder manufacturer requires review in advanced settings');
verify(!$find($models, 'Single Vendor', '')['available'], 'empty model is unavailable for ordinary assignment');
$one = $find($models, 'Single Vendor', 'Q100');
$two = $find($models, 'Single Vendor', 'Q200');
$before = $repository->catalog();
$repository->saveModels($repository->revision(), 'S01', 'Workstation family', [$one['token'], $two['token']], [], [], '', false);
$after = $repository->catalog();
verify(count($after['rules']) === count($before['rules']) + 2, 'single save associates multiple discovered models with a new type');
verify(count($after['manufacturers']) === count($before['manufacturers']) + 1, 'manufacturer context is provisioned internally once');
$matcher = new ModelMatcher($after);
verify($matcher->match(['sysman' => 'single vendor', 'sysproduct' => ' q100 '])['internal_type'] === 'S01', 'simplified association uses normalized exact hardware model');
verify($matcher->match(['sysman' => 'Single Vendor', 'sysproduct' => 'Q100-EXT'])['status'] === 'unmatched', 'short identifiers never silently become prefixes');
$repository->saveModels($repository->revision(), 'S01', 'Revised alias', [$one['token']], [], ['Q300', 'q300'], '', true);
$saved = $repository->catalog();
verify(count($saved['rules']) === count($after['rules']) + 1, 'existing associations and normalized manual duplicates remain idempotent');
verify((new ModelMatcher($saved))->match(['sysman' => 'Single Vendor', 'sysproduct' => 'Q300'])['alias'] === 'Revised alias', 'alias editing and manual model addition share one save');
fails(static function () use ($repository, $a) {
    $repository->saveModels($repository->revision(), 'E01', 'Reviewed family', [$a['token']], [], [], '', false);
}, 'cross-manufacturer discovery cannot be assigned without review');
$repository->saveModels($repository->revision(), 'E01', 'Reviewed family', [$a['token']], [], [], '', true);
verify((new ModelMatcher($repository->catalog()))->match(['sysman' => 'Example Systems', 'sysproduct' => '40AA'])['internal_type'] === 'E01', 'reviewed pair gets a manufacturer-scoped mapping');
verify((new ModelMatcher($repository->catalog()))->match(['sysman' => 'Other Manufacturer', 'sysproduct' => '40AA'])['status'] === 'unmatched', 'same model from another manufacturer is not guessed');
fails(static function () use ($repository, $one) {
    $repository->saveModels($repository->revision(), 'WRONG', 'Other type', [$one['token']], [], [], '', false);
}, 'existing exact association cannot be reassigned silently');
fails(static function () use ($repository) {
    $repository->saveModels($repository->revision(), 'NO-VENDOR', 'Unseen', [], [], ['X100'], '', true);
}, 'manual model without reliable manufacturer context is rejected');
fails(static function () use ($repository) {
    $repository->saveModels($repository->revision(), 'S01', '', [], [], ['Q400'], '', false);
}, 'manual identifiers require reviewed manufacturer context');
fails(static function () use ($repository) {
    $repository->saveModels($repository->revision(), 'S01', '', ['invented-token'], [], [], '', true);
}, 'unknown or out-of-scope discovery selections rejected');
$hidden = $find($task->discoveredModels(), 'Northstar Devices', 'CHANGED');
fails(static function () use ($repository, $hidden) {
    $repository->saveModels($repository->revision(), 'HIDDEN', 'Hidden hardware', [$hidden['token']], [], [], '', true);
}, 'discovered model outside the administrative host scope cannot be submitted');
$catalog = $repository->catalog();
$remove = null;
$advanced = null;
foreach ($catalog['rules'] as $index => $rule) {
    if ($rule['type'] === 'S01' && $rule['pattern'] === 'Q200') { $remove = (string)$index; }
    if ($rule['source'] !== 'sysproduct') { $advanced = (string)$index; }
}
$repository->saveModels($repository->revision(), 'S01', '', [], [$remove], [], '', false);
verify((new ModelMatcher($repository->catalog()))->match(['sysman' => 'Single Vendor', 'sysproduct' => 'Q200'])['status'] === 'unmatched', 'association removal preserves the type while removing only selected exact model');
fails(static function () use ($repository, $advanced) {
    $repository->saveModels($repository->revision(), 'T11', '', [], [$advanced], [], '', false);
}, 'simplified removal cannot delete an alternative-source rule');
foreach ($before['rules'] as $rule) {
    verify(in_array($rule, $repository->catalog()['rules'], true), 'existing 0.2.1 rule preserved after simplified catalog saves');
}
verify((new ModelMatcher($repository->catalog()))->match(['sysman' => 'northstar devices ltd', 'sysproduct' => 'A100-ZZ9'])['internal_type'] === 'T11', 'existing manufacturer alias and prefix still work');
verify((new ModelMatcher($repository->catalog()))->match(['sysman' => 'Northstar Devices', 'sysversion' => 'WORKSTATION A'])['internal_type'] === 'T11', 'existing alternate inventory source remains available');
$repository->editCatalog($repository->revision(), static function ($catalog) {
    foreach ($catalog['types'] as &$type) { if ($type['code'] === 'T11') { $type['description'] = 'Retained legacy description'; } }
    unset($type);
    return $catalog;
});
$repository->saveModels($repository->revision(), 'T11', 'Legacy alias updated', [], [], [], '', false);
$descriptions = array_column($repository->catalog()['types'], 'description', 'code');
verify($descriptions['T11'] === 'Retained legacy description', 'normal alias editing preserves legacy advanced descriptions');
$revision = $repository->revision();
fails(static function () use ($repository, $revision) {
    $repository->saveModels($revision - 1, 'S01', 'Stale alias', [], [], [], '', false);
}, 'stale unified form changes are rejected');
$task->reconcile();
verify($db->query('SELECT iOtherTag1 FROM inventory WHERE iID = 10')->fetchColumn() === 'MANUAL', 'simplified mappings preserve manually maintained device type');
verify($db->query('SELECT iOtherTag FROM inventory WHERE iID = 10')->fetchColumn() === '000010-A', 'simplified mapping and reconciliation preserve leading-zero asset');
verify($db->query('SELECT iOtherTag1 FROM inventory WHERE iID = 16')->fetchColumn() === 'S01', 'automatic reconciliation consumes ordinary model mappings');
verify($db->query('SELECT iOtherTag1 FROM inventory WHERE iID = 17')->fetchColumn() === '', 'removed model remains unassigned when its host type was empty');
echo "Simplified model mapping fixtures passed; no live FOG browser was used.\n";
