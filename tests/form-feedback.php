<?php
require __DIR__ . '/bootstrap.php';
$web=$argv[1] ?? '';
if (!is_file($web.'/commons/init.php')) { exit("Usage: php tests/form-feedback.php /path/to/pinned/packages/web\n"); }
$options=[];
if (!php_ini_loaded_file()) {
    $options=['-d','extension_dir='.ini_get('extension_dir')];
    foreach (['pdo_sqlite','gettext','mbstring','sockets','openssl'] as $extension) { $options[]='-d'; $options[]='extension='.$extension; }
}
foreach (['success'=>null,'code'=>'code','alias'=>'alias','ram'=>'expectedRamGiB','disk'=>'expectedDiskGB','review'=>'reviewModels','wildcard'=>'manualModels',
    'manufacturer'=>'modelManufacturer','ambiguity'=>'modelManufacturer','stale'=>'form','csrf'=>'form','denied'=>'form',
    'impersonation'=>'form','database'=>'form'] as $case=>$field) {
    $process=proc_open(array_merge([PHP_BINARY],$options,[__DIR__.'/runtime-dispatch.php',$web,'feedback-'.$case]),
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($process)) { throw new RuntimeException('Cannot start fixture child'); }
    fclose($pipes[0]); $body=stream_get_contents($pipes[1]); $error=stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($process)!==0) { throw new RuntimeException('Feedback child failed: '.$case.' '.$error); }
    verify(true,'native dispatcher preserves status, atomicity and inventory: '.$case);
    $response=json_decode($body,true,32,JSON_THROW_ON_ERROR);
    verify(is_array($response) && isset($response['title']),'standalone native notification JSON: '.$case);
    if ($field!==null) {
        verify(isset($response['error'],$response['errors'][$field]) && !isset($response['html']), 'failed feedback retains client DOM and identifies a field/summary: '.$case);
        verify(strpos(json_encode($response),'synthetic transaction failure')===false,'driver errors are not exposed');
    } else {
        verify(isset($response['msg'],$response['html']) && strpos($response['html'],'id="asset-type-form"')!==false,
            'successful native feedback returns the same-page editor/table fragment');
    }
}
echo "Native form feedback and security response fixtures passed.\n";
