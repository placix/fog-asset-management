<?php
// Explicitly opt-in loopback fixture. Synthetic data/auth doubles, never a FOG installation.
namespace FOG\Base {
    class FOGPage {
        public static $DB; public static $FOGUser;
        public function __construct($name = '') { }
        public static function is_authorized() { }
        public static function clearSettingsCache($key = null) { }
        public static function entityLink($node, $id, $name): string {
            return '<a href="../management/index.php?node=host&sub=edit&id=' . (int)$id . '">' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</a>';
        }
    }
    class FOGManagerController { }
}
namespace FOG\Auth {
    class Identity { public static function isImpersonating() { return ($_SESSION['fixturePolicy'] ?? '') === 'impersonating'; } }
    class Authorization {
        public static function can($key) {
            $policy=$_SESSION['fixturePolicy'] ?? '';
            return !($key === 'fogassetmanagement.manage' && $policy === 'denied') && !($key === 'host.view' && $policy === 'hidden-hosts');
        }
        public static function objectInScope($node, $id) { return (int)$id !== 4; }
        public static function scopedObjectWhere($node, $column) { return 'h.hostID <> 4'; }
    }
    class CSRF {
        public static function token(): string { return ($_SESSION['fixturePolicy'] ?? '') === 'expired' ? 'synthetic-expired-token' : 'synthetic-browser-token'; }
        public static function validate(?string $token = null): bool { return $token === self::token(); }
    }
}
namespace {
    $work = realpath(getenv('ASSET_BROWSER_WORK') ?: '');
    $reference = realpath(getenv('ASSET_BROWSER_REFERENCE') ?: '');
    if (PHP_SAPI !== 'cli-server' || !$work || !$reference || !is_file($work . '/fixture.marker')
        || !is_file($reference . '/src/Boot/IpxeBootMenu.php')) { http_response_code(404); exit; }
    // Native script policy without inline/eval exceptions. Styles match the pinned FOG policy.
    header("Content-Security-Policy: default-src 'none'; script-src 'self'; connect-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; font-src 'self' data:; base-uri 'self'; form-action 'self'; frame-ancestors 'self'");
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    foreach (['/reference/' => $reference . '/management/', '/plugin/' => dirname(__DIR__) . '/assetmanagement/js/'] as $prefix=>$root) {
        if (strpos($path, $prefix) === 0) {
            $file = realpath($root . substr($path, strlen($prefix)));
            if (!$file || strpos($file, realpath($root) . DIRECTORY_SEPARATOR) !== 0 || !is_file($file)) { http_response_code(404); exit; }
            $ext = pathinfo($file, PATHINFO_EXTENSION);
            if (!in_array($ext, ['js','css','woff','woff2','ttf'], true)) { http_response_code(404); exit; }
            header('Content-Type: ' . ($ext === 'js' ? 'application/javascript' : ($ext === 'css' ? 'text/css' : 'application/octet-stream')));
            readfile($file); exit;
        }
    }
    session_save_path($work); session_start();
    if (strpos($path, '/system/userpref/') === 0) {
        header('Content-Type: application/json');
        $key = basename($path);
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
            $input = json_decode(file_get_contents('php://input'), true);
            $_SESSION['preferences'][$key] = $input['value'] ?? '';
        }
        echo json_encode(['value'=>$_SESSION['preferences'][$key] ?? '']); exit;
    }
    require __DIR__ . '/bootstrap.php';
    $file = $work . '/fixture.sqlite'; $fresh = !file_exists($file);
    $db = new \PDO('sqlite:' . $file, null, null, [\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);
    if ($fresh) {
        $db->exec('CREATE TABLE globalSettings (settingKey TEXT PRIMARY KEY, settingDesc TEXT, settingValue TEXT, settingCategory TEXT)');
        foreach ((new \FOG\Plugins\AssetManagement\Managers\AssetManagementManager())->schema() as $sql) {
            assetTestSchemaStep($db, $sql);
        }
        $db->exec('CREATE TABLE hosts (hostID INTEGER PRIMARY KEY, hostName TEXT)');
        $db->exec('CREATE TABLE inventory (iID INTEGER PRIMARY KEY, iHostID INTEGER, iOtherTag TEXT, iOtherTag1 TEXT,
            iSysman TEXT, iSysproduct TEXT, iSysversion TEXT, iMbproductname TEXT, iSysserial TEXT)');
        $db->exec('CREATE INDEX fixture_host_inventory ON inventory(iHostID)');
        $host = $db->prepare('INSERT INTO hosts VALUES (?, ?)');
        $inventory = $db->prepare('INSERT INTO inventory VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        for ($id=1; $id<=120; $id++) {
            $host->execute([$id,'fixture-host-' . sprintf('%03d',$id)]);
            $inventory->execute([$id,$id,sprintf('%06d',$id),'','Fixture Manufacturer','MODEL-' . sprintf('%03d',$id),'','','serial-' . $id]);
        }
    }
    // Fixture-only controls, guarded by CLI-server + private marker above. Never packaged.
    if ($path === '/fixture-control') {
        $mode = $_GET['mode'] ?? '';
        if (!in_array($mode,['reset','denied','impersonating','expired','hidden-hosts','stale','database','cross','contextual','wildcards'],true)) { http_response_code(400); exit; }
        if ($mode === 'wildcards') {
            foreach ([[1701,'FUJITSU'],[1702,'Unrelated fixture manufacturer']] as [$id,$vendor]) {
                $db->prepare('INSERT INTO hosts VALUES (?,?)')->execute([$id,'wildcard-fixture-'.$id]);
                $db->prepare('INSERT INTO inventory VALUES (?,?,?,?,?,?,?,?,?)')->execute([$id,$id,'001701','',$vendor,'FUTRO S7010','','','']);
            }
        }
        $_SESSION['fixturePolicy'] = in_array($mode,['denied','impersonating','expired','hidden-hosts'],true) ? $mode : '';
        $db->exec('DROP TRIGGER IF EXISTS fixture_audit_failure');
        if ($mode === 'stale') { $db->exec('UPDATE assetState SET asRevision = asRevision + 1 WHERE asID=1'); }
        if ($mode === 'database') { $db->exec("CREATE TRIGGER fixture_audit_failure BEFORE INSERT ON assetAudit BEGIN SELECT RAISE(ABORT,'synthetic database failure'); END"); }
        if ($mode === 'cross') {
            $db->exec("INSERT OR IGNORE INTO hosts VALUES (151,'cross-manufacturer-fixture'),(152,'missing-manufacturer-fixture')");
            $db->exec("INSERT OR IGNORE INTO inventory VALUES (151,151,'000151','','Another Fixture Maker','MODEL-001','','',''),(152,152,'000152','','','MISSING-MANUFACTURER','','','')");
        }
        if ($mode === 'contextual') {
            $db->exec("INSERT OR IGNORE INTO hosts VALUES (153,'contextual-Q11-fixture')");
            $db->exec("INSERT OR IGNORE INTO inventory VALUES (153,153,'000153','','Fixture Manufacturer','Z9QT999','','','')");
        }
        header('Content-Type: application/json'); echo '{"fixture":true}'; exit;
    }
    if ($path === '/fixture-state') {
        header('Content-Type: application/json');
        $tags = null;
        if (isset($_GET['host'])) {
            $query = $db->prepare('SELECT iOtherTag AS asset, iOtherTag1 AS type FROM inventory WHERE iHostID = ?');
            $query->execute([(int) $_GET['host']]);
            $tags = $query->fetch(\PDO::FETCH_ASSOC);
        }
        echo json_encode(['revision'=>$db->query('SELECT asRevision FROM assetState WHERE asID=1')->fetchColumn(),
            'audit'=>$db->query('SELECT COUNT(*) FROM assetAudit')->fetchColumn(), 'attempts'=>$_SESSION['fixtureAttempts'] ?? 0,
            'tagAttempts'=>$_SESSION['fixtureTagAttempts'] ?? 0, 'tags'=>$tags]); exit;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'saveModels') {
        $_SESSION['fixtureAttempts'] = ($_SESSION['fixtureAttempts'] ?? 0) + 1;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'tags') {
        $_SESSION['fixtureTagAttempts'] = ($_SESSION['fixtureTagAttempts'] ?? 0) + 1;
    }
    \FOG\Base\FOGPage::$DB = new class($db) {
        private $db; public function __construct($db) { $this->db=$db; } public function link() { return $this->db; }
    };
    \FOG\Base\FOGPage::$FOGUser = new class { public function get($key) { return 1; } };
    $node = 'fogassetmanagement'; $sub = 'list';
    $page = new \FOG\Plugins\AssetManagement\Pages\AssetManagementManagement();
    ob_start(); $page->index(); $html = ob_get_clean();
    $styles = array_map(static function ($name) { return '/reference/css/' . $name; },
        ['bootstrap5.min.css','datatables.min.css','adminlte4.min.css','fog-default-ui.min.css']);
    $scripts = ['/plugin/fog.fogassetmanagement.list.js','/plugin/fog.fogassetmanagement.tables.js'];
    if (isset($_GET['contentOnly'])) {
        header('X-FOG-PageTitle: Asset%20Management%20fixture');
        header('X-FOG-BCacheVer: fixture');
        header('X-FOG-Stylesheets: ' . json_encode($styles));
        header('X-FOG-JavaScripts: ' . json_encode($scripts));
        header('X-FOG-Common-JavaScripts: []');
        echo $html; exit;
    }
    echo '<!doctype html><html lang="en" data-bs-theme="' . (($_GET['theme'] ?? '') === 'dark' ? 'dark' : 'light') . '"><head>'
        . '<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    foreach (['bootstrap5.min.css','datatables.min.css','adminlte4.min.css','fog-default-ui.min.css'] as $css) {
        echo '<link rel="stylesheet" href="/reference/css/' . $css . '">';
    }
    echo '</head><body><nav aria-label="Synthetic AJAX navigation">';
    foreach (['assets','mappings','transfer'] as $view) {
        echo '<a id="fixture-nav-' . $view . '" class="ajax-page-link" href="?node=fogassetmanagement&amp;sub=list&amp;view=' . $view . '">' . $view . '</a> ';
    }
    echo '</nav><main class="container-fluid p-3"><input type="hidden" id="pageLength" value="25">'
        . '<input type="hidden" id="scrollMode" value="paged"><input type="hidden" id="apiBase" value="/">'
        . '<div id="ajaxPageWrapper">' . $html . '</div></main>';
    foreach (['jquery.min.js','bootstrap5.bundle.min.js','fog/bootstrap-jquery-shim.js','pace.min.js','select2.full.min.js','datatables.min.js',
        'dataTables.dateTime.min.js','fog/fog.common.js'] as $js) { echo '<script src="/reference/js/' . $js . '"></script>'; }
    echo '<div id="scripts"><script src="/plugin/fog.fogassetmanagement.list.js"></script>'
        . '<script src="/plugin/fog.fogassetmanagement.tables.js"></script></div></body></html>';
}
