<?php
declare(strict_types=1);
namespace FOG\Plugins\AssetManagement\Util;

use FOG\Auth\Authorization;
use FOG\Router\HTTPResponseCodes;

final class DeviceTypeRoutes extends \FOG\Base\FOGBase
{
    public static function deviceTypes(): void
    {
        $status = 200;
        try {
            if (!self::$FOGUser || !self::$FOGUser->isValid()) {
                $status = 401; $body = ['code' => 'unauthenticated'];
            } elseif (!Authorization::can('fogassetmanagement.view')) {
                $status = 403; $body = ['code' => 'permission_denied'];
            } else {
                // This catalog is global configuration, as in the permission-guarded management page.
                // No host data, alias, description, model mapping or write operation is exposed.
                $body = DeviceTypeCatalog::read(self::$DB->link());
            }
        } catch (\Throwable $error) {
            $status = 500; $body = ['code' => 'catalog_unavailable'];
        }
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        HTTPResponseCodes::breakHead($status, json_encode($body, JSON_THROW_ON_ERROR));
    }
}
