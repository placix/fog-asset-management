<?php
// Structural template checks only. This is not a visual/browser or installed FOG test.
ob_start();
require __DIR__ . '/page-actions.php';
\FOG\Auth\Authorization::$manage = true;
$render = static function (string $view) use ($page): string {
    $_SERVER['REQUEST_METHOD'] = 'GET'; $_GET = ['view'=>$view] + ($view === 'assets' ? ['editHost'=>1] : []);
    ob_start(); $page->index(); return ob_get_clean();
};
$document = static function (string $html): DOMXPath {
    $dom = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $dom->loadHTML('<!doctype html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>', LIBXML_NONET);
    libxml_clear_errors(); libxml_use_internal_errors($previous);
    return new DOMXPath($dom);
};
foreach (['assets'=>'Assets','mappings'=>'Device Types & Models','transfer'=>'Import / Export'] as $view=>$label) {
    $html = $render($view); $xpath = $document($html);
    verify($xpath->query('//nav[@aria-label="Asset management sections"]//a')->length === 3, 'three native-style navigation tabs: ' . $view);
    $active = $xpath->query('//nav[@aria-label="Asset management sections"]//a[@aria-current="page"]');
    verify($active->length === 1 && $active->item(0)->textContent === $label, 'active tab is named and identified: ' . $view);
    $depth = 0;
    preg_match_all('~</?form\b[^>]*>~i', $html, $forms);
    foreach ($forms[0] as $tag) {
        $depth += strpos($tag, '</') === 0 ? -1 : 1;
        verify($depth >= 0 && $depth <= 1, 'forms are not nested: ' . $view);
    }
    verify($depth === 0, 'all forms closed: ' . $view);
    $ids = [];
    foreach ($xpath->query('//*[@id]') as $element) { $ids[] = $element->getAttribute('id'); }
    verify(count($ids) === count(array_unique($ids)), 'input IDs are unique: ' . $view);
    foreach ($xpath->query('//input[not(@type="hidden")] | //select | //textarea') as $control) {
        $id = $control->getAttribute('id');
        verify($control->hasAttribute('aria-label') || $xpath->query('ancestor::label', $control)->length > 0
            || ($id !== '' && $xpath->query('//label[@for="' . $id . '"]')->length === 1), 'control has an accessible label: ' . $view);
    }
    foreach ($xpath->query('//form[@method="post"]') as $form) {
        verify($form->hasAttribute('data-asset-management-form') && strpos($form->getAttribute('action'),'sub=list') !== false
            && $xpath->query('.//input[@name="_csrf"]',$form)->length === 1, 'POST retains native submit bridge, list route and CSRF: ' . $view);
    }
    if ($view === 'mappings') {
        verify($xpath->query('//input[@name="configuration"]')->length === 0 && $xpath->query('//a[@download]')->length === 0,
            'mapping workflow is separate from configuration transfer');
    }
    if ($view === 'transfer') {
        verify($xpath->query('//form[@enctype="multipart/form-data"]//input[@type="file"]')->length === 1
            && $xpath->query('//a[@download]')->length === 1, 'transfer has multipart upload and native JSON attachment link');
        verify($xpath->query('//input[@name="models[]"]')->length === 0, 'transfer is separate from model selection');
    }
    if ($view === 'assets') {
        verify($xpath->query('//details[summary[contains(.,"Edit tags")]]//form[.//input[@name="asset"]]')->length > 0,
            'manual tag forms are collapsed and name their host');
        verify($xpath->query('//div[contains(@class,"card-body")]/table[@id="asset-data-table"]')->length === 1,
            'asset grid is a direct child of the native card body');
    }
}
$cases = [
    [81,'Up-to-date host','matched','T590','T590',false,false],
    [82,'Unknown host','unmatched','','',false,false],
    [83,'Ambiguous host','ambiguous','','',false,false],
    [84,'Protected host','matched','MANUAL','AUTO',true,true],
    [85,'Available host','matched','','AUTO',true,false],
];
$_SESSION['asset_preview'] = ['revision'=>$repository->revision(),'time'=>time(),'token'=>str_repeat('a',64),'rows'=>[]];
foreach ($cases as $c) {
    $_SESSION['asset_preview']['rows'][] = ['hostID'=>$c[0],'name'=>$c[1],'fingerprint'=>'fixture',
        'proposal'=>['status'=>$c[2],'current'=>$c[3],'target'=>$c[4],'change'=>$c[5],'protected'=>$c[6],'alias'=>'Fixture']];
}
$html = $render('assets'); $xpath = $document($html);
$unchanged = $xpath->query('//tr[td="Up-to-date host"]');
verify($unchanged->length === 1 && strpos($unchanged->item(0)->textContent,'Already up to date') !== false
    && $xpath->query('.//input',$unchanged->item(0))->length === 0, 'unchanged reconciliation is readable and not selectable');
verify(strpos($html, 'T590 → T590') === false, 'unchanged value is not presented as an update');
verify($xpath->query('//input[@name="selected[]"]')->length === 2, 'only changed proposals can be selected');
foreach (['Unknown model','Ambiguous match','Protected existing value; overwrite required','Change available'] as $status) {
    verify(strpos($html,$status) !== false, 'text status distinguishes ' . $status);
}
$_SESSION['asset_preview']['rows'] = [$_SESSION['asset_preview']['rows'][0]];
$xpath = $document($render('assets'));
verify($xpath->query('//button[@disabled][contains(.,"Apply selected changes")]')->length === 1, 'apply disabled when there are no changes');
unset($_SESSION['asset_preview']);
ob_end_clean();
echo "UI structure, forms, navigation and reconciliation presentation checks passed; no visual/browser validation.\n";
