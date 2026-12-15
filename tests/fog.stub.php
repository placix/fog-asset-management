<?php
// Static analysis only; runtime compatibility checks use real FOG classes.
namespace FOG\Base {
    class FOGBase { public static $DB; public static $FOGUser; }
    class FOGController {}
    class FOGManagerController {}
    class FOGPage {
        public static $DB;
        public static $FOGUser;
        public function __construct($name = '') {}
        public static function is_authorized() {}
        public static function clearSettingsCache($key = null) {}
        public function index(...$args) {}
        public static function entityLink($node, $id, $name): string { return ''; }
    }
    class Hook {
        public static $DB;
        public static function getSetting($key) { return null; }
        public function __construct() {}
        protected function registerInstalled($events) {}
    }
    abstract class PluginTask {
        public static $DB;
        abstract public function run();
        protected function logLine($message) {}
    }
}
namespace FOG\Auth {
    class Identity {
        public static function isImpersonating() { return false; }
    }
    class Authorization {
        public static function can($permission) { return true; }
        public static function objectInScope($node, $id) { return true; }
        public static function scopedObjectWhere($node, $column) { return '1=1'; }
    }
    class CSRF {
        public static function token(): string { return ''; }
        public static function validate(?string $provided = null): bool { return true; }
    }
}
namespace FOG\Items {
    class Plugin {
        public static function bundledWebRoot() { return '../lib/plugins/'; }
    }
    class Schema {
        public static function applyUpdates($schema, $applied) { return ['error' => null]; }
    }
}

namespace FOG\Router { class HTTPResponseCodes { public static function breakHead($status, $body) {} } class Route { public static function getList($type, $find = []) { return []; } } }
