<?php
namespace FOG\Plugins\AssetManagement\Tasks;

use FOG\Plugins\AssetManagement\Util\Repository;

class ReconcileAssets extends \FOG\Base\PluginTask
{
    public $name = 'Asset inventory reconciliation';
    public $description = 'Assign known models to empty native Other Tag #2 values.';
    public $interval = 60;

    public function run()
    {
        $repository = new Repository(self::$DB->link(), static function ($id) { return $id > 0; }, '1=1', 'plugin-task');
        $count = $repository->reconcile();
        if ($count) {
            $this->logLine('Assigned device types: ' . $count);
        }
    }
}
