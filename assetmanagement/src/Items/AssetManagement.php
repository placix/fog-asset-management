<?php
namespace FOG\Plugins\AssetManagement\Items;

class AssetManagement extends \FOG\Base\FOGController
{
    protected $databaseTable = 'assetType';
    protected $databaseFields = ['id' => 'atID', 'name' => 'atCode', 'alias' => 'atAlias', 'description' => 'atDescription',
        'expectedRamGiB' => 'atExpectedRamGiB', 'expectedDiskGB' => 'atExpectedDiskGB'];
    protected $databaseFieldsRequired = ['name', 'alias'];
}
