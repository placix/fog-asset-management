<?php
// Real FOG 1.7.1 dispatcher/authentication/CSRF classes with a synthetic user and SQLite.
// No login, installed plugin activation, web server or browser is exercised.
$web = $argv[1] ?? '';
if (!is_file($web . '/../../tests/lib/fog-test-harness.php')) {
    exit("Usage: php tests/runtime-dispatch.php /path/to/fogproject/packages/web\n");
}
ob_start();
require __DIR__ . '/bootstrap.php';
define('FOG_PLUGIN_DIR', dirname(__DIR__));
require $web . '/../../tests/lib/fog-test-harness.php';
FogTestHarness::boot('asset-dispatch');
$fake = FogTestHarness::fakeDb();
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE globalSettings (settingKey VARCHAR(255) PRIMARY KEY, settingDesc TEXT, settingValue TEXT, settingCategory TEXT)');
foreach ((new \FOG\Plugins\AssetManagement\Managers\AssetManagementManager())->schema() as $sql) {
    $sql = preg_replace('/ ENGINE=InnoDB.*$/s', '', $sql);
    assetTestSchemaStep($pdo, $sql);
}
$pdo->exec('CREATE TABLE hosts (hostID INTEGER PRIMARY KEY, hostName TEXT)');
$pdo->exec('CREATE TABLE inventory (iID INTEGER PRIMARY KEY, iHostID INTEGER, iOtherTag TEXT, iOtherTag1 TEXT,
    iSysman TEXT, iSysproduct TEXT, iSysversion TEXT, iMbproductname TEXT, iSysserial TEXT)');
$pdo->exec("INSERT INTO hosts VALUES (71, 'fixture-host')");
$pdo->exec("INSERT INTO inventory VALUES (92,71,'000123','INITIAL','Fixture maker','Fixture model','','','')");
class AssetDispatchDb extends FogFakeDb {
    public $connection;
    public function link() { return $this->connection; }
}
$db = new AssetDispatchDb();
$db->connection = $pdo;
FogTestHarness::setStatic('FOGBase', 'DB', $db);
FogTestHarness::setStatic('DatabaseManager', 'DB', $db);
$user = (new \FOG\Items\User())->set('id', 1)->set('name', 'fixture-admin');
$GLOBALS['currentUser'] = $user;
FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$registry = \FOG\Auth\Authorization::coreRegistry();
$registry['fogassetmanagement'] = ['view', 'manage'];
FogTestHarness::setStatic('Authorization', '_registry', $registry);
$_SESSION = [];
$_GET = ['view' => 'mappings'];
$node = 'fogassetmanagement';
$sub = 'list';
$id = null;
function dispatchAsset(array $post): string {
    $page = (new ReflectionClass(\FOG\Plugins\AssetManagement\Pages\AssetManagementManagement::class))->newInstanceWithoutConstructor();
    $dispatcher = (new ReflectionClass(\FOG\Base\FOGPageManager::class))->newInstanceWithoutConstructor();
    foreach (['_nodes' => ['fogassetmanagement' => $page], 'classValue' => 'fogassetmanagement', 'methodValue' => 'list'] as $key => $value) {
        $p = new ReflectionProperty($dispatcher, $key);
        $p->setAccessible(true);
        $p->setValue($dispatcher, $value);
    }
    $_POST = $post;
    $_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
    FogTestHarness::setStatic('FOGBase', 'post', (bool)$post);
    FogTestHarness::setStatic('FOGBase', 'ajax', isset($_GET['table']) || isset($post['_assetFeedback']));
    http_response_code(200);
    ob_start();
    $dispatcher->render();
    $html = ob_get_clean();
    if (http_response_code() !== 200) { throw new RuntimeException('Dispatch failed: ' . $html); }
    return $html;
}
$token = \FOG\Auth\CSRF::token();
$scenario = $argv[2] ?? '';
if (strpos($scenario,'feedback-') === 0) {
    $fields = ['action'=>'saveModels','_csrf'=>$token,'_assetFeedback'=>'1','revision'=>0,'code'=>'FEEDBACK',
        'alias'=>'Feedback type','description'=>'Unified description','expectedRamGiB'=>'16','expectedDiskGB'=>'512',
        'manualModels'=>'FB-MODEL','modelManufacturer'=>'Fixture maker','reviewModels'=>'yes'];
    $status = 400;
    if ($scenario === 'feedback-success') { $status=200; }
    elseif ($scenario === 'feedback-code') { $fields['code']=''; }
    elseif ($scenario === 'feedback-alias') { $fields['alias']=''; }
    elseif ($scenario === 'feedback-ram') { $fields['expectedRamGiB']='-1'; }
    elseif ($scenario === 'feedback-disk') { $fields['expectedDiskGB']='0'; }
    elseif ($scenario === 'feedback-review') { unset($fields['reviewModels']); }
    elseif ($scenario === 'feedback-wildcard') { $fields['manualModels']='20*N5'; }
    elseif ($scenario === 'feedback-manufacturer') { $fields['modelManufacturer']='UNKNOWN'; }
    elseif ($scenario === 'feedback-ambiguity') { $fields['modelManufacturer']=''; }
    elseif ($scenario === 'feedback-stale') { $fields['revision']=1; $status=409; }
    elseif ($scenario === 'feedback-csrf') { $fields['_csrf']='expired'; $status=403; }
    elseif ($scenario === 'feedback-denied') {
        FogTestHarness::setStatic('Authorization','_permCache',[1=>['fogassetmanagement.view','host.view']]); $status=403;
    } elseif ($scenario === 'feedback-impersonation') {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            $sessionDir=sys_get_temp_dir().'/asset-feedback-session-'.bin2hex(random_bytes(8));
            mkdir($sessionDir,0700); session_save_path($sessionDir); session_start();
            $fields['_csrf']=\FOG\Auth\CSRF::token();
        }
        $_SESSION[\FOG\Auth\Identity::SESSION_MASK]=1;
        $_SESSION[\FOG\Auth\Identity::SESSION_SPAN]='synthetic-span'; $status=403;
    } elseif ($scenario === 'feedback-database') {
        $pdo->exec("CREATE TRIGGER feedback_audit_failure BEFORE INSERT ON assetAudit BEGIN SELECT RAISE(ABORT,'synthetic transaction failure'); END"); $status=500;
    } else { throw new RuntimeException('Unknown feedback scenario'); }
    register_shutdown_function(static function () use ($pdo,$status) {
        $expected=$status===200?1:0;
        if (http_response_code()!==$status || $pdo->query('SELECT COUNT(*) FROM assetType')->fetchColumn()!=$expected
            || $pdo->query('SELECT COUNT(*) FROM assetAudit')->fetchColumn()!=$expected || $pdo->inTransaction()
            || $pdo->query('SELECT iOtherTag FROM inventory WHERE iID=92')->fetchColumn()!=='000123') {
            fwrite(STDERR,'Feedback response changed guards, atomic writes or inventory.'); exit(1);
        }
    });
    dispatchAsset($fields);
    throw new RuntimeException('Feedback must terminate with standalone JSON');
}
if (strpos($scenario, 'table-') === 0) {
    if ($scenario === 'table-no-host-view') {
        FogTestHarness::setStatic('Authorization', '_permCache', [1=>['fogassetmanagement.view']]);
    }
    if ($scenario === 'table-denied') {
        FogTestHarness::setStatic('Authorization', '_permCache', [1=>['host.view']]);
        register_shutdown_function(static function () { if (http_response_code() !== 403) { exit(1); } });
    }
    $_GET = ['table'=>'assets','parameters'=>$scenario === 'table-malformed' ? '{' : json_encode(['draw'=>19])];
    dispatchAsset([]);
    throw new RuntimeException('Table route did not exit.');
}
if ($scenario === 'export') {
    $_GET = ['view'=>'mappings', 'download'=>'configuration'];
    dispatchAsset([]);
    throw new RuntimeException('Download did not exit.');
}
$guardScenario = str_replace(['import-', 'pxe-', 'model-'], '', $scenario);
if (in_array($guardScenario, ['csrf-denied', 'permission-denied', 'host-edit-denied'], true)) {
    if ($guardScenario !== 'csrf-denied') {
        FogTestHarness::setStatic('Authorization', '_permCache', [1 => $guardScenario === 'permission-denied'
            ? ['fogassetmanagement.view', 'host.view']
            : ['fogassetmanagement.view', 'fogassetmanagement.manage', 'host.view']]);
    }
    register_shutdown_function(static function () use ($pdo, $scenario) {
        if (http_response_code() !== 403 || $pdo->query('SELECT COUNT(*) FROM assetType')->fetchColumn() != 0
            || $pdo->query('SELECT iOtherTag FROM inventory WHERE iID=92')->fetchColumn() !== '000123') {
            fwrite(STDERR, 'FAIL: real guard ' . $scenario . "\n");
            exit(1);
        }
        echo 'PASS: real FOG 1.7.1 guard ' . $scenario . " rejects with 403 and no writes.\n";
    });
    dispatchAsset(['action' => strpos($scenario, 'model-') === 0 ? 'confirmModels' : (strpos($scenario, 'pxe-') === 0 ? 'pxeFilter' : (strpos($scenario, 'import-') === 0 ? 'confirmImport' : ($scenario === 'host-edit-denied' ? 'tags' : 'saveModels'))),
        '_csrf' => $guardScenario === 'csrf-denied' ? 'invalid' : $token, 'revision' => 0]);
    throw new RuntimeException('Guard unexpectedly returned.');
}
$beforeInventory = $pdo->query('SELECT * FROM inventory')->fetchAll(PDO::FETCH_ASSOC);
verify($pdo->query("SELECT settingValue FROM globalSettings WHERE settingKey='FOG_ASSET_PXE_DEVICE_TYPE_FILTER'")->fetchColumn() === '0', 'new PXE setting is disabled by default');
$settingHtml = dispatchAsset(['action' => 'pxeFilter', '_csrf' => $token, 'revision' => 0, 'pxeFilter' => '1']);
verify(strpos($settingHtml, 'PXE image filtering setting saved') !== false, 'real dispatcher and CSRF permit authorized PXE setting save');
verify(strpos(dispatchAsset([]), 'value="1" checked') !== false, 'setting is visible after a fresh page reload');
$settingRepository = new \FOG\Plugins\AssetManagement\Util\Repository($pdo, static function () { return true; }, '1=1', 'fixture');
fails(static function () use ($settingRepository) { $settingRepository->savePxeFilter(0, false); }, 'stale setting save rejected');
foreach ((new \FOG\Plugins\AssetManagement\Managers\AssetManagementManager())->schema() as $sql) {
    if (strpos($sql, 'INSERT INTO globalSettings') === 0) { $pdo->exec($sql); }
}
verify($settingRepository->pxeFilterEnabled(), 'migration rerun preserves enabled setting');
dispatchAsset(['action' => 'pxeFilter', '_csrf' => $token, 'revision' => 1]);
verify(!$settingRepository->pxeFilterEnabled() && $pdo->query('SELECT * FROM inventory')->fetchAll(PDO::FETCH_ASSOC) === $beforeInventory,
    'unchecked setting disables filter without Inventory changes');
// Subsequent original fixture actions use the current revision.
$html = dispatchAsset(['action' => 'saveModels', '_csrf' => $token, 'revision' => 2,
    'code' => 'TYPE71', 'alias' => 'Fixture alias', 'manualModels' => 'Fixture model',
    'modelManufacturer' => 'Fixture maker', 'reviewModels' => 'yes']);
verify(strpos($html, 'associations saved') !== false, 'real dispatcher reaches catalog POST handler');
verify($pdo->query("SELECT atCode FROM assetType")->fetchColumn() === 'TYPE71', 'type exists in plugin table after dispatch');
verify($pdo->query("SELECT arPattern FROM assetRule")->fetchColumn() === 'FIXTURE MODEL', 'model mapping exists in plugin table after dispatch');
verify(strpos(dispatchAsset([]), 'Fixture alias') !== false, 'new page instance GET reload sees saved catalog');
$_GET = [];
$html = dispatchAsset([]);
verify(strpos($html, '000123') !== false && strpos($html, 'INITIAL') !== false, 'real page reads existing native tags');
$repository = new \FOG\Plugins\AssetManagement\Util\Repository($pdo, static function ($id) { return true; }, '1=1', 'fixture');
foreach ([['000987', 'INITIAL'], ['000987', 'TYPE71']] as $tags) {
    $row = $repository->rows()[0];
    dispatchAsset(['action' => 'tags', '_csrf' => $token, 'revision' => $repository->revision(),
        'hostID' => 71, 'fingerprint' => \FOG\Plugins\AssetManagement\Util\Assignment::fingerprint($row),
        'asset' => $tags[0], 'deviceType' => $tags[1]]);
    $native = $pdo->query('SELECT iID, iHostID, iOtherTag, iOtherTag1 FROM inventory')->fetch(PDO::FETCH_ASSOC);
    verify((int)$native['iID'] === 92 && (int)$native['iHostID'] === 71
        && $native['iOtherTag'] === $tags[0] && $native['iOtherTag1'] === $tags[1]
        && !$pdo->inTransaction(), 'real dispatch commits native row for host 71 / inventory 92');
}
$native = (new ReflectionClass(\FOG\Items\Inventory::class))->getDefaultProperties()['databaseFields'];
verify($native['other1'] === 'iOtherTag' && $native['other2'] === 'iOtherTag1', 'committed columns are those read by native Inventory');
verify(!\FOG\Auth\CSRF::validate('wrong') && !\FOG\Auth\CSRF::validate(null), 'real CSRF rejects invalid and missing tokens');
$incoming = $repository->catalog();
$incoming['types'][] = ['code'=>'NATIVE-IMPORT','alias'=>'Native import','description'=>''];
$_SESSION['asset_import'] = ['catalog'=>$incoming,'revision'=>$repository->revision(),'mode'=>'merge','overwrite'=>false,
    'time'=>time(),'token'=>str_repeat('c',64)];
dispatchAsset(['action'=>'confirmImport','_csrf'=>$token,'revision'=>$repository->revision(),
    'importToken'=>str_repeat('c',64),'confirmConfiguration'=>'yes']);
verify($pdo->query("SELECT COUNT(*) FROM assetType WHERE atCode='NATIVE-IMPORT'")->fetchColumn() == 1,
    'real FOG dispatcher applies confirmed configuration import');
ob_end_clean();
echo "PASS: real FOG 1.7.1 dispatch, PXE settings, import, catalog reload and native tag SQL fixtures (not live FOG).\n";
