<?php
namespace FOG\Base {
    class FOGPage {
        public static $DB;
        public static $FOGUser;
        public function __construct($name = '') {}
        public static function is_authorized() {}
        public function index(...$args) {}
        public static function entityLink($node, $id, $name): string {
            return '<a href="../management/index.php?node=' . htmlspecialchars($node, ENT_QUOTES, 'UTF-8')
                . '&sub=edit&id=' . (int)$id . '">' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . ' - (' . (int)$id . ')</a>';
        }
    }
}
namespace FOG\Auth {
    class Identity {
        public static function isImpersonating() { return false; }
    }
    class Authorization {
        public static $manage = true;
        public static $hostView = true;
        public static function can($permission) {
            return ($permission !== 'fogassetmanagement.manage' || self::$manage)
                && ($permission !== 'host.view' || self::$hostView);
        }
        public static function objectInScope($node, $id) { return $id !== 4; }
        public static function scopedObjectWhere($node, $column) { return 'h.hostID <> 4'; }
    }
    class CSRF {
        public static function token(): string { return 'fixture-token'; }
        public static function validate(?string $value = null): bool { return $value === self::token(); }
    }
}
namespace {
    ob_start();
    require __DIR__ . '/run.php';
    $_SESSION = [];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $node = 'fogassetmanagement';
    $sub = 'index';
    $page = new \FOG\Plugins\AssetManagement\Pages\AssetManagementManagement();
    $post = new ReflectionMethod($page, 'post');
    $post->setAccessible(true);
    $submit = static function (array $fields) use ($post, $page, $repository) {
        $_POST = $fields + ['_csrf' => 'fixture-token', 'revision' => $repository->revision()];
        return $post->invoke($page, $repository);
    };
    $submit(['action' => 'type', 'code' => 'T99', 'alias' => 'Test alias', 'description' => 'Test description']);
    verify(in_array('T99', array_column($repository->catalog()['types'], 'code'), true), 'page creates internal type');
    $submit(['action' => 'manufacturer', 'manufacturer' => 'test-vendor', 'names' => 'Test Vendor; Test Vendor Inc.']);
    $submit(['action' => 'rule', 'manufacturer' => 'test-vendor', 'source' => 'sysproduct', 'mode' => 'exact', 'pattern' => 'MODEL99', 'code' => 'T99']);
    verify((new \FOG\Plugins\AssetManagement\Util\ModelMatcher($repository->catalog()))->match(
        ['sysman' => 'Test Vendor Inc.', 'sysproduct' => 'MODEL99'])['internal_type'] === 'T99', 'page manufacturer aliases and model rule creation');
    fails(static function () use ($submit) {
        $submit(['action' => 'rule', 'manufacturer' => 'test-vendor', 'source' => 'sysproduct', 'mode' => 'exact', 'pattern' => 'model99', 'code' => 'T99']);
    }, 'page rejects normalized duplicate rule');
    $submit(['action' => 'manufacturer', 'manufacturer' => 'test-vendor', 'names' => 'Test Vendor']);
    verify((new \FOG\Plugins\AssetManagement\Util\ModelMatcher($repository->catalog()))->match(
        ['sysman' => 'Test Vendor Inc.', 'sysproduct' => 'MODEL99'])['status'] === 'unmatched', 'page removes manufacturer alias');
    $submit(['action' => 'preview', 'search' => '', 'type' => '', 'sort' => 'hostName', 'page' => 0]);
    verify(isset($_SESSION['asset_preview']['token']), 'page creates server-side reconciliation preview');
    $submit(['action' => 'apply', 'previewToken' => $_SESSION['asset_preview']['token'], 'selected' => ['1']]);
    verify($repository->rows()[0]['deviceType'] === 'T11', 'page applies selected preview');
    fails(static function () use ($submit) { $submit(['action' => 'apply', 'previewToken' => 'replayed']); }, 'page rejects preview replay');
    $submit(['action' => 'removeRule', 'ruleIndex' => count($repository->catalog()['rules']) - 1]);
    verify(!in_array('test-vendor', array_column($repository->catalog()['rules'], 'manufacturer'), true), 'page removes model rule');
    $row = $repository->rows()[0];
    $submit(['action' => 'tags', 'hostID' => 1, 'fingerprint' => \FOG\Plugins\AssetManagement\Util\Assignment::fingerprint($row),
        'asset' => '<script>alert(1)</script>', 'deviceType' => 'MANUAL']);
    \FOG\Base\FOGPage::$DB = new class($db) {
        private $connection;
        public function __construct($db) { $this->connection = $db; }
        public function link() { return $this->connection; }
    };
    \FOG\Base\FOGPage::$FOGUser = new class { public function get($field) { return 1; } };
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = ['editHost'=>1];
    ob_start();
    $page->index();
    $html = ob_get_clean();
    verify(strpos($html, '<script>alert(1)</script>') === false && strpos($html, '&lt;script&gt;') !== false, 'page escapes stored hostile inventory text');
    verify(strpos($html, 'Serial Number') !== false && strpos($html, 'Save tags') !== false, 'page renders overview and administrative forms');
    verify(strpos($html, 'action="?node=fogassetmanagement&amp;sub=list"') !== false
        && strpos($html, 'sub=index') === false, 'forms use the native list dispatch permission contract');
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $submit(['action' => 'saveModels', 'code' => 'UI01', 'alias' => 'Unified type', 'manualModels' => "MODEL-1\nMODEL-2",
        'modelManufacturer' => 'Example Systems', 'reviewModels' => 'yes']);
    verify((new \FOG\Plugins\AssetManagement\Util\ModelMatcher($repository->catalog()))->match(
        ['sysman' => 'Example Systems', 'sysproduct' => 'MODEL-2'])['internal_type'] === 'UI01', 'page saves multiple hardware models through unified form');
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = ['view' => 'mappings', 'editType' => 'UI01'];
    ob_start();
    $page->index();
    $mappingHtml = ob_get_clean();
    verify(strpos($mappingHtml, 'Detected hardware models') !== false && strpos($mappingHtml, 'Registered hosts') !== false,
        'mapping view exposes discovered inventory models and host counts');
    verify(strpos($mappingHtml, 'Associated Hardware Models') !== false && strpos($mappingHtml, 'Remove association') !== false,
        'unified type view exposes associated model editing and removal');
    $advancedStart = strpos($mappingHtml, '<summary>Advanced:');
    verify($advancedStart !== false && strpos(substr($mappingHtml, 0, $advancedStart), 'name="source"') === false
        && strpos($mappingHtml, 'Save aliases') > $advancedStart, 'technical manufacturer and source controls stay inside optional Advanced section');
    verify(strpos($mappingHtml, 'sub=list&amp;view=mappings') !== false, 'mapping form submissions retain the selected section');
    \FOG\Auth\Authorization::$manage = false;
    ob_start();
    $page->index();
    $readOnly = ob_get_clean();
    verify(strpos($readOnly, 'Detected hardware models') !== false && strpos($readOnly, 'name="models[]"') === false
        && strpos($readOnly, 'Save aliases') === false && strpos($readOnly, 'method="post"') === false,
        'view-only mapping page shows discovery without management forms');
    echo "Page action fixtures passed; authorization and CSRF dependencies are mocked.\n";
    ob_end_flush();
}
