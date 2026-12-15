<?php
declare(strict_types=1);
namespace FOG\Plugins\AssetManagement\Util;

final class Catalog
{
    /** Positive DECIMAL(12,3), canonical string internally; null means unspecified. */
    public static function capacity($value, string $label = 'Capacity'): ?string
    {
        if (is_string($value)) { $value = trim($value); }
        if ($value === null || $value === '') { return null; }
        if (is_int($value)) { $value = (string)$value; }
        elseif (is_float($value)) {
            if (!is_finite($value) || (float)number_format($value, 3, '.', '') !== $value) {
                throw new \InvalidArgumentException($label . ' supports positive values with at most three decimal places.');
            }
            $value = number_format($value, 3, '.', '');
        }
        if (!is_string($value) || !preg_match('/^[0-9]{1,9}(?:\.[0-9]{1,3})?$/D', trim($value))) {
            throw new \InvalidArgumentException($label . ' must be positive, at most 999999999.999, with up to three decimal places.');
        }
        $parts = explode('.', trim($value));
        $whole = ltrim($parts[0], '0');
        $fraction = rtrim($parts[1] ?? '', '0');
        $result = ($whole === '' ? '0' : $whole) . ($fraction === '' ? '' : '.' . $fraction);
        if ($result === '0') { throw new \InvalidArgumentException($label . ' must be greater than zero; leave it blank if unknown.'); }
        return $result;
    }

    /** Native RC-17 Other Tag fields are VARCHAR(50), measured in characters, not bytes. */
    public static function inventoryTag($value): string
    {
        self::text($value, 200, true);
        if (preg_match_all('/./us', $value) > 50) {
            throw new \InvalidArgumentException('Native inventory tags support at most 50 characters.');
        }
        // Native inventory values are data, not normalized catalog identifiers.
        return $value;
    }

    public static function text($value, int $limit = 255, bool $empty = false): string
    {
        if (!is_string($value) || !preg_match('//u', $value)
            || preg_match('/[\x00-\x1f\x7f]/u', $value) || strlen($value) > $limit
            || (!$empty && trim($value) === '')) {
            throw new \InvalidArgumentException('Invalid text value.');
        }
        return trim($value);
    }

    public static function normalize(string $value): string
    {
        return strtoupper((string)preg_replace('/\s+/u', ' ', trim($value)));
    }

    public static function validate(array $catalog): void
    {
        new ModelMatcher($catalog);
        $ids = [];
        foreach ($catalog['manufacturers'] as $entry) {
            $id = self::text($entry['id'], 64);
            if (isset($ids[$id])) {
                throw new \InvalidArgumentException('Duplicate manufacturer identifier.');
            }
            $ids[$id] = true;
            foreach ($entry['names'] as $name) {
                self::text($name);
            }
        }
        foreach ($catalog['types'] as $entry) {
            self::text($entry['code'], 64);
            self::text($entry['alias']);
            self::text($entry['description'] ?? '', 4096, true);
            self::capacity($entry['expectedRamGiB'] ?? null, 'Expected RAM');
            self::capacity($entry['expectedDiskGB'] ?? null, 'Expected Disk Capacity');
        }
        foreach ($catalog['rules'] as $i => $rule) {
            $pattern = self::normalize(self::text($rule['pattern']));
            if ($rule['mode'] === 'prefix' && strlen($pattern) < 4) {
                throw new \InvalidArgumentException('Prefix rules require at least four characters.');
            }
            foreach (array_slice($catalog['rules'], 0, $i) as $other) {
                if ($rule['manufacturer'] !== $other['manufacturer'] || $rule['source'] !== $other['source']) {
                    continue;
                }
                $previous = self::normalize($other['pattern']);
                $duplicate = $rule['mode'] === $other['mode'] && $pattern === $previous;
                $overlap = $rule['mode'] === 'prefix' && $other['mode'] === 'prefix'
                    && (strpos($pattern, $previous) === 0 || strpos($previous, $pattern) === 0);
                if ($duplicate || $overlap) {
                    throw new \InvalidArgumentException('Duplicate or overlapping model rules.');
                }
            }
        }
    }
}
