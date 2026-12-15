<?php
// Synthetic catalog/page/SQL integration; no running FOG installation.
ob_start(); require __DIR__.'/page-actions.php';
use FOG\Plugins\AssetManagement\Util\Catalog;
use FOG\Plugins\AssetManagement\Util\Configuration;
\FOG\Auth\Authorization::$manage=true;
$native=$db->query('SELECT * FROM inventory ORDER BY iID')->fetchAll(PDO::FETCH_ASSOC);
verify(Catalog::capacity(null)===null && Catalog::capacity('  ')===null && Catalog::capacity('16.500')==='16.5'
    && Catalog::capacity(0.125)==='0.125' && Catalog::capacity('999999999.999')==='999999999.999','capacity normalization preserves decimal precision and null');
foreach ([-1,0,'0.000','-16','1e3','16 GB','1.2345','1000000000',true,[],new stdClass(),INF,NAN] as $bad) {
    fails(static function () use ($bad) { Catalog::capacity($bad); },'invalid, zero, negative, oversized or unsupported capacity refused');
}
$getType=static function () use ($repository) {
    foreach ($repository->catalog()['types'] as $type) { if ($type['code']==='CAPACITY-QA') { return $type; } }
    throw new RuntimeException('Missing capacity fixture type');
};
$_SERVER['REQUEST_METHOD']='POST';
$submit(['action'=>'saveModels','code'=>'CAPACITY-QA','alias'=>'Capacity fixture','description'=>'Reference only',
    'expectedRamGiB'=>'16.500','expectedDiskGB'=>'512','manualModels'=>'CAP-EXACT','modelManufacturer'=>'Capacity fixture maker','reviewModels'=>'yes']);
verify($getType()['expectedRamGiB']==='16.5' && $getType()['expectedDiskGB']==='512','unified editor creates capacities once per type');
$rules=$repository->catalog()['rules'];
$submit(['action'=>'saveModels','code'=>'CAPACITY-QA','alias'=>'Capacity fixture','expectedRamGiB'=>'32','expectedDiskGB'=>'']);
verify($getType()['expectedRamGiB']==='32' && $getType()['expectedDiskGB']===null && $repository->catalog()['rules']===$rules,'editing/clearing capacities preserves all matching rules');
$submit(['action'=>'saveModels','code'=>'CAPACITY-QA','alias'=>'Capacity fixture']);
verify($getType()['expectedRamGiB']==='32','omitted fields on an existing caller preserve capacities');
$snapshot=$repository->catalog(); $revision=$repository->revision();
$_GET=['view'=>'mappings']; $_POST=['action'=>'saveModels','_csrf'=>'fixture-token','revision'=>(string)$revision,
    'code'=>'CAPACITY-QA','alias'=>'Keep alias','expectedRamGiB'=>'-1','expectedDiskGB'=>'512.25'];
ob_start(); $page->index(); $errorHtml=ob_get_clean();
verify(strpos($errorHtml,'id="asset-editor-expectedRamGiB"')!==false && strpos($errorHtml,'value="-1"')!==false
    && strpos($errorHtml,'Expected RAM must')!==false && strpos($errorHtml,'data-state="editing"')!==false
    && $repository->catalog()===$snapshot,'invalid capacity feedback preserves the editor and writes nothing');
$_SERVER['REQUEST_METHOD']='POST';
$submit(['action'=>'saveModels','code'=>'CAPACITY-QA','alias'=>'Capacity fixture','manualModels'=>'CAP-FAMILY*',
    'modelManufacturer'=>'Capacity fixture maker','reviewModels'=>'yes','expectedRamGiB'=>'64.000','expectedDiskGB'=>'1000.5']);
verify($getType()['expectedRamGiB']==='32','capacity changes in a prefix preview are read-only');
$token=$_SESSION['asset_models']['token'];
$submit(['action'=>'confirmModels','modelToken'=>$token,'confirmPrefixes'=>'yes','expectedRamGiB'=>'1','expectedDiskGB'=>'2']);
verify($getType()['expectedRamGiB']==='64' && $getType()['expectedDiskGB']==='1000.5','prefix confirmation uses signed server-owned capacities');
$json=Configuration::encode($repository->catalog()); $wire=json_decode($json,true,32,JSON_THROW_ON_ERROR);
$wireType=array_values(array_filter($wire['types'],static function ($type) { return $type['code']==='CAPACITY-QA'; }))[0];
verify($wire['version']===2 && $wireType['expectedRamGiB']===64 && $wireType['expectedDiskGB']===1000.5,'format 2 exports numeric capacities with explicit units in field names');
verify(Configuration::canonical(Configuration::decode($json))===Configuration::canonical($repository->catalog()),'capacities survive export/import round trip');
$incoming=Configuration::decode($json);
foreach ($incoming['types'] as &$type) { if ($type['code']==='CAPACITY-QA') { $type['expectedRamGiB']='128'; $type['expectedDiskGB']=null; } } unset($type);
verify(Configuration::plan($repository->catalog(),$incoming)['blocked'],'capacity merge conflicts require explicit replacement review');
$repository->importConfiguration($incoming,$repository->revision(),'merge',true,true);
verify($getType()['expectedRamGiB']==='128' && $getType()['expectedDiskGB']===null,'reviewed merge updates and clears expected capacities');
$repository->importConfiguration(Configuration::decode($json),$repository->revision(),'restore',false,true);
verify($getType()['expectedRamGiB']==='64' && $getType()['expectedDiskGB']==='1000.5','restore retains expected capacities');
$legacy=$wire; $legacy['version']=1;
foreach ($legacy['types'] as &$type) { unset($type['expectedRamGiB'],$type['expectedDiskGB']); } unset($type);
$decodedLegacy=Configuration::decode(json_encode($legacy,JSON_THROW_ON_ERROR));
verify(array_reduce($decodedLegacy['types'],static function ($valid,$type) { return $valid && $type['expectedRamGiB']===null && $type['expectedDiskGB']===null; },true)
    && Configuration::plan($repository->catalog(),$decodedLegacy)['blocked'],'format 1 remains readable without silently replacing existing expectations');
foreach (['16',0,-1,[],true,0.0001] as $bad) {
    $invalid=$wire; $invalid['types'][0]['expectedRamGiB']=$bad;
    fails(static function () use ($invalid) { Configuration::decode(json_encode($invalid,JSON_THROW_ON_ERROR)); },'format 2 rejects invalid numeric capacities');
}
$invalid=$wire; $invalid['types'][0]['unsupportedCapacity']=1;
fails(static function () use ($invalid) { Configuration::decode(json_encode($invalid,JSON_THROW_ON_ERROR)); },'unsupported attributes cannot be silently discarded');
$snapshot=$repository->catalog(); $revision=$repository->revision();
$mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
$db->exec($mysql ? "CREATE TRIGGER capacity_failure BEFORE INSERT ON assetAudit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic capacity audit failure'"
    : "CREATE TRIGGER capacity_failure BEFORE INSERT ON assetAudit BEGIN SELECT RAISE(ABORT,'synthetic capacity audit failure'); END");
fails(static function () use ($submit) { $submit(['action'=>'saveModels','code'=>'CAPACITY-QA','alias'=>'Capacity fixture','expectedRamGiB'=>'256','expectedDiskGB'=>'2048']); },'audit failure rolls back capacities');
$db->exec('DROP TRIGGER capacity_failure');
verify($repository->catalog()===$snapshot && $repository->revision()===$revision && !$db->inTransaction(),'failed capacity transaction preserves catalog/revision');
$audit=$db->query('SELECT aaDetail FROM assetAudit ORDER BY aaID DESC')->fetchColumn();
verify(strpos($audit,'expectedRamGiB')!==false && strpos($audit,'expectedDiskGB')!==false,'successful capacity catalog/import changes are audited');
$_SERVER['REQUEST_METHOD']='POST'; $submit(['action'=>'saveModels','code'=>'CAPACITY-QA','alias'=>'Capacity fixture','expectedRamGiB'=>'','expectedDiskGB'=>'']);
verify($getType()['expectedRamGiB']===null && $getType()['expectedDiskGB']===null,'both optional capacities can be cleared to SQL null');
$_GET=['view'=>'mappings']; $_SERVER['REQUEST_METHOD']='GET'; ob_start();$page->index();$html=ob_get_clean();
verify(strpos($html,'<th>Expected RAM</th>')!==false && strpos($html,'<td class="text-nowrap">—</td>')!==false,'overview displays units and an em dash for unspecified capacities');
verify($db->query('SELECT * FROM inventory ORDER BY iID')->fetchAll(PDO::FETCH_ASSOC)===$native,'all capacity operations preserve native inventory');
ob_end_clean(); echo "Expected capacity validation, editor, signed preview, JSON merge/restore, audit and rollback passed.\n";
