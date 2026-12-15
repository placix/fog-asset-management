<?php
declare(strict_types=1);
namespace FOG\Plugins\AssetManagement\Util;

/** Portable configuration data only; no FOG objects, SQL, inventory or file execution. */
final class Configuration
{
    public const MAX_BYTES = 1048576;
    public const MAX_ENTRIES = 2000;
    private const FORMAT = 'fogassetmanagement-configuration';

    private static function keys(array $value, array $expected): void
    {
        $keys = array_keys($value);
        sort($keys);
        sort($expected);
        if ($keys !== $expected) {
            throw new \InvalidArgumentException('Configuration has missing or unsupported fields.');
        }
    }

    /** json_decode alone silently accepts duplicate object keys. */
    private static function uniqueKeys(string $json): void
    {
        $stack = [];
        preg_match_all('/"(?:[^"\\\\]|\\\\.)*"|[{}\[\]:,]/s', $json, $matches);
        foreach ($matches[0] as $token) {
            $last = count($stack) - 1;
            if ($token === '{' || $token === '[') {
                $stack[] = ['object' => $token === '{', 'key' => true, 'seen' => []];
            } elseif ($token === '}' || $token === ']') {
                array_pop($stack);
            } elseif ($last >= 0 && $stack[$last]['object']) {
                if ($token === ',') { $stack[$last]['key'] = true; }
                elseif ($token[0] === '"' && $stack[$last]['key']) {
                    $key = 'key:' . json_decode($token, true, 64, JSON_THROW_ON_ERROR);
                    if (isset($stack[$last]['seen'][$key])) {
                        throw new \InvalidArgumentException('Duplicate JSON object field.');
                    }
                    $stack[$last]['seen'][$key] = true;
                    $stack[$last]['key'] = false;
                }
            }
        }
    }

    public static function decode(string $json): array
    {
        if (strlen($json) > self::MAX_BYTES) { throw new \InvalidArgumentException('Configuration exceeds 1 MiB.'); }
        try { $document = json_decode($json, false, 64, JSON_THROW_ON_ERROR); }
        catch (\JsonException $error) { throw new \InvalidArgumentException('Invalid UTF-8 JSON configuration.'); }
        self::uniqueKeys($json);
        if (!$document instanceof \stdClass) { throw new \InvalidArgumentException('Configuration must be a JSON object.'); }
        $document = get_object_vars($document);
        self::keys($document, ['format', 'version', 'types', 'manufacturers', 'rules']);
        if ($document['format'] !== self::FORMAT || !in_array($document['version'], [1,2], true)) {
            throw new \InvalidArgumentException('Unsupported configuration format or version.');
        }
        $catalog = ['version' => 1];
        $total = 0;
        foreach (['types' => $document['version'] === 2 ? ['code','alias','description','expectedRamGiB','expectedDiskGB'] : ['code', 'alias', 'description'], 'manufacturers' => ['id', 'names'],
            'rules' => ['manufacturer', 'source', 'mode', 'pattern', 'type']] as $section => $fields) {
            if (!is_array($document[$section])) { throw new \InvalidArgumentException('Configuration sections must be JSON arrays.'); }
            $catalog[$section] = [];
            foreach ($document[$section] as $record) {
                if (++$total > self::MAX_ENTRIES) { throw new \InvalidArgumentException('Configuration exceeds 2000 definitions.'); }
                if (!$record instanceof \stdClass) { throw new \InvalidArgumentException('Definitions must be JSON objects.'); }
                $entry = get_object_vars($record);
                self::keys($entry, $fields);
                foreach ($entry as $field => $value) {
                    if ($field === 'expectedRamGiB' || $field === 'expectedDiskGB') {
                        if ($value !== null && !is_int($value) && !is_float($value)) { throw new \InvalidArgumentException('Expected capacities must be JSON numbers or null.'); }
                        $entry[$field] = Catalog::capacity($value, $field === 'expectedRamGiB' ? 'Expected RAM' : 'Expected Disk Capacity');
                    } elseif ($field === 'names') {
                        if (!is_array($value)) { throw new \InvalidArgumentException('Manufacturer names must be an array.'); }
                        foreach ($value as $name) { Catalog::text($name); }
                    } elseif (!is_string($value)) { throw new \InvalidArgumentException('Configuration values must be strings.'); }
                }
                $catalog[$section][] = $entry;
            }
        }
        Catalog::validate($catalog);
        return self::canonical($catalog);
    }

    public static function upload(array $file): array
    {
        if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !isset($file['tmp_name'])
            || !is_string($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            throw new \InvalidArgumentException('Select a successfully uploaded JSON file (maximum 1 MiB; check PHP upload limits).');
        }
        $json = file_get_contents($file['tmp_name'], false, null, 0, self::MAX_BYTES + 1);
        if ($json === false) { throw new \InvalidArgumentException('Unable to read uploaded configuration.'); }
        return self::decode($json);
    }

    public static function canonical(array $catalog): array
    {
        Catalog::validate($catalog);
        self::keys($catalog, ['version', 'types', 'manufacturers', 'rules']);
        $out = ['version' => 1, 'types' => [], 'manufacturers' => [], 'rules' => []];
        foreach ($catalog['types'] as $type) {
            $fields = ['code','alias'];
            foreach (['description','expectedRamGiB','expectedDiskGB'] as $field) { if (array_key_exists($field,$type)) { $fields[]=$field; } }
            self::keys($type, $fields);
            $out['types'][] = ['code' => $type['code'], 'alias' => $type['alias'], 'description' => $type['description'] ?? '',
                'expectedRamGiB'=>Catalog::capacity($type['expectedRamGiB'] ?? null),
                'expectedDiskGB'=>Catalog::capacity($type['expectedDiskGB'] ?? null)];
        }
        foreach ($catalog['manufacturers'] as $maker) {
            self::keys($maker, ['id', 'names']);
            $names = $maker['names'];
            sort($names, SORT_STRING);
            $out['manufacturers'][] = ['id' => $maker['id'], 'names' => $names];
        }
        foreach ($catalog['rules'] as $rule) {
            self::keys($rule, ['manufacturer', 'source', 'mode', 'pattern', 'type']);
            $out['rules'][] = ['manufacturer' => $rule['manufacturer'], 'source' => $rule['source'],
                'mode' => $rule['mode'], 'pattern' => $rule['pattern'], 'type' => $rule['type']];
        }
        foreach (['types', 'manufacturers', 'rules'] as $section) {
            usort($out[$section], static function ($a, $b) use ($section) { return strcmp(self::key($section, $a), self::key($section, $b)); });
        }
        return $out;
    }

    public static function encode(array $catalog): string
    {
        $catalog = self::canonical($catalog);
        unset($catalog['version']);
        foreach ($catalog['types'] as &$type) {
            foreach (['expectedRamGiB','expectedDiskGB'] as $field) { $type[$field] = $type[$field] === null ? null : (float)$type[$field]; }
        } unset($type);
        $json = json_encode(['format' => self::FORMAT, 'version' => 2] + $catalog,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        // Export and import share the exact documented bounds and shape.
        self::decode($json);
        return $json;
    }

    private static function key(string $section, array $entry): string
    {
        if ($section === 'types') { return 'type:' . $entry['code']; }
        if ($section === 'manufacturers') { return 'manufacturer:' . $entry['id']; }
        return json_encode([$entry['manufacturer'], $entry['source'], $entry['mode'], Catalog::normalize($entry['pattern'])], JSON_THROW_ON_ERROR);
    }

    public static function plan(array $current, array $incoming, string $mode = 'merge', bool $overwrite = false): array
    {
        if (!in_array($mode, ['merge', 'restore'], true)) { throw new \InvalidArgumentException('Unknown import mode.'); }
        $current = self::canonical($current);
        // Strict field checks also protect programmatic repository callers.
        $incoming = self::canonical($incoming);
        $target = ['version' => 1];
        $changes = [];
        $counts = array_fill_keys(['added', 'updated', 'removed', 'unchanged', 'conflicting'], 0);
        foreach (['types', 'manufacturers', 'rules'] as $section) {
            $old = $new = [];
            foreach ($current[$section] as $entry) { $old[self::key($section, $entry)] = $entry; }
            foreach ($incoming[$section] as $entry) { $new[self::key($section, $entry)] = $entry; }
            $merged = $mode === 'merge' ? $old : [];
            foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $key) {
                $before = $old[$key] ?? null;
                $after = $new[$key] ?? null;
                $conflict = $mode === 'merge' && $before !== null && $after !== null && $before !== $after;
                if ($conflict) { $counts['conflicting']++; }
                $status = $after === null ? ($mode === 'restore' ? 'removed' : 'unchanged')
                    : ($before === null ? 'added' : ($before === $after ? 'unchanged' : 'updated'));
                if ($conflict && !$overwrite) { $status = 'conflicting'; }
                if ($status !== 'conflicting') { $counts[$status]++; }
                if ($after !== null && (!$conflict || $overwrite)) { $merged[$key] = $after; }
                $changes[] = ['section' => $section, 'key' => $key, 'status' => $status, 'before' => $before,
                    'after' => $mode === 'merge' && $after === null ? $before : $after];
            }
            $target[$section] = array_values($merged);
        }
        $error = null;
        try { self::encode($target); } catch (\InvalidArgumentException $failure) { $error = $failure->getMessage(); }
        return ['mode' => $mode, 'overwrite' => $overwrite, 'counts' => $counts, 'changes' => $changes,
            'blocked' => $error !== null || ($counts['conflicting'] > 0 && !$overwrite), 'error' => $error, 'target' => $target];
    }
}
