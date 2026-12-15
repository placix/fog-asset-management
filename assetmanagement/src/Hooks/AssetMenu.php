<?php
namespace FOG\Plugins\AssetManagement\Hooks;

class AssetMenu extends \FOG\Base\Hook
{
    public $name = 'AssetMenu';
    public $node = 'assetmanagement';
    // The existing page and permission node is used by persisted FOG roles.
    private const PAGE = 'fogassetmanagement';
    public $description = 'Asset management navigation and permissions';

    public function __construct()
    {
        parent::__construct();
        $this->registerInstalled([
            ['API_PLUGIN_ROUTES', 'deviceTypeRoutes'],
            ['MAIN_MENU_DATA', 'menuData'], ['PERMISSION_REGISTRY_DATA', 'permissions'],
            ['SUB_MENULINK_DATA', 'submenu'],
            ['PAGE_JS_FILES', 'javascript'],
        ]);
    }

    public function deviceTypeRoutes($args)
    {
        $args['routes'][] = [
            'name' => 'assetConfiguredDeviceTypes', 'method' => 'GET',
            'path' => '/ext/fogassetmanagement/device-types',
            'handler' => [\FOG\Plugins\AssetManagement\Util\DeviceTypeRoutes::class, 'deviceTypes'],
            'auth' => 'required', 'permission' => 'fogassetmanagement.view',
        ];
    }

    public function menuData($args)
    {
        $args['hook_main'][self::PAGE] = ['Asset Management', 'fas fa-tags'];
    }

    public function permissions($args)
    {
        $args['registry'][self::PAGE] = ['view', 'manage'];
    }

    public function javascript($args)
    {
        global $node;
        // One script for the bare node URL, list and index. The generic
        // sub-based helper does not fall back to list for an empty sub.
        if ($node === self::PAGE) {
            $args['files'][] = \FOG\Items\Plugin::bundledWebRoot()
                . 'assetmanagement/js/fog.fogassetmanagement.list.js';
            $args['files'][] = \FOG\Items\Plugin::bundledWebRoot()
                . 'assetmanagement/js/fog.fogassetmanagement.tables.js';
        }
    }

    public function submenu($args)
    {
        if ($args['node'] === self::PAGE) {
            $args['menu']['list'] = 'Assets and model mappings';
        }
    }
}
