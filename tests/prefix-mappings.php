<?php
ob_start();
require __DIR__ . '/model-mappings.php';

use FOG\Plugins\AssetManagement\Util\ModelMappings;
use FOG\Plugins\AssetManagement\Util\ModelMatcher;
use FOG\Plugins\AssetManagement\Util\Configuration;

foreach ([[1501,'LENOVO','20N5S4430H'],[1502,' lenovo ','20N5S4430H'],[1503,'LENOVO','20N44A'],
    [1504,'Other Maker','20N5S4430H'],[1505,'','20N5S4430H'],[1506,'UNKNOWN','20N5S4430H']] as [$id,$manufacturer,$model]) {
    $insertHost->execute([$id,'prefix-fixture-' . $id]);
    $insertInventory->execute([$id,$id,sprintf('%06d',$id),'',$manufacturer,$model,'','','']);
}
$repository->saveModels($repository->revision(),'OTHER','Other family',[],[],['20N5S4430H'],'Other Maker',true);
$beforeInventory = $db->query('SELECT * FROM inventory ORDER BY iID')->fetchAll(PDO::FETCH_ASSOC);
$before = $repository->catalog(); $revision = $repository->revision();
$arguments = ['T590','ThinkPad T590',[],[],['20N4*','20n5*'],'LENOVO',true,[]];
$plan = $repository->previewModels(...array_merge([$revision],$arguments));
verify(!$plan['blocked'] && $repository->catalog() === $before && $repository->revision() === $revision, 'prefix preview is read-only');
$matching = array_values(array_filter($plan['rows'], static function ($row) { return $row['status'] === 'Matching hardware model'; }));
verify(count($matching) === 2 && array_sum(array_column($matching,'hostCount')) === 3, 'preview counts distinct normalized model groups and scoped registered hosts');
verify(in_array('Different manufacturer; not matched',array_column($plan['rows'],'status'),true)
    && in_array('Unknown or incomplete manufacturer/model; review required',array_column($plan['rows'],'status'),true), 'preview distinguishes another manufacturer from incomplete manufacturer information');
fails(static function () use ($repository,$revision,$arguments) { $repository->saveModels(...array_merge([$revision],$arguments)); }, 'prefix write cannot skip preview confirmation');
$repository->saveModels(...array_merge([$revision],$arguments,[ModelMappings::digest($plan)]));
$match = (new ModelMatcher($repository->catalog()))->match(['sysman'=>' lenovo ','sysproduct'=>'20n5s4430h']);
verify($match['internal_type'] === 'T590' && $match['alias'] === 'ThinkPad T590' && $match['rules'][0]['mode'] === 'prefix', '20N5 family recognizes the extended model through unchanged matching engine');
verify((new ModelMatcher($repository->catalog()))->match(['sysman'=>'LENOVO','sysproduct'=>'20N44A'])['internal_type'] === 'T590', 'multiple prefixes target one internal device type');
verify((new ModelMatcher($repository->catalog()))->match(['sysman'=>'Other Maker','sysproduct'=>'20N5S4430H'])['internal_type'] === 'OTHER', 'manufacturer-specific prefix does not absorb another manufacturer');
foreach ($before['rules'] as $rule) { verify(in_array($rule,$repository->catalog()['rules'],true), 'existing exact/prefix/alternative rule preserved'); }
$normal = array_values(array_filter($repository->catalog()['rules'], static function ($rule) { return $rule['type'] === 'T590'; }));
verify(array_column($normal,'pattern') === ['20N4','20N5'] && array_column($normal,'mode') === ['prefix','prefix'], 'wildcard is UI notation; normalized bare pattern and mode are stored');
$discovery = array_values(array_filter($repository->discoveredModels(), static function ($row) {
    return \FOG\Plugins\AssetManagement\Util\Catalog::normalize($row['manufacturer']) === 'LENOVO' && $row['model'] === '20N5S4430H';
}));
verify($discovery[0]['status'] === 'matched' && $discovery[0]['type'] === 'T590' && $discovery[0]['rules'][0]['pattern'] === '20N5', 'native model discovery reports prefix match and winning rule');
$repository->saveModels($repository->revision(),'T590','',[],[],['88AA','20N6FULL'],'LENOVO',true);
verify((new ModelMatcher($repository->catalog()))->match(['sysman'=>'LENOVO','sysproduct'=>'88AA-extra'])['status'] === 'unmatched', 'existing exact identifier never silently becomes a prefix');
$index = static function (string $pattern, string $mode) use ($repository): string {
    foreach ($repository->catalog()['rules'] as $i=>$rule) { if ($rule['type'] === 'T590' && $rule['pattern'] === $pattern && $rule['mode'] === $mode) { return (string)$i; } }
    throw new RuntimeException('Missing fixture rule.');
};
$convert = ['T590','',[],[],[],'',false,[$index('88AA','exact')]];
$conversion = $repository->previewModels(...array_merge([$repository->revision()],$convert));
verify(count($conversion['changes']) === 2 && $conversion['changes'][0]['action'] === 'Add' && $conversion['changes'][1]['action'] === 'Remove', 'explicit conversion previews removal of exact and addition of prefix');
$repository->saveModels(...array_merge([$repository->revision()],$convert,[ModelMappings::digest($conversion)]));
verify((new ModelMatcher($repository->catalog()))->match(['sysman'=>'LENOVO','sysproduct'=>'88AA-extra'])['internal_type'] === 'T590', 'explicit exact-to-prefix conversion enables extended identifiers');
verify($index('20N6FULL','exact') !== '', 'exact and prefix associations coexist in one type');
foreach (['*','AB*','20*N5','20N5**','20N5*X','**20N5'] as $bad) {
    fails(static function () use ($bad) { ModelMappings::identifier($bad); }, 'invalid wildcard or too-short prefix rejected: ' . $bad);
}
verify(ModelMappings::identifier('ABCD[0-9]')['mode'] === 'exact', 'regex-looking text remains a literal exact identifier');
fails(static function () use ($repository) {
    $repository->previewModels($repository->revision(),'T590','',[],[],['20N55*'],'LENOVO',true);
}, 'overlapping prefix validation remains effective');
fails(static function () use ($repository) {
    $repository->previewModels($repository->revision(),'UNRESOLVED','Unresolved',[],[],['ABCD*'],'',true);
}, 'prefix cannot infer a missing manufacturer');
$repository->saveModels($repository->revision(),'CONFLICT','Existing exact',[],[],['77AAFULL'],'LENOVO',true);
$conflictArgs = ['T590','',[],[],['77AA*'],'LENOVO',true,[]];
$conflict = $repository->previewModels(...array_merge([$repository->revision()],$conflictArgs));
verify($conflict['blocked'] && $conflict['conflicts'][0]['type'] === 'CONFLICT', 'prefix preview blocks another type\'s exact association even before hardware is inventoried');
fails(static function () use ($repository,$conflictArgs,$conflict) {
    $repository->saveModels(...array_merge([$repository->revision()],$conflictArgs,[ModelMappings::digest($conflict)]));
}, 'confirmation cannot overwrite conflicting assignments');
$future = ['T590','',[],[],['FUTURE-MODEL-*'],'LENOVO',true,[]];
$preview = $repository->previewModels(...array_merge([$repository->revision()],$future));
verify(in_array('Existing compatible mapping',array_column($preview['rows'],'status'),true), 'prefix preview identifies already compatible type mappings');
$insertHost->execute([1507,'arrived-after-preview']);
$insertInventory->execute([1507,1507,'001507','','LENOVO','FUTURE-MODEL-001','','','']);
$beforeInventory = $db->query('SELECT * FROM inventory ORDER BY iID')->fetchAll(PDO::FETCH_ASSOC);
fails(static function () use ($repository,$future,$preview) {
    $repository->saveModels(...array_merge([$repository->revision()],$future,[ModelMappings::digest($preview)]));
}, 'changed discovery invalidates the reviewed preview');
$preview = $repository->previewModels(...array_merge([$repository->revision()],$future));
$catalogBefore = $repository->catalog(); $revisionBefore = $repository->revision();
$db->exec($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
    ? "CREATE TRIGGER prefix_audit_failure BEFORE INSERT ON assetAudit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture'"
    : "CREATE TRIGGER prefix_audit_failure BEFORE INSERT ON assetAudit BEGIN SELECT RAISE(ABORT,'fixture'); END");
fails(static function () use ($repository,$future,$preview) {
    $repository->saveModels(...array_merge([$repository->revision()],$future,[ModelMappings::digest($preview)]));
}, 'prefix audit-write failure rejects the transaction');
$db->exec('DROP TRIGGER prefix_audit_failure');
verify($repository->catalog() === $catalogBefore && $repository->revision() === $revisionBefore && !$db->inTransaction(), 'prefix failure rolls back rules, metadata, revision and audit');
$repository->saveModels(...array_merge([$repository->revision()],$future,[ModelMappings::digest($preview)]));
verify((new ModelMatcher($repository->catalog()))->match(['sysman'=>'LENOVO','sysproduct'=>'FUTURE-MODEL-001'])['internal_type'] === 'T590', 'reviewed arbitrary-length prefix is not a four-character manufacturer shortcut');
$export = Configuration::decode(Configuration::encode($repository->catalog()));
$repository->saveModels($repository->revision(),'T590','',[],[$index('20N5','prefix')],[],'',false);
verify((new ModelMatcher($repository->catalog()))->match(['sysman'=>'LENOVO','sysproduct'=>'20N5S4430H'])['status'] === 'unmatched', 'ordinary interface removes prefix association');
$repository->importConfiguration($export,$repository->revision(),'merge',false,true);
verify((new ModelMatcher($repository->catalog()))->match(['sysman'=>'LENOVO','sysproduct'=>'20N5S4430H'])['rules'][0]['mode'] === 'prefix', 'JSON export and repository import restore prefix behavior without losing mode');
verify($db->query('SELECT * FROM inventory ORDER BY iID')->fetchAll(PDO::FETCH_ASSOC) === $beforeInventory, 'prefix previews, saves, conversion, removal and import preserve native inventory');
$db->exec("UPDATE inventory SET iOtherTag1='MANUAL' WHERE iID=1503");
$task->reconcile();
verify($db->query('SELECT iOtherTag1 FROM inventory WHERE iID=1501')->fetchColumn() === 'T590'
    && $db->query('SELECT iOtherTag FROM inventory WHERE iID=1501')->fetchColumn() === '001501', 'existing automatic reconciliation consumes ordinary prefix rules and retains the asset string');
verify($db->query('SELECT iOtherTag1 FROM inventory WHERE iID=1503')->fetchColumn() === 'MANUAL', 'automatic reconciliation still protects nonempty manual overrides');
ob_end_flush();
echo "Prefix mapping fixtures passed; no live FOG server used.\n";
