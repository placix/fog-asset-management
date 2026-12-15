<?php
// Isolated requests: real plugin guards with mocked FOG authentication/CSRF dependencies.
namespace FOG\Base {
    class FOGPage {
        public static function is_authorized() {
            if (($GLOBALS['scenario'] ?? '') === 'anonymous') {
                http_response_code(401);
                exit('Unauthenticated');
            }
        }
        public function __construct($name = '') {}
        public function index(...$args) {}
    }
}
namespace FOG\Auth {
    class Identity {
        public static function isImpersonating() { return in_array($GLOBALS['scenario'] ?? '', ['impersonating', 'impersonating-import'], true); }
    }
    class Authorization {
        public static function can($permission) {
            return !in_array($GLOBALS['scenario'] ?? '', ['readonly', 'readonly-mappings', 'readonly-import', 'export-denied'], true)
                && !(($GLOBALS['scenario'] ?? '') === 'host-edit-denied' && $permission === 'host.edit');
        }
    }
    class CSRF {
        public static function validate(?string $value = null): bool {
            return is_string($value) && hash_equals('fixture-token', $value);
        }
    }
}
namespace {
    require __DIR__ . '/bootstrap.php';
    $scenario = $argv[1] ?? '';
    $node = 'fogassetmanagement';
    $sub = $scenario === 'inherited' ? 'delete' : 'index';
    register_shutdown_function(static function () use ($scenario) {
        $expected = ['inherited' => 404, 'readonly' => 403, 'anonymous' => 401, 'csrf' => 403, 'get-write' => 403,
            'impersonating' => 403, 'readonly-mappings' => 403, 'csrf-mappings' => 403, 'host-edit-denied' => 403,
            'readonly-import' => 403, 'csrf-import' => 403, 'impersonating-import' => 403, 'export-denied' => 403];
        if (http_response_code() !== ($expected[$scenario] ?? 0)) {
            fwrite(STDERR, "FAIL: security request $scenario\n");
            exit(1);
        }
        echo "\nPASS: security request $scenario\n";
    });
    $page = new \FOG\Plugins\AssetManagement\Pages\AssetManagementManagement();
    if ($scenario === 'export-denied') {
        $_GET = ['download'=>'configuration']; $_SERVER['REQUEST_METHOD'] = 'GET';
        $page->index();
        exit(1);
    }
    $_SERVER['REQUEST_METHOD'] = $scenario === 'get-write' ? 'GET' : 'POST';
    $_POST['_csrf'] = in_array($scenario, ['csrf', 'csrf-mappings', 'csrf-import'], true) ? 'bad-token' : 'fixture-token';
    if (in_array($scenario, ['readonly-mappings', 'csrf-mappings', 'host-edit-denied', 'readonly-import', 'csrf-import', 'impersonating-import'], true)) {
        $_POST['action'] = strpos($scenario, '-import') !== false ? 'confirmImport' : ($scenario === 'host-edit-denied' ? 'tags' : 'saveModels');
        $repository = (new ReflectionClass(\FOG\Plugins\AssetManagement\Util\Repository::class))->newInstanceWithoutConstructor();
        $post = new ReflectionMethod($page, 'post');
        $post->setAccessible(true);
        $post->invoke($page, $repository);
    }
    $guard = new \ReflectionMethod($page, 'guard');
    $guard->setAccessible(true);
    $guard->invoke($page, true);
}
