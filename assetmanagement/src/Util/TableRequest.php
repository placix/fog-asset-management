<?php
declare(strict_types=1);
namespace FOG\Plugins\AssetManagement\Util;

/** Small boundary adapter for the native RC-17 DataTables wire format. */
final class TableRequest
{
    public const COLUMNS = ['hostName', 'assetNumber', 'deviceType', 'alias', 'sysman', 'sysproduct', 'serial', 'status', 'actions'];
    public const SORTABLE = ['hostName', 'assetNumber', 'deviceType', 'sysman', 'sysproduct', 'serial'];

    private static function number($value, int $maximum): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[0-9]+$/D', (string)$value)
            || strlen((string)$value) > 10 || (int)$value > $maximum) {
            throw new \InvalidArgumentException('Invalid table pagination.');
        }
        return (int)$value;
    }

    public static function decode($json): array
    {
        if (!is_string($json) || strlen($json) > 16384) { throw new \InvalidArgumentException('Invalid table request.'); }
        try { $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR); }
        catch (\JsonException $error) { throw new \InvalidArgumentException('Invalid table request.'); }
        if (!is_array($data)) { throw new \InvalidArgumentException('Invalid table request.'); }
        return self::parse($data);
    }

    public static function parse(array $data): array
    {
        $draw = self::number($data['draw'] ?? 0, 2147483647);
        $start = self::number($data['start'] ?? 0, 10000000);
        $length = self::number($data['length'] ?? 25, 100);
        if (!in_array($length, [10, 25, 50, 100], true)) { throw new \InvalidArgumentException('Unsupported table page size.'); }
        $search = $data['search'] ?? ['value' => ''];
        if (!is_array($search) || !in_array($search['regex'] ?? false, [false, 'false'], true)) {
            throw new \InvalidArgumentException('Regular-expression search is not supported.');
        }
        $value = $search['value'] ?? '';
        Catalog::text($value, 255, true);
        $mode = Catalog::text($data['searchBy'] ?? 'asset', 16);
        if (!in_array($mode, ['asset', 'hostname', 'all'], true)) { throw new \InvalidArgumentException('Invalid search mode.'); }
        $type = Catalog::inventoryTag($data['type'] ?? '');
        $order = $data['order'] ?? [];
        $columns = $data['columns'] ?? array_map(static function ($key) { return ['data' => $key]; }, self::COLUMNS);
        if (!is_array($order) || count($order) > 1 || !is_array($columns) || count($columns) !== count(self::COLUMNS)) {
            throw new \InvalidArgumentException('Invalid table columns or order.');
        }
        $keys = [];
        foreach ($columns as $column) {
            if (!is_array($column) || !isset($column['data']) || !in_array($column['data'], self::COLUMNS, true)
                || (isset($column['search']) && (!is_array($column['search']) || ($column['search']['value'] ?? '') !== ''))) {
                throw new \InvalidArgumentException('Unsupported table column or column search.');
            }
            $keys[] = $column['data'];
        }
        if (count(array_unique($keys)) !== count(self::COLUMNS) || !empty($data['searchBuilder'])) {
            throw new \InvalidArgumentException('Unsupported table filter.');
        }
        $sort = 'hostName'; $direction = 'asc';
        if ($order) {
            $first = reset($order);
            if (!is_array($first)) { throw new \InvalidArgumentException('Invalid table order.'); }
            $index = self::number($first['column'] ?? null, count(self::COLUMNS) - 1);
            $sort = $keys[$index]; $direction = $first['dir'] ?? '';
            if (!in_array($sort, self::SORTABLE, true) || !in_array($direction, ['asc', 'desc'], true)) {
                throw new \InvalidArgumentException('Unsupported table order.');
            }
        }
        return compact('draw', 'start', 'length', 'value', 'mode', 'type', 'sort', 'direction');
    }
}
