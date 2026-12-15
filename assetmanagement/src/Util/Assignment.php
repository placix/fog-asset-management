<?php
declare(strict_types=1);
namespace FOG\Plugins\AssetManagement\Util;

final class Assignment
{
    public static function propose(array $row, ModelMatcher $matcher): array
    {
        $match = $matcher->match($row);
        $current = (string)($row['deviceType'] ?? '');
        $target = $match['internal_type'] ?? '';
        return ['status' => $match['status'], 'current' => $current, 'target' => $target,
            'alias' => $match['alias'] ?? '',
            'change' => $match['status'] === 'matched' && $current !== $target,
            'protected' => $current !== '' && $current !== $target];
    }

    public static function fingerprint(array $row): string
    {
        return hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
    }
}
