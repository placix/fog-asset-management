<?php
require __DIR__ . '/bootstrap.php';
use FOG\Plugins\AssetManagement\Util\Catalog;
use FOG\Plugins\AssetManagement\Util\ModelMappings;
use FOG\Plugins\AssetManagement\Util\ModelMatcher;

// Synthetic rules, never installed or copied from historical configuration exports.
$catalog = ['version'=>1,'manufacturers'=>[
    ['id'=>'fixture-maker','names'=>['Fixture Manufacturer','Fixture Manufacturer Ltd.']],
    ['id'=>'another-maker','names'=>['Another Manufacturer']]],
    'types'=>[['code'=>'QA-EXACT','alias'=>'Exact fixture','description'=>''],['code'=>'QA-PREFIX','alias'=>'Prefix fixture','description'=>'']],
    'rules'=>[
        ['manufacturer'=>'fixture-maker','source'=>'sysproduct','mode'=>'exact','pattern'=>'20N5-EXACT','type'=>'QA-EXACT'],
        ['manufacturer'=>'fixture-maker','source'=>'sysproduct','mode'=>'prefix','pattern'=>'20N5','type'=>'QA-PREFIX'],
        ['manufacturer'=>'another-maker','source'=>'sysproduct','mode'=>'exact','pattern'=>'20N5-EXACT','type'=>'QA-PREFIX']]];
Catalog::validate($catalog); $before = $catalog; $matcher = new ModelMatcher($catalog);
verify(ModelMappings::identifier('20N5*') === ['mode'=>'prefix','pattern'=>'20N5'], 'one explicit trailing wildcard becomes a deterministic prefix');
verify(ModelMappings::identifier('20N5') === ['mode'=>'exact','pattern'=>'20N5'], 'a model without wildcard stays exact');
foreach (['20*N5','20N5**','**20N5','*','20*'] as $bad) {
    fails(static function () use ($bad) { ModelMappings::identifier($bad); }, 'invalid or excessively broad wildcard refused');
}
$result=$matcher->match(['sysman'=>' fixture   manufacturer ltd. ','sysproduct'=>'20n5-exact']);
verify($result['internal_type'] === 'QA-EXACT', 'configured manufacturer alias and whitespace/case normalization preserve exact-model priority');
foreach (['20N50001','20N5-OTHER'] as $code) {
    verify($matcher->match(['sysman'=>'Fixture Manufacturer','sysproduct'=>$code])['internal_type'] === 'QA-PREFIX', 'explicit prefix accepts the expected model family');
}
foreach (['X20N5','120N5','20N','20M50001'] as $code) {
    verify($matcher->match(['sysman'=>'Fixture Manufacturer','sysproduct'=>$code])['status'] === 'unmatched', 'prefix never becomes an accidental substring match');
}
foreach (['','Unknown Manufacturer'] as $manufacturer) {
    verify($matcher->match(['sysman'=>$manufacturer,'sysproduct'=>'20N5-EXACT'])['status'] === 'unmatched', 'missing or unconfigured manufacturer never inherits a model rule');
}
verify($matcher->match(['sysman'=>'Another Manufacturer','sysproduct'=>'20N5-EXACT'])['internal_type'] === 'QA-PREFIX',
    'the same model code can be distinguished explicitly by configured manufacturer');
$models=ModelMappings::discover([
    ['manufacturer'=>'','model'=>'20N5-EXACT','hostCount'=>1],
    ['manufacturer'=>'Fixture Manufacturer','model'=>'20N5-EXACT','hostCount'=>2],
    ['manufacturer'=>'Another Manufacturer','model'=>'20N5-EXACT','hostCount'=>3]],$catalog);
verify(count(array_filter($models,static function ($model) { return !$model['available']; })) === 1,
    'discovery keeps missing-manufacturer hardware visible for review but unavailable for assignment');
verify(count(array_filter($models,static function ($model) { return $model['review']; })) === 3,
    'shared model identifiers are explicitly marked for manufacturer review');
verify($catalog === $before, 'model discovery and matching do not install or rewrite configured mappings');
echo "Model identifier and manufacturer-boundary fixtures passed.\n";
