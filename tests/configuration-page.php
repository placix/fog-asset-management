<?php
ob_start();
require __DIR__ . '/page-actions.php';
\FOG\Auth\Authorization::$manage = true;
$fixtureSubmit = $submit;
$submit = static function ($fields) use ($fixtureSubmit) {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    return $fixtureSubmit($fields);
};
use FOG\Plugins\AssetManagement\Util\Configuration;
$before = $repository->catalog();
$incoming = $before;
$incoming['types'][] = ['code' => 'IMPORT-UI', 'alias' => '<script>configuration</script>', 'description' => 'Preview UI'];
$snapshot = $repository->configurationSnapshot();
$_SESSION['asset_import'] = ['catalog' => Configuration::decode(Configuration::encode($incoming)),
    'revision' => $snapshot['revision'], 'mode' => 'merge', 'overwrite' => false, 'time' => time(), 'token' => str_repeat('a',64)];
$render = static function () use ($page): string {
    $_SERVER['REQUEST_METHOD'] = 'GET'; $_GET = ['view'=>'transfer'];
    ob_start(); $page->index(); return ob_get_clean();
};
$html = $render();
verify(strpos($html, 'Export Configuration') !== false && strpos($html, 'enctype="multipart/form-data"') !== false, 'Import / Export tab includes native JSON download and multipart upload');
verify(strpos($html, 'Import preview: merge') !== false && strpos($html, 'Confirm Import') !== false, 'merge preview and explicit confirmation rendered');
verify(strpos($html, '<script>configuration</script>') === false && strpos($html, '&lt;script&gt;configuration') !== false, 'imported preview text escaped');
$submit(['action'=>'confirmImport','importToken'=>str_repeat('a',64),'confirmConfiguration'=>'yes']);
verify(in_array('IMPORT-UI',array_column($repository->catalog()['types'],'code'),true), 'server-held preview applied by guarded page action');
verify(!isset($_SESSION['asset_import'],$_SESSION['asset_preview']), 'successful import clears import and reconciliation previews');
fails(static function () use ($submit) { $submit(['action'=>'confirmImport','importToken'=>str_repeat('a',64),'confirmConfiguration'=>'yes']); }, 'confirmation token cannot be replayed');
$token = str_repeat('b',64);
$_SESSION['asset_import'] = ['catalog'=>['version'=>1,'types'=>[],'manufacturers'=>[],'rules'=>[]],
    'revision'=>$repository->revision(),'mode'=>'merge','overwrite'=>false,'time'=>time(),'token'=>$token];
$submit(['action'=>'reviewImport','importToken'=>$token,'importMode'=>'restore']);
$token = $_SESSION['asset_import']['token'];
verify($token !== str_repeat('b',64) && strpos($render(),'name="confirmRestore"') !== false, 'restore recalculation rotates token and requires separate restore confirmation');
fails(static function () use ($submit,$token) { $submit(['action'=>'confirmImport','importToken'=>$token,'confirmConfiguration'=>'yes']); }, 'restore cannot bypass removal confirmation');
$submit(['action'=>'confirmImport','importToken'=>$token,'confirmConfiguration'=>'yes','confirmRestore'=>'yes']);
verify($repository->catalog()['types'] === [], 'explicitly confirmed full restore removes absent types');
$_SESSION['asset_import'] = ['catalog'=>$incoming,'revision'=>$repository->revision(),'mode'=>'merge','overwrite'=>false,'time'=>time()-901,'token'=>$token];
fails(static function () use ($submit,$token) { $submit(['action'=>'confirmImport','importToken'=>$token,'confirmConfiguration'=>'yes']); }, 'expired import preview rejected');
\FOG\Auth\Authorization::$manage = false;
$html = $render();
verify(strpos($html,'Export Configuration') !== false && strpos($html,'name="configuration"') === false, 'read-only mapping user can export but cannot upload');
ob_end_clean();
echo "Configuration page fixtures passed (mocked external guards; no browser upload/download).\n";
