<?php
declare(strict_types=1);

/** Build-time validation only. Inspects raw ustar headers without extracting or executing PHP. */
final class PluginPackage
{
    public static function files(): array
    {
        return [
            'assetmanagement/LICENSE',
            'assetmanagement/config/plugin.config.php',
            'assetmanagement/js/fog.fogassetmanagement.list.js',
            'assetmanagement/js/fog.fogassetmanagement.tables.js',
            'assetmanagement/src/Hooks/AssetMenu.php',
            'assetmanagement/src/Hooks/DeviceTypeImages.php',
            'assetmanagement/src/Items/AssetManagement.php',
            'assetmanagement/src/Managers/AssetManagementManager.php',
            'assetmanagement/src/Pages/AssetManagementManagement.php',
            'assetmanagement/src/Tasks/ReconcileAssets.php',
            'assetmanagement/src/Util/Assignment.php',
            'assetmanagement/src/Util/Catalog.php',
            'assetmanagement/src/Util/DeviceTypeCatalog.php',
            'assetmanagement/src/Util/DeviceTypeRoutes.php',
            'assetmanagement/src/Util/Configuration.php',
            'assetmanagement/src/Util/ModelMatcher.php',
            'assetmanagement/src/Util/ModelMappings.php',
            'assetmanagement/src/Util/PxeImageMenu.php',
            'assetmanagement/src/Util/Repository.php',
            'assetmanagement/src/Util/TableRequest.php',
        ];
    }

    private static function field(string $value): string
    {
        $parts = explode("\0", $value, 2);
        if (isset($parts[1]) && trim($parts[1], "\0") !== '') {
            throw new RuntimeException('Nonzero data after a tar name terminator.');
        }
        return $parts[0];
    }

    private static function octal(string $value): int
    {
        $value = trim($value, " \0");
        if ($value === '' || !preg_match('/^[0-7]+$/D', $value)) {
            throw new RuntimeException('Invalid tar numeric field.');
        }
        return (int)octdec($value);
    }

    private static function read($stream, int $length, int &$total): string
    {
        if ($length < 0 || $total + $length > 16777216) {
            throw new RuntimeException('Package exceeds the 16 MiB unpacked limit.');
        }
        $result = '';
        while (strlen($result) < $length) {
            $chunk = gzread($stream, $length - strlen($result));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('Truncated or unreadable tar archive.');
            }
            $result .= $chunk;
        }
        $total += $length;
        return $result;
    }

    /** Read the project's static literal manifest; never include untrusted archived PHP. */
    private static function manifest(string $source): void
    {
        $tokens = array_values(array_filter(token_get_all($source, TOKEN_PARSE), static function ($token) {
            return !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
        }));
        if (($tokens[0][0] ?? null) !== T_OPEN_TAG || ($tokens[1][0] ?? null) !== T_VARIABLE
            || ($tokens[1][1] ?? '') !== '$fog_plugin' || ($tokens[2] ?? null) !== '='
            || ($tokens[3] ?? null) !== '[' || array_slice($tokens, -2) !== [']', ';']) {
            throw new RuntimeException('Expected a static $fog_plugin array manifest.');
        }
        $values = [];
        $depth = 1;
        for ($i = 4; $i < count($tokens) - 2; $i++) {
            $token = $tokens[$i];
            if (!is_array($token)) {
                if (!in_array($token, ['[', ']', ','], true)) {
                    throw new RuntimeException('Nonliteral manifest expression.');
                }
                $depth += $token === '[' ? 1 : ($token === ']' ? -1 : 0);
                continue;
            }
            if (!in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_DOUBLE_ARROW], true)) {
                throw new RuntimeException('Nonliteral manifest token.');
            }
            if ($depth === 1 && $token[0] === T_CONSTANT_ENCAPSED_STRING
                && ($tokens[$i + 1][0] ?? null) === T_DOUBLE_ARROW) {
                $key = trim($token[1], "'\"");
                if (!in_array($key, ['name', 'version'], true)) { continue; }
                $literal = $tokens[$i + 2] ?? null;
                if (!is_array($literal) || $literal[0] !== T_CONSTANT_ENCAPSED_STRING
                    || !preg_match('/^([\'\"])([a-z0-9._-]+)\1$/D', $literal[1], $match)
                    || isset($values[$key])) {
                    throw new RuntimeException('Invalid or duplicated manifest identity.');
                }
                $values[$key] = $match[2];
            }
        }
        if ($depth !== 1 || ($values['name'] ?? '') !== 'assetmanagement' || ($values['version'] ?? '') !== '0.4.11') {
            throw new RuntimeException('Manifest plugin name/version does not match assetmanagement 0.4.11.');
        }
    }

    /** Returns SHA-256 hashes keyed by installed regular-file paths. */
    public static function validate(string $archive): array
    {
        if (is_link($archive) || !is_file($archive) || filesize($archive) > 16777216) {
            throw new RuntimeException('Expected a regular package file under 16 MiB.');
        }
        if (file_get_contents($archive, false, null, 0, 2) !== "\x1f\x8b") {
            throw new RuntimeException('Expected gzip-compressed tar data.');
        }
        $stream = gzopen($archive, 'rb');
        if (!$stream) { throw new RuntimeException('Cannot open package.'); }
        $allowed = array_fill_keys(self::files(), true);
        $directories = [];
        foreach (self::files() as $file) {
            $parent = dirname($file);
            while ($parent !== '.') {
                $directories[$parent] = true;
                $parent = dirname($parent);
            }
        }
        $seen = $hashes = [];
        $total = 0;
        try {
            while (true) {
                $header = self::read($stream, 512, $total);
                if ($header === str_repeat("\0", 512)) {
                    if (self::read($stream, 512, $total) !== $header) {
                        throw new RuntimeException('Missing tar end marker.');
                    }
                    while (!gzeof($stream)) {
                        $tail = gzread($stream, 512);
                        if ($tail === false || trim($tail, "\0") !== '' || ($total += strlen($tail)) > 16777216) {
                            throw new RuntimeException('Unsafe trailing archive content.');
                        }
                    }
                    break;
                }
                if (substr($header, 257, 8) !== "ustar\00000") {
                    throw new RuntimeException('Only plain ustar archives are accepted.');
                }
                $checksum = array_sum(unpack('C*', substr_replace($header, str_repeat(' ', 8), 148, 8)));
                if ($checksum !== self::octal(substr($header, 148, 8))) {
                    throw new RuntimeException('Tar header checksum mismatch.');
                }
                $name = self::field(substr($header, 0, 100));
                $prefix = self::field(substr($header, 345, 155));
                $name = ($prefix !== '' ? $prefix . '/' : '') . $name;
                $type = $header[156];
                if (!in_array($type, ['0', "\0", '5'], true) || self::field(substr($header, 157, 100)) !== '') {
                    throw new RuntimeException('Links and special archive entries are forbidden.');
                }
                if ($name === '' || preg_match('/[\\\\:\x00-\x20\x7f-\xff]/', $name)
                    || $name[0] === '/' || strpos($name, '//') !== false
                    || preg_match('#(^|/)\.{1,2}(/|$)#', $name)) {
                    throw new RuntimeException('Unsafe archive path: ' . $name);
                }
                if ($type !== '5' && substr($name, -1) === '/') {
                    throw new RuntimeException('Regular file has a directory path.');
                }
                $name = rtrim($name, '/');
                if (isset($seen[$name]) || ($type === '5' ? !isset($directories[$name]) : !isset($allowed[$name]))) {
                    throw new RuntimeException('Duplicate or unexpected package path: ' . $name);
                }
                $seen[$name] = true;
                $size = self::octal(substr($header, 124, 12));
                if (($type === '5' && $size !== 0) || ($type !== '5' && $size === 0)) {
                    throw new RuntimeException('Invalid directory/file size.');
                }
                $content = self::read($stream, $size, $total);
                if (trim(self::read($stream, (512 - $size % 512) % 512, $total), "\0") !== '') {
                    throw new RuntimeException('Invalid tar padding.');
                }
                if ($type !== '5') {
                    $hashes[$name] = hash('sha256', $content);
                    if ($name === 'assetmanagement/config/plugin.config.php') { self::manifest($content); }
                }
            }
        } finally {
            gzclose($stream);
        }
        if (!isset($seen['assetmanagement']) || count($hashes) !== count($allowed)) {
            throw new RuntimeException('Missing plugin root, runtime file, manifest or LICENSE.');
        }
        return $hashes;
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        if (($argv[1] ?? '') === '--files') {
            echo implode("\n", PluginPackage::files()) . "\n";
        } else {
            $files = PluginPackage::validate($argv[1] ?? __DIR__ . '/../dist/assetmanagement-0.4.11-fog171-172.tar.gz');
            echo 'Valid assetmanagement 0.4.11 package: ' . count($files) . " regular files.\n";
        }
    } catch (Throwable $error) {
        fwrite(STDERR, 'Package validation failed: ' . $error->getMessage() . "\n");
        exit(1);
    }
}
