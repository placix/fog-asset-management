<?php
declare(strict_types=1);
namespace FOG\Plugins\AssetManagement\Util;

/** Presentation assistance only. Never authorizes or creates a deployment. */
final class PxeImageMenu
{
    public const SETTING = 'FOG_ASSET_PXE_DEVICE_TYPE_FILTER';

    public static function select(array $images, bool $registered, ?string $type, array $known): array
    {
        $enabled = array_values(array_filter($images, static function ($image) {
            return (string)$image['enabled'] === '1';
        }));
        $reason = '';
        if (!$registered) { $reason = 'Host is not registered'; }
        elseif ($type === null) { $reason = 'Inventory is missing or ambiguous'; }
        elseif (trim($type) === '') { $reason = 'Other Tag 2 is empty'; }
        elseif (!in_array(trim($type), $known, true)) { $reason = 'Device type is not recognized'; }
        else {
            $prefix = trim($type) . '_';
            $matches = array_values(array_filter($enabled, static function ($image) use ($prefix) {
                return strncmp($image['name'], $prefix, strlen($prefix)) === 0;
            }));
            if ($matches) { return ['images' => $matches, 'message' => '']; }
            $reason = 'No enabled images match the device type';
        }
        return ['images' => $enabled, 'message' => $reason . ' - showing all enabled images.'];
    }

    /** No database strings can become labels, variables or iPXE commands. */
    private static function caption(string $name): string
    {
        $name = preg_replace('/[^A-Za-z0-9 _.():+\/-]/', ' ', substr($name, 0, 255));
        return trim(preg_replace('/ +/', ' ', $name)) ?: 'Image';
    }

    /** Reuse RC-17's connection/authentication parameters, replacing only menu and image branches. */
    public static function render(array $send, array $selection): array
    {
        $tail = null;
        foreach ($send as $key => $lines) {
            if (strpos((string)$key, 'pathofimage') === 0 && is_array($lines)
                && preg_match('/^set imageID [0-9]+$/D', $lines[1] ?? '')) {
                $tail = array_slice($lines, 2);
                break;
            }
        }
        if ($tail === null || !isset($send['returnmenu'], $send['bootmefunc'])) {
            throw new \RuntimeException('Unsupported native image menu structure.');
        }
        $listing = ['goto MENU', ':MENU', 'menu Deploy Image - select an image'];
        if ($selection['message'] !== '') { $listing[] = 'item --gap -- ' . $selection['message']; }
        $branches = [];
        foreach ($selection['images'] as $image) {
            $id = filter_var($image['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false || isset($branches['assetimage' . $id])) {
                throw new \RuntimeException('Invalid or duplicate native image identifier.');
            }
            $label = 'assetimage' . $id;
            $listing[] = 'item ' . $label . ' ' . self::caption($image['name']) . ' (' . $id . ')';
            // A final jump prevents fall-through on machines with all eight NICs present.
            $branches[$label] = array_merge([':' . $label, 'set imageID ' . $id], $tail, ['goto bootme']);
        }
        $listing[] = 'item return Return to menu';
        // Cancellation/failure redisplays the menu; it must never fall through into an image branch.
        $listing[] = 'choose target && goto ${target} || goto MENU';
        $result = [];
        foreach ($send as $key => $lines) {
            if ($key === 'ImageListing') {
                $result[$key] = $listing;
                foreach ($branches as $label => $branch) { $result[$label] = $branch; }
            } elseif (strpos((string)$key, 'pathofimage') !== 0) { $result[$key] = $lines; }
        }
        return $result;
    }

    /** Use the available image branches emitted by FOG after its own visibility checks. */
    public static function nativeImages(array $send): array
    {
        $images = [];
        $prefix = 'pathofimage';
        foreach ($send as $key => $lines) {
            if (strpos((string)$key, $prefix) === 0 && is_array($lines)
                && is_string($lines[1] ?? null) && preg_match('/^set imageID ([1-9][0-9]*)$/D', $lines[1], $match)) {
                $images[] = ['id' => $match[1], 'name' => substr($key, strlen($prefix)), 'enabled' => 1];
            }
        }
        return $images;
    }

    /** Emergency fallback reuses the native choices with inert captions and manual selection. */
    public static function fallback(array $send): array
    {
        $images = self::nativeImages($send);
        return self::render($send, ['images' => $images,
            'message' => 'Device type filter unavailable - showing all enabled images.']);
    }
}
