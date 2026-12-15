<?php
namespace FOG\Plugins\AssetManagement\Hooks;

use FOG\Plugins\AssetManagement\Util\PxeImageMenu;
use FOG\Router\Route;

class DeviceTypeImages extends \FOG\Base\Hook
{
    public $name = 'DeviceTypeImages';
    public $node = 'assetmanagement';
    public $description = 'Optional device-type-aware native Deploy Image selection';

    public function __construct()
    {
        parent::__construct();
        $this->registerInstalled([['IPXE_EDIT', 'images']]);
    }

    public function images($args)
    {
        // Neither task boot output nor multicast contains this native image-list batch.
        if (!isset($args['ipxe']['ImageListing'])
            || (string)self::getSetting(PxeImageMenu::SETTING) !== '1'
            || (string)self::getSetting('FOG_IMAGE_LIST_MENU') !== '1') { return; }
        try {
            $host = $args['Host'];
            $registered = $host->isValid() && !$host->get('pending');
            $type = null;
            if ($registered) {
                // Read the Inventory model by the resolved FOG Host ID, never a submitted type or alias.
                $inventory = Route::getList('inventory', ['hostID' => $host->get('id')]);
                if (count($inventory) === 1) {
                    $row = reset($inventory);
                    $type = (string)$row->other2;
                }
            }
            $known = self::$DB->link()->query('SELECT atCode FROM assetType')->fetchAll(\PDO::FETCH_COLUMN);
            $images = [];
            foreach ((array)Route::getList('image', ['isEnabled' => 1]) as $image) {
                $images[] = ['id' => $image->id, 'name' => (string)$image->name, 'enabled' => $image->isEnabled];
            }
            $selection = PxeImageMenu::select($images, $registered, $type, $known);
            $args['ipxe'] = PxeImageMenu::render($args['ipxe'], $selection);
        } catch (\Throwable $error) {
            // Never print exception messages, inventory, connection details or credentials into iPXE/logs.
            error_log('fogassetmanagement pxe.filter_unavailable');
            try {
                $args['ipxe'] = PxeImageMenu::fallback($args['ipxe']);
                return;
            } catch (\Throwable $unsupported) { }
            // Even a failed lookup must not let a native image timeout start a deployment.
            foreach ($args['ipxe']['ImageListing'] as &$line) {
                if (is_string($line) && strpos($line, 'choose ') === 0) {
                    $line = 'choose target && goto ${target} || goto MENU';
                }
            }
            unset($line);
            array_splice($args['ipxe']['ImageListing'], 3, 0,
                ['item --gap -- Device type filter unavailable - showing the native enabled image list.']);
        }
    }
}
