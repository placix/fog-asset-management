<?php
declare(strict_types=1);
namespace FOG\Plugins\AssetManagement\Util;

/** The configured global registry, never discovered inventory/model values. Read only. */
final class DeviceTypeCatalog
{
    public const LIMIT = 2000;

    public static function read(\PDO $db): array
    {
        $statement = $db->query('SELECT atCode FROM assetType ORDER BY atCode LIMIT 2001');
        if (!$statement) { throw new \RuntimeException('Device type catalog unavailable.'); }
        $codes = $statement->fetchAll(\PDO::FETCH_COLUMN);
        if (count($codes) > self::LIMIT) { throw new \RuntimeException('Device type catalog limit exceeded.'); }
        $data = [];
        foreach ($codes as $code) {
            Catalog::text($code, 64); // Validate; retain the exact configured code for prefix matching.
            $data[] = ['code' => $code];
        }
        return ['protocol' => 1, 'source' => 'fogassetmanagement', 'data' => $data, 'recordsTotal' => count($data)];
    }
}
