<?php
// Local fixture only: old/current code read the same retained SQLite data in separate processes.
if (($argv[1] ?? '') === '--worker') {
    [$script,$flag,$root,$file,$phase] = $argv;
    require $root . '/tests/bootstrap.php';
    if (!function_exists('assetTestSchemaStep')) { require_once __DIR__ . '/schema-fixture.php'; }
    eval('namespace FOG\\Base; class FOGManagerController {}');
    $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $manager = new \FOG\Plugins\AssetManagement\Managers\AssetManagementManager();
    foreach ($manager->schema() as $sql) {
        assetTestSchemaStep($db, $sql);
    }
    $repository = new \FOG\Plugins\AssetManagement\Util\Repository($db,static function () { return true; },'1=1','update-fixture');
    if ($phase === 'initialize') {
        $db->exec('CREATE TABLE hosts (hostID INTEGER PRIMARY KEY, hostName TEXT)');
        $db->exec('CREATE TABLE inventory (iID INTEGER PRIMARY KEY, iHostID INTEGER, iOtherTag TEXT, iOtherTag1 TEXT, iSysman TEXT, iSysproduct TEXT, iSysversion TEXT, iMbproductname TEXT, iSysserial TEXT)');
        $db->exec("INSERT INTO hosts VALUES (71,'retained-host')");
        $db->exec("INSERT INTO inventory VALUES (92,71,'000042','MANUAL','Current fixture manufacturer','Current fixture model','','','unchanged')");
        $repository->editCatalog(0, static function () { return ['version'=>1,'types'=>[['code'=>'CURRENT','alias'=>'Current fixture','description'=>'Retain']],
            'manufacturers'=>[['id'=>'current-fixture','names'=>['Current fixture manufacturer']]],
            'rules'=>[['manufacturer'=>'current-fixture','source'=>'sysproduct','mode'=>'exact','pattern'=>'Current fixture model','type'=>'CURRENT']]]; });
    } elseif ($phase === 'edit') {
        $row = $repository->tagRow(71);
        $repository->tags(71,\FOG\Plugins\AssetManagement\Util\Assignment::fingerprint($row),'000099',$row['deviceType']);
    }
    $manager->uninstall();
    echo json_encode(['catalog'=>$repository->catalog(),'revision'=>$repository->revision(),
        'inventory'=>$db->query('SELECT * FROM inventory')->fetchAll(PDO::FETCH_ASSOC),
        'audit'=>$db->query('SELECT * FROM assetAudit ORDER BY aaID')->fetchAll(PDO::FETCH_ASSOC)]);
    exit;
}
$old = realpath($argv[1] ?? '');
if (!$old || !is_file($old . '/assetmanagement/config/plugin.config.php')) {
    exit("Usage: php tests/update-rollback.php /path/to/previous/local/plugin-project\n");
}
$file = tempnam(sys_get_temp_dir(),'asset-update-');
$db = new PDO('sqlite:' . $file,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE globalSettings (settingKey TEXT PRIMARY KEY, settingDesc TEXT, settingValue TEXT, settingCategory TEXT)');
$db = null;
$options = [];
if (!php_ini_loaded_file()) {
    $options = ['-d','extension_dir=' . ini_get('extension_dir'),'-d','extension=pdo_sqlite'];
}
$run = static function ($root,$phase) use ($file,$options) {
    $process = proc_open(array_merge([PHP_BINARY],$options,[__FILE__,'--worker',$root,$file,$phase]),
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($process)) { throw new RuntimeException('Cannot start fixture worker'); }
    fclose($pipes[0]); $output=stream_get_contents($pipes[1]); $error=stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($process) !== 0) { throw new RuntimeException('Fixture worker failed: ' . $error); }
    $result = json_decode($output,true,32,JSON_THROW_ON_ERROR);
    // Old code does not expose the two newly added optional columns. Compare retained fields.
    foreach ($result['catalog']['types'] as &$type) {
        foreach (['expectedRamGiB','expectedDiskGB'] as $field) { if (array_key_exists($field,$type) && $type[$field] === null) { unset($type[$field]); } }
    } unset($type);
    return $result;
};
try {
    $before=$run($old,'initialize'); $updated=$run(dirname(__DIR__),'read');
    if ($before !== $updated) { throw new RuntimeException('Direct code update changed retained data'); }
    $edited=$run(dirname(__DIR__),'edit'); $rolledBack=$run($old,'read');
    if ($edited !== $rolledBack || $edited['catalog'] !== $before['catalog']
        || $edited['inventory'][0]['iOtherTag'] !== '000099' || $edited['inventory'][0]['iOtherTag1'] !== 'MANUAL') {
        throw new RuntimeException('Code rollback cannot read retained native tags/configuration/audit');
    }
    echo "Direct update, idempotent schema, retained uninstall and code rollback passed (SQLite fixture only).\n";
} finally { unlink($file); }
