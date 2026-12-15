<?php
// Synthetic database and pure matching integration. No live FOG installation.
ob_start(); require __DIR__.'/model-mappings.php';
use FOG\Plugins\AssetManagement\Util\ModelMappings;
use FOG\Plugins\AssetManagement\Util\ModelMatcher;
use FOG\Plugins\AssetManagement\Util\Configuration;
use FOG\Plugins\AssetManagement\Util\Catalog;

$repository->editCatalog($repository->revision(),static function ($catalog) {
    $catalog['manufacturers'][]=['id'=>'fixture-fujitsu','names'=>['FUJITSU','Fujitsu fixture alias']];
    return $catalog;
});
foreach ([[1701,'FUJITSU','FUTRO S7010',''],[1702,'Fujitsu fixture alias','FUTRO S7010',''],
    [1703,'Unrelated fixture manufacturer','FUTRO S7010',''],[1704,'','FUTRO S7010',''],
    [1705,'FUJITSU','FUTRO S7010','MANUAL']] as [$id,$manufacturer,$model,$tag]) {
    $insertHost->execute([$id,'wildcard-fixture-'.$id]);
    $insertInventory->execute([$id,$id,'001701',$tag,$manufacturer,$model,'','','']);
}
$native=$db->query('SELECT * FROM inventory ORDER BY iID')->fetchAll(PDO::FETCH_ASSOC);
$cases=['S7010'=>['exact','S7010'],'S7010*'=>['prefix','S7010'],'*S7010'=>['suffix','S7010'],'*S7010*'=>['contains','S7010']];
foreach ($cases as $input=>[$mode,$literal]) {
    verify(ModelMappings::identifier(strtolower($input))===['mode'=>$mode,'pattern'=>$literal],'normal editor parses and normalizes '.$mode);
}
foreach (['','*','**','***S7010','S7*010','S7010**','*S7010**','*S7010*X','S7010*X','*ABC','*ABC*','ABC*'] as $bad) {
    fails(static function () use ($bad) { ModelMappings::identifier($bad); },'unsupported or insufficiently specific notation refused');
}
foreach (['*一二*','*éé*'] as $bad) {
    fails(static function () use ($bad) { ModelMappings::identifier($bad); },'minimum literal length counts characters, not UTF-8 bytes');
}
$base=['version'=>1,'manufacturers'=>[['id'=>'fixture','names'=>['FUJITSU','Fujitsu fixture alias']]],
    'types'=>[['code'=>'FIXTURE-S7010','alias'=>'FUTRO S7010'],['code'=>'OTHER','alias'=>'Other fixture']], 'rules'=>[]];
$rule=static function ($mode,$type='FIXTURE-S7010',$pattern='S7010',$source='sysproduct') {
    return ['manufacturer'=>'fixture','source'=>$source,'mode'=>$mode,'pattern'=>$pattern,'type'=>$type];
};
foreach ([['glob','S7010'],['suffix','S70*10'],['contains','ABC'],['prefix','éé']] as [$mode,$pattern]) {
    $invalid=$base;$invalid['rules']=[$rule($mode,'FIXTURE-S7010',$pattern)];
    fails(static function () use ($invalid) { Configuration::encode($invalid); },'structured configuration cannot bypass supported modes or specificity');
}
foreach (['exact'=>'FUTRO S7010','prefix'=>'FUTRO S7010','suffix'=>'FUTRO S7010 EXT'] as $mode=>$text) {
    $catalog=$base;$catalog['rules']=[$rule($mode)];
    verify((new ModelMatcher($catalog))->match(['sysman'=>'FUJITSU','sysproduct'=>$text])['status']==='unmatched',$mode.' retains its literal boundary');
}
foreach (['exact'=>'S7010','prefix'=>'S7010 EXT','suffix'=>'FUTRO S7010','contains'=>'FUTRO S7010 EXT'] as $mode=>$text) {
    $catalog=$base; $catalog['rules']=[$rule($mode)];
    $m=new ModelMatcher($catalog);
    verify($m->match(['sysman'=>' fujitsu fixture alias ','sysproduct'=>strtolower($text)])['internal_type']==='FIXTURE-S7010',$mode.' respects case and manufacturer aliases');
    foreach (['','Unknown','Other fixture manufacturer'] as $manufacturer) {
        verify($m->match(['sysman'=>$manufacturer,'sysproduct'=>$text])['status']==='unmatched',$mode.' requires a configured manufacturer');
    }
    verify($m->match(['sysman'=>'FUJITSU','sysproduct'=>''])['status']==='unmatched','empty identifier never matches '.$mode);
}
foreach (['suffix','contains'] as $mode) {
    $args=['FIXTURE-S7010','FUTRO S7010',[],[],[($mode==='suffix'?'*S7010':'*S7010*')],'FUJITSU',true,[]];
    $revision=$repository->revision();$catalog=$repository->catalog();
    $plan=$repository->previewModels(...array_merge([$revision],$args,[null,['expectedRamGiB'=>'4','expectedDiskGB'=>'64']]));
    verify(!$plan['blocked'] && in_array('Matching hardware model',array_column($plan['rows'],'status'),true),$mode.' previews inventoried FUTRO S7010');
    verify(in_array('Different manufacturer; not matched',array_column($plan['rows'],'status'),true),$mode.' previews unrelated manufacturer without assignment');
    verify($repository->catalog()===$catalog && $repository->revision()===$revision,'preview is read-only');
    fails(static function () use ($repository,$revision,$args) { $repository->saveModels(...array_merge([$revision],$args)); },'wildcard save requires reviewed preview digest');
    $repository->saveModels(...array_merge([$revision],$args,[ModelMappings::digest($plan),null,['expectedRamGiB'=>'4','expectedDiskGB'=>'64']]));
    $match=(new ModelMatcher($repository->catalog()))->match(['sysman'=>'FUJITSU','sysproduct'=>'FUTRO S7010']);
    verify($match['internal_type']==='FIXTURE-S7010' && $match['rules'][0]['mode']===$mode,'FUJITSU + FUTRO S7010 + '.$mode.' resolves FIXTURE-S7010 after database reload');
    $wire=Configuration::encode($repository->catalog());$decoded=Configuration::decode($wire);
    verify(Configuration::encode($decoded)===$wire,'JSON round trip retains '.$mode.' and type capacities');
    foreach (['merge','restore'] as $importMode) {
        $preview=Configuration::plan($repository->catalog(),$decoded,$importMode,true);
        verify(!$preview['blocked'],'import preview accepts '.$mode.' in '.$importMode);
        $repository->importConfiguration($decoded,$repository->revision(),$importMode,true,true);
        verify(Configuration::encode($repository->catalog())===$wire,$importMode.' persists '.$mode.' without metadata loss');
    }
    $index=null;
    foreach ($repository->catalog()['rules'] as $i=>$stored) { if ($stored['type']==='FIXTURE-S7010') { $index=(string)$i; } }
    $repository->saveModels($repository->revision(),'FIXTURE-S7010','',[],[$index],[],'',false);
    verify((new ModelMatcher($repository->catalog()))->match(['sysman'=>'FUJITSU','sysproduct'=>'FUTRO S7010'])['status']==='unmatched','unified association removal handles '.$mode);
}
foreach ([[$rule('prefix','OTHER','FUTRO'),$rule('suffix')],[$rule('contains','OTHER'),$rule('suffix')],
    [$rule('suffix','OTHER','7010'),$rule('contains')],[$rule('contains','OTHER','S7010','sysversion'),$rule('suffix')]] as $rules) {
    foreach ([$rules,array_reverse($rules)] as $ordered) {
        $catalog=$base;$catalog['rules']=$ordered;
        verify((new ModelMatcher($catalog))->match(['sysman'=>'FUJITSU','sysproduct'=>'FUTRO S7010','sysversion'=>'S7010'])['status']==='ambiguous','competing wildcard types are ambiguous regardless of mode, length, source or order');
        $catalog['rules'][]=$rule('exact','FIXTURE-S7010','FUTRO S7010');
        verify((new ModelMatcher($catalog))->match(['sysman'=>'FUJITSU','sysproduct'=>'FUTRO S7010','sysversion'=>'S7010'])['internal_type']==='FIXTURE-S7010','exact wins over every wildcard competition');
    }
}
$catalog=$base;$catalog['rules']=[$rule('suffix'),$rule('contains')];
verify((new ModelMatcher($catalog))->match(['sysman'=>'FUJITSU','sysproduct'=>'FUTRO S7010'])['internal_type']==='FIXTURE-S7010','overlapping wildcard rules for one type remain deterministic');
$catalog['rules'][]=$rule('suffix');
fails(static function () use ($catalog) { Catalog::validate($catalog); },'duplicate suffix rule rejected');
$repository->saveModels($repository->revision(),'FIXTURE-S7010','',[],[],['OTHER-MODEL'],'FUJITSU',true);
$args=['DIFFERENT','Other fixture',[],[],['*MODEL*'],'FUJITSU',true,[]];
verify($repository->previewModels(...array_merge([$repository->revision()],$args))['blocked'],'new contains rule cannot absorb another type exact assignment');
$args=['FIXTURE-S7010','',[],[],['*S7010*'],'FUJITSU',true,[]];
$competing=['WILDCARD-CONFLICT','Competing fixture',[],[],['FUTRO*'],'FUJITSU',true,[]];
$competingPlan=$repository->previewModels(...array_merge([$repository->revision()],$competing));
$repository->saveModels(...array_merge([$repository->revision()],$competing,[ModelMappings::digest($competingPlan)]));
verify($repository->previewModels(...array_merge([$repository->revision()],$args))['blocked'],'preview blocks actual cross-mode wildcard conflicts');
foreach ($repository->catalog()['rules'] as $i=>$stored) {
    if ($stored['type']==='WILDCARD-CONFLICT') { $repository->saveModels($repository->revision(),'WILDCARD-CONFLICT','',[],[(string)$i],[],'',false);break; }
}
$plan=$repository->previewModels(...array_merge([$repository->revision()],$args));
$repository->saveModels(...array_merge([$repository->revision()],$args,[ModelMappings::digest($plan)]));
verify($db->query('SELECT * FROM inventory ORDER BY iID')->fetchAll(PDO::FETCH_ASSOC)===$native,'all wildcard editing/import/preview operations preserve native inventory');
$task->reconcile();
verify($db->query('SELECT iOtherTag1 FROM inventory WHERE iID=1701')->fetchColumn()==='FIXTURE-S7010'
    && $db->query('SELECT iOtherTag1 FROM inventory WHERE iID=1702')->fetchColumn()==='FIXTURE-S7010','reconciliation consumes contains rules and aliases');
verify($db->query('SELECT iOtherTag1 FROM inventory WHERE iID=1703')->fetchColumn()===''
    && $db->query('SELECT iOtherTag1 FROM inventory WHERE iID=1705')->fetchColumn()==='MANUAL','reconciliation preserves foreign manufacturers and manual types');
foreach ($repository->catalog()['types'] as $type) {
    if ($type['code']==='FIXTURE-S7010') { verify($type['expectedRamGiB']==='4' && $type['expectedDiskGB']==='64','expected specifications survive all wildcard operations'); }
}
ob_end_flush();echo "Wildcard matching, preview, persistence and configuration fixtures passed.\n";
