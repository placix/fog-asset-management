<?php
// Actual FOG declarations and discovery, without server boot or database access.
$root = $argv[1] ?? '';
if (!is_file($root . '/commons/init.php')) {
    exit("Usage: php tests/fog-compat.php /path/to/fogproject/packages/web\n");
}
require __DIR__ . '/bootstrap.php';
if (!function_exists('_')) {
    function _($message) { return $message; }
}
define('DS', DIRECTORY_SEPARATOR);
define('BASEPATH', realpath($root));
define('FOG_PLUGIN_DIR', realpath(__DIR__ . '/../'));
define('FOG_CACHE_DIR', sys_get_temp_dir() . '/asset-compat-' . getmypid());
require $root . '/commons/init.php';
$scan = new ReflectionMethod(Initiator::class, '_scanPluginSource');
$scan->setAccessible(true);
$files = $scan->invoke(null);
$cache = new ReflectionProperty(Initiator::class, 'pluginFileList');
$cache->setAccessible(true);
$cache->setValue(null, $files);
spl_autoload_register(static function ($class) use ($root) {
    if (strpos($class, 'FOG\\') === 0) {
        $path = $root . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($path)) { require $path; }
    }
});
foreach ($files as $file) {
    $fqcn = Initiator::pluginFqcnFor($file);
    verify($fqcn !== '' && class_exists($fqcn), 'actual discovery: ' . basename($file));
}
$manifest = \FOG\Items\Plugin::readManifest(FOG_PLUGIN_DIR . '/assetmanagement');
verify($manifest['name'] === 'assetmanagement', 'manifest discovery');
verify(\FOG\Items\Plugin::compatError($manifest, '1.7.1') === '', 'FOG 1.7.1 admitted');
verify(\FOG\Items\Plugin::compatError($manifest, '1.7.0') !== '', 'older FOG refused');
verify(\FOG\Items\Plugin::compatError($manifest, '1.7.2') === '', 'FOG 1.7.2 admitted');
verify(\FOG\Items\Plugin::compatError($manifest, '1.7.3') !== '', 'unqualified newer FOG refused');
$hook = (new ReflectionClass('FOG\\Plugins\\AssetManagement\\Hooks\\AssetMenu'))->newInstanceWithoutConstructor();
$routes = [];
$hook->deviceTypeRoutes(['routes' => &$routes]);
verify(count($routes) === 1 && $routes[0]['method'] === 'GET' && $routes[0]['path'] === '/ext/fogassetmanagement/device-types', 'one explicit read route; no generic resource writes registered');
verify($routes[0]['auth'] === 'required' && $routes[0]['permission'] === 'fogassetmanagement.view', 'read route preserves API authentication and existing catalog permission');
verify(is_callable($routes[0]['handler']), 'real-source discovered device-type handler resolves');
$validator = new ReflectionMethod(\FOG\Router\Route::class, '_validatePluginRoute');
$validator->setAccessible(true);
$normalized = $validator->invoke(null, $routes[0], []);
verify(is_array($normalized) && $normalized['auth'] === 'required', 'actual pinned FOG validates the plugin route declaration');
$registry = [];
$hook->permissions(['registry' => &$registry]);
foreach (['', 'list', 'index'] as $sub) {
    $node = 'fogassetmanagement';
    $assets = [];
    $hook->javascript(['files' => &$assets]);
    verify($assets === ['../lib/plugins/assetmanagement/js/fog.fogassetmanagement.list.js', '../lib/plugins/assetmanagement/js/fog.fogassetmanagement.tables.js'],
        'real plugin asset path for sub=' . $sub);
}
$node = 'host';
$assets = [];
$hook->javascript(['files' => &$assets]);
verify($assets === [], 'form script is limited to the plugin node');
verify($registry['fogassetmanagement'] === ['view', 'manage'], 'permission registry contract');
$registryProperty = new ReflectionProperty(\FOG\Auth\Authorization::class, '_registry');
$registryProperty->setAccessible(true);
$registryProperty->setValue(null, array_replace(\FOG\Auth\Authorization::coreRegistry(), $registry));
verify(\FOG\Auth\Authorization::resolvePagePermission('fogassetmanagement', 'list', true) === 'fogassetmanagement.view', 'actual POST list permission contract');
verify(\FOG\Auth\Authorization::resolvePagePermission('fogassetmanagement', 'index', true) === 'fogassetmanagement.edit', 'actual POST index requires undeclared edit action');
verify(!\FOG\Auth\Authorization::impersonationPermits('fogassetmanagement.manage', 'page', 'fogassetmanagement'), 'actual FOG impersonation policy forbids mapping/tag writes');
$menu = [];
$hook->submenu(['node' => 'fogassetmanagement', 'menu' => &$menu]);
verify(isset($menu['list']), 'submenu contract');
$main = [];
$hook->menuData(['hook_main' => &$main]);
verify($main['fogassetmanagement'][0] === 'Asset Management', 'supported standalone plugin menu label');
$hostMenu = ['list' => 'Existing host list', 'add' => 'Existing host creation'];
$hook->submenu(['node' => 'host', 'menu' => &$hostMenu]);
verify($hostMenu === ['list' => 'Existing host list', 'add' => 'Existing host creation'], 'unsupported cross-node submenu leaves native Hosts navigation unchanged');
verify(\FOG\Base\FOGBase::entityLink('host', 150, 'Host <one>')
    === '<a href="../management/index.php?node=host&sub=edit&id=150">Host &lt;one&gt; - (150)</a>',
    'actual native FOG entity link route and escaping');
verify(\FOG\Auth\Authorization::resolvePagePermission('host', 'edit', false) === 'host.view', 'native host detail GET is gated by host.view');
$item = (new ReflectionClass('FOG\\Items\\Inventory'))->newInstanceWithoutConstructor();
$fields = new ReflectionProperty($item, 'databaseFields');
$fields->setAccessible(true);
$map = $fields->getValue($item);
verify($map['other1'] === 'iOtherTag' && $map['other2'] === 'iOtherTag1', 'actual native tag mappings');
verify($map['sysman'] === 'iSysman' && $map['sysproduct'] === 'iSysproduct' && $map['sysserial'] === 'iSysserial', 'actual SMBIOS mappings');
echo "Real FOG declarations passed; no live server integration exercised.\n";
