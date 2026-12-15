<?php
// Current production page/writer with explicit FOG auth/page doubles and disposable SQL data.
ob_start(); require __DIR__.'/page-actions.php';
\FOG\Auth\Authorization::$manage=true;
$native=$db->query('SELECT * FROM inventory ORDER BY iID')->fetchAll(PDO::FETCH_ASSOC);
$before=$repository->revision();
$_SERVER['REQUEST_METHOD']='POST';
$submit(['action'=>'saveModels','code'=>'QA-EDITOR','alias'=>'Editor alias','description'=>'Editor description',
    'manualModels'=>'UI-ONE','modelManufacturer'=>'Unified fixture manufacturer','reviewModels'=>'yes']);
$type=static function () use ($repository) {
    foreach ($repository->catalog()['types'] as $entry) { if ($entry['code']==='QA-EDITOR') { return $entry; } }
    throw new RuntimeException('Missing editor type');
};
verify($type()['description']==='Editor description' && $repository->revision()===$before+1,'single editor creates type, alias, description and exact model in one revision');
$remove=[];
foreach ($repository->catalog()['rules'] as $index=>$rule) { if ($rule['type']==='QA-EDITOR' && $rule['pattern']==='UI-ONE') { $remove[]=(string)$index; } }
$submit(['action'=>'saveModels','code'=>'QA-EDITOR','alias'=>'Updated alias','description'=>'Updated description','removeAssociations'=>$remove,
    'manualModels'=>'UI-TWO','modelManufacturer'=>'Unified fixture manufacturer','reviewModels'=>'yes']);
$rules=array_values(array_filter($repository->catalog()['rules'],static function ($rule) { return $rule['type']==='QA-EDITOR'; }));
verify($type()['alias']==='Updated alias' && $type()['description']==='Updated description' && count($rules)===1 && $rules[0]['pattern']==='UI-TWO',
    'same writer edits metadata, removes and adds reviewed models atomically');
$submit(['action'=>'saveModels','code'=>'QA-EDITOR','alias'=>'Updated alias','description'=>'Prefix description','manualModels'=>'UI-FAMILY*',
    'modelManufacturer'=>'Unified fixture manufacturer','reviewModels'=>'yes']);
$token=$_SESSION['asset_models']['token'];
$submit(['action'=>'confirmModels','modelToken'=>$token,'confirmPrefixes'=>'yes','description'=>'TAMPERED']);
verify($type()['description']==='Prefix description','prefix confirmation commits the signed description with associations and ignores substituted fields');
$snapshot=$repository->catalog(); $revision=$repository->revision();
$mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
$db->exec($mysql ? "CREATE TRIGGER editor_failure BEFORE INSERT ON assetAudit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic editor failure'"
    : "CREATE TRIGGER editor_failure BEFORE INSERT ON assetAudit BEGIN SELECT RAISE(ABORT,'synthetic editor failure'); END");
fails(static function () use ($submit) { $submit(['action'=>'saveModels','code'=>'QA-EDITOR','alias'=>'Must roll back','description'=>'Must roll back']); },'failed editor audit rejects the complete update');
$db->exec('DROP TRIGGER editor_failure');
verify($repository->catalog()===$snapshot && $repository->revision()===$revision && !$db->inTransaction(),'failed editor transaction preserves all metadata, associations and revision');
$models=$repository->discoveredModels(); $selected=[];
foreach ($models as $model) { if ($model['available']) { $selected=[$model['token']]; break; } }
$_GET=['view'=>'mappings']; $_SERVER['REQUEST_METHOD']='POST';
$_POST=['action'=>'saveModels','_csrf'=>'fixture-token','revision'=>(string)$revision,'code'=>'QA-FAILED','alias'=>'Keep <alias>',
    'description'=>'Keep <description>','manualModels'=>' REVIEW-MODEL ','modelManufacturer'=>'Unified fixture manufacturer','models'=>$selected];
ob_start(); $page->index(); $html=ob_get_clean();
$dom=new DOMDocument(); $prior=libxml_use_internal_errors(true);$dom->loadHTML('<meta charset="utf-8">'.$html,LIBXML_NONET);libxml_clear_errors();libxml_use_internal_errors($prior);$x=new DOMXPath($dom);
verify($x->query('//form[@id="asset-type-form"]')->length===1 && $x->query('//form[.//input[@name="action" and @value="type"]]')->length===0,
    'one type form replaces new, per-type and Advanced duplicate type forms');
verify($x->query('//*[@id="asset-type-editor" and not(@hidden)]')->length===1
    && $x->query('//*[@id="asset-type-errors" and @role="alert" and not(@hidden)]')->length===1,'HTML fallback keeps the editor and accessible validation summary on the mappings page');
verify($x->query('//input[@id="asset-editor-alias"]')->item(0)->getAttribute('value')==='Keep <alias>'
    && $x->query('//textarea[@name="manualModels"]')->item(0)->textContent===' REVIEW-MODEL '
    && $x->query('//textarea[@name="description"]')->item(0)->textContent==='Keep <description>', 'failed HTML submission preserves escaped values and exact manual text');
verify($x->query('//input[@name="models[]" and @checked]')->length===count($selected)
    && $x->query('//input[@name="reviewModels" and @checked]')->length===0,'selected models remain checked while review is never silently confirmed');
verify($repository->catalog()===$snapshot && $db->query('SELECT * FROM inventory ORDER BY iID')->fetchAll(PDO::FETCH_ASSOC)===$native,
    'all editor paths preserve native inventory and failed submissions preserve catalog data');
ob_end_clean();
echo "Unified editor, retained error state, coherent metadata and atomic rollback fixtures passed.\n";
