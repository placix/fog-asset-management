<?php
ob_start();
require __DIR__ . '/page-actions.php';
\FOG\Auth\Authorization::$manage = true;
$db->exec("INSERT INTO hosts VALUES (1601,'prefix-page-host')");
$db->exec("INSERT INTO inventory VALUES (1601,1601,'001601','MANUAL','LENOVO','20N5S4430H','','','')");
$nativeBefore = $db->query('SELECT * FROM inventory ORDER BY iID')->fetchAll(PDO::FETCH_ASSOC);
$raw = " 20N4* \n20N5* ";
$selected = [];
foreach ($repository->discoveredModels() as $entry) { if ($entry['model'] === '20N5S4430H') { $selected[] = $entry['token']; } }
$prepare = static function () use ($submit, $raw, $selected) {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    return $submit(['action'=>'saveModels','code'=>'T590','alias'=>'ThinkPad T590','manualModels'=>$raw,'models'=>$selected,
        'modelManufacturer'=>'LENOVO','reviewModels'=>'yes']);
};
$render = static function () use ($page): string {
    $_SERVER['REQUEST_METHOD'] = 'GET'; $_GET = ['view'=>'mappings'];
    ob_start(); $page->index(); return ob_get_clean();
};
$revision = $repository->revision(); $prepare();
verify($repository->revision() === $revision && !in_array('T590',array_column($repository->catalog()['types'],'code'),true), 'ordinary prefix submission prepares without writes');
$html = $render();
verify(strpos($html,'Mapping preview — not saved') !== false && strpos($html,'20N5S4430H') !== false
    && strpos($html,'Confirm and Save') !== false && strpos($html,'future inventoried models') !== false, 'normal page renders affected model counts and future-match confirmation');
$dom = new DOMDocument(); $previous = libxml_use_internal_errors(true); $dom->loadHTML('<meta charset="utf-8">'.$html, LIBXML_NONET); libxml_clear_errors(); libxml_use_internal_errors($previous); $xpath = new DOMXPath($dom);
verify($xpath->query('//*[@id="asset-type-editor"]//*[@id="asset-prefix-preview"]')->length === 1
    && strpos($html,'id="asset-type-table"') < strpos($html,'id="asset-prefix-preview"'), 'preview belongs to the active editor below the overview');
verify($xpath->query('//form[@id="asset-type-form"]')->length === 1 && $xpath->query('//form//form')->length === 0
    && $xpath->query('//*[@id="asset-type-editor"]//button[@type="submit" and contains(@class,"btn-primary")]')->length === 1
    && strpos($html,'>Review Changes</button>') === false, 'review state has one form and one primary confirmation action');
verify($xpath->query('//*[@id="asset-type-editor"]//fieldset[@disabled]')->length === 1, 'editing controls are locked until the pending preview is invalidated');
$oldToken = $_SESSION['asset_models']['token']; $beforeBack = $repository->catalog();
$_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = ['action'=>'cancelModels','_csrf'=>'fixture-token','revision'=>(string)$revision];
ob_start(); $page->index(); $backHtml = ob_get_clean();
verify(!isset($_SESSION['asset_models']) && $repository->catalog() === $beforeBack && $repository->revision() === $revision,
    'Back to Editing consumes the preview without database modifications');
$dom->loadHTML('<meta charset="utf-8">'.$backHtml,LIBXML_NONET); $xpath=new DOMXPath($dom);
verify($xpath->query('//*[@id="asset-type-editor" and @data-state="editing" and not(@hidden)]')->length===1
    && $xpath->query('//textarea[@name="manualModels"]')->item(0)->textContent===$raw
    && $xpath->query('//input[@name="code"]')->item(0)->getAttribute('value')==='T590'
    && $xpath->query('//input[@name="modelManufacturer"]')->item(0)->getAttribute('value')==='LENOVO'
    && $xpath->query('//input[@name="models[]" and @checked]')->length===count($selected), 'return preserves the same type, raw identifiers, manufacturer and discovered selections');
$prepare(); $newToken = $_SESSION['asset_models']['token'];
fails(static function () use ($submit,$oldToken) { $submit(['action'=>'confirmModels','modelToken'=>$oldToken,'confirmPrefixes'=>'yes']); }, 'cancelled preview cannot be confirmed after a new preview');
verify($_SESSION['asset_models']['token']===$newToken,'a stale token cannot consume a newer pending preview');
verify(strpos($html,'Use S7010 (Exact), S7010* (Prefix), *S7010 (Suffix) or *S7010* (Contains).') !== false
    && strpos($html,'data-asset-prefix-model="20N5S4430H"') !== false, 'visible normal multiline input and direct discovered-prefix preparation');
$token = $_SESSION['asset_models']['token']; $_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['action'=>'confirmModels','modelToken'=>$token,'_csrf'=>'fixture-token','revision'=>(string)$repository->revision()];
ob_start(); $page->index(); $failedConfirmation = ob_get_clean();
verify(strpos($failedConfirmation,'data-state="reviewing"') !== false && strpos($failedConfirmation,'id="asset-prefix-confirm-error"') !== false
    && strpos($failedConfirmation,'id="asset-type-table"') !== false && $repository->revision() === $revision,
    'missing final acknowledgement keeps the contextual editor even for a direct HTML POST');
fails(static function () use ($submit,$token) { $submit(['action'=>'confirmModels','modelToken'=>$token]); }, 'prefix confirmation requires its explicit review checkbox');
$submit(['action'=>'confirmModels','modelToken'=>$token,'confirmPrefixes'=>'yes','code'=>'TAMPERED','manualModels'=>'EVIL*']);
verify(in_array('T590',array_column($repository->catalog()['types'],'code'),true)
    && !in_array('TAMPERED',array_column($repository->catalog()['types'],'code'),true), 'confirmed mapping uses server-owned proposed arguments, not substituted fields');
fails(static function () use ($submit,$token) { $submit(['action'=>'confirmModels','modelToken'=>$token,'confirmPrefixes'=>'yes']); }, 'successful model confirmation cannot be replayed');
$html = $render();
verify(strpos($html,'20N5*') !== false && strpos($html,'— Prefix') !== false
    && strpos($html,'20N5S4430H (exact)') !== false, 'configured prefixes remain visible while discovered exact associations retain priority');
$prepare(); $_SESSION['asset_models']['time'] -= 901; $_SERVER['REQUEST_METHOD'] = 'POST';
$expired = $_SESSION['asset_models']['token'];
fails(static function () use ($submit,$expired) { $submit(['action'=>'confirmModels','modelToken'=>$expired,'confirmPrefixes'=>'yes']); }, 'model preview expires after fifteen minutes');
$prepare(); $before = $repository->revision(); $_SERVER['REQUEST_METHOD'] = 'POST';
$submit(['action'=>'cancelModels']);
verify(!isset($_SESSION['asset_models']) && $repository->revision() === $before, 'cancel discards preview without configuration writes');
$prepare(); \FOG\Auth\Authorization::$hostView = false;
$html = $render();
verify(!isset($_SESSION['asset_models']) && strpos($html,'scope, inventory or configuration changed') !== false
    && strpos($html,'prefix-page-host') === false, 'GET revalidates pending preview against changed native host visibility');
\FOG\Auth\Authorization::$hostView = true;
verify($db->query('SELECT * FROM inventory ORDER BY iID')->fetchAll(PDO::FETCH_ASSOC) === $nativeBefore, 'prefix page actions preserve native asset and protected type fields');
ob_end_flush();
echo "Prefix page preview and confirmation fixtures passed; native identity/CSRF are doubles.\n";
