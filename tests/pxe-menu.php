<?php
// Real pinned FOG menu, Route, models and hook dispatch; synthetic query results, no server/task execution.
$web = $argv[1] ?? '';
if (!is_file($web . '/../../tests/lib/fog-test-harness.php')) { exit("Supply the pinned FOG packages/web path.\n"); }
require __DIR__ . '/bootstrap.php';
define('FOG_PLUGIN_DIR', dirname(__DIR__));
require $web . '/../../tests/lib/fog-test-harness.php';
FogTestHarness::boot('asset-pxe');

use FOG\Plugins\AssetManagement\Util\PxeImageMenu;

class PxeRows extends FogFakePdo
{
    public $images = [];
    public $inventory = [];
    public $registry;
    public function query($sql) { return $this->registry->query($sql); }
    public function prepare($sql)
    {
        $this->log[] = $sql;
        $source = strpos($sql, '`inventory`') !== false ? $this->inventory : $this->images;
        if (preg_match('/^\s*SELECT\s+COUNT/i', $sql)) { return new FogFakeStatement([[0 => count($source), 'cnt' => count($source)]]); }
        $rows = [];
        foreach ($source as $values) {
            $row = ['hostID' => $values['iHostID'] ?? 0];
            foreach (self::selectedColumns($sql) as $column) {
                $row[$column] = $values[$column] ?? '';
            }
            $rows[] = $row;
        }
        return new FogFakeStatement($rows);
    }
}
class PxeDb extends FogFakeDb
{
    public $registry;
    public function link() { return $this->pdo; }
}
class PxeHost extends \FOG\Items\Host
{
    public $registered = true;
    public $assigned;
    public function __construct() { }
    public function isValid() { return $this->registered; }
    public function get($key = '') { return $key === 'id' ? 71 : ($key === 'pending' ? 0 : null); }
    public function getImage() { return $this->assigned; }
    public function save() { throw new RuntimeException('Filter attempted a Host save.'); }
    public function set($key, $value) { throw new RuntimeException('Filter attempted a Host change.'); }
}
$db = new PxeDb();
$db->pdo = new PxeRows();
$db->pdo->registry = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->pdo->registry->exec("CREATE TABLE assetType (atCode TEXT); INSERT INTO assetType VALUES ('Q11'),('Q12')");
FogTestHarness::setStatic('FOGBase', 'DB', $db);
FogTestHarness::setStatic('DatabaseManager', 'DB', $db);
$names = ['Q11_Windows_Pro_x64_DEU', 'Q11_Windows_Pro_x64_ENG', 'Q11_Windows_Pro_x64_SPECIAL',
    'Q12_Windows_Pro_x64_DEU', 'Q110_Windows_Pro_x64_DEU', 'XQ11_Windows_Pro_x64_DEU'];
foreach ($names as $n => $name) {
    $db->pdo->images[] = ['imageID' => $n + 1, 'imageName' => $name, 'imagePath' => 'path' . ($n + 1), 'imageEnabled' => 1];
}
$db->pdo->inventory = [['iID' => 92, 'iHostID' => 71, 'iOtherTag' => 'Q12', 'iOtherTag1' => ' Q11 ']];
$host = new PxeHost();
$host->assigned = (new \FOG\Items\Image())->set('id', 4)->set('name', $names[3])->set('path', 'path4')->set('imageTypeID', 1)->set('osID', 9);
FogTestHarness::setStatic('FOGBase', 'Host', $host);
FogTestHarness::setStatic('FOGBase', '_settingsCache', [
    'FOG_IMAGE_LIST_MENU' => ['value' => '1', 'ts' => time()],
    PxeImageMenu::SETTING => ['value' => '0', 'ts' => time()],
]);
$menu = (new ReflectionClass(\FOG\Boot\IpxeBootMenu::class))->newInstanceWithoutConstructor();
foreach (['_timeout' => 3000, '_booturl' => 'http://fixture.invalid/fog/service'] as $key => $value) {
    $property = new ReflectionProperty($menu, $key); $property->setAccessible(true); $property->setValue($menu, $value);
}
$native = null;
$property = new ReflectionProperty(\FOG\Base\FOGBase::class, 'HookManager'); $property->setAccessible(true);
$hooks = $property->getValue();
$hooks->register('IPXE_EDIT', static function ($args) use (&$native) { $native = $args['ipxe']; });
ob_start(); $menu->printImageList(); $nativeOutput = ob_get_clean();
verify(isset($native['ImageListing'], $native['pathofimage' . $names[0]]), 'real FOG ImageListing and keyed path branches captured');
verify(strpos($nativeOutput, 'choose --default path4 --timeout 3000') !== false, 'native assigned image timeout reproduced');
$images = [];
foreach ($db->pdo->images as $row) { $images[] = ['id' => $row['imageID'], 'name' => $row['imageName'], 'enabled' => 1]; }
$images[] = ['id' => 9, 'name' => 'Q11_disabled', 'enabled' => 0];
$selection = PxeImageMenu::select($images, true, ' Q11 ', ['Q11', 'Q12']);
verify(array_column($selection['images'], 'id') === [1, 2, 3], 'exact delimited prefix includes all variants, excludes Q110 and XQ11 and disabled images');
foreach ([[true, null, ['Q11']], [true, '', ['Q11']], [true, 'UNKNOWN', ['Q11']],
    [true, 'P99', ['P99']], [false, 'Q11', ['Q11']]] as $case) {
    $fallback = PxeImageMenu::select($images, $case[0], $case[1], $case[2]);
    verify(count($fallback['images']) === 6 && $fallback['message'] !== '', 'missing/empty/unknown/no-match/unregistered fallback keeps enabled images with a reason');
}
$filtered = PxeImageMenu::render($native, $selection);
$text = implode("\n", array_merge(...array_values($filtered)));
verify(strpos($text, '--timeout') === false && strpos($text, '--default') === false, 'no assigned-image default or timeout');
verify(substr_count($text, 'set imageID ') === 3 && strpos($text, 'set imageID 4') === false, 'excluded image targets and labels removed consistently');
verify($filtered['returnmenu'] === $native['returnmenu'] && $filtered['bootmefunc'] === $native['bootmefunc'], 'native return and boot chain retained exactly');
foreach ([1, 2, 3] as $id) {
    verify(in_array('item assetimage' . $id . ' ' . $names[$id - 1] . ' (' . $id . ')', $filtered['ImageListing'], true)
        && $filtered['assetimage' . $id][0] === ':assetimage' . $id
        && end($filtered['assetimage' . $id]) === 'goto bootme', 'selectable item has matching numeric label, native image ID and terminal boot jump');
}
verify(end($filtered['ImageListing']) === 'choose target && goto ${target} || goto MENU', 'cancel or choose failure cannot fall through to deployment');
$bad = PxeImageMenu::select([['id' => 8, 'enabled' => 1, 'name' => "Q11_\nchain evil; \${password} && boot"]], true, 'Q11', ['Q11']);
$safe = PxeImageMenu::render($native, $bad);
verify(strpos(implode("\n", $safe['ImageListing']), '${password}') === false
    && count($safe['ImageListing']) === 6 && isset($safe['assetimage8']), 'hostile image name remains inert display text and numeric branch');
verify(PxeImageMenu::select($images, true, "Q11\nboot", ['Q11'])['message'] !== '', 'hostile inventory does not match or enter a command');
$emergency = PxeImageMenu::fallback($native);
verify(count($emergency['ImageListing']) === 12 && strpos(implode("\n", $emergency['ImageListing']), '--timeout') === false, 'lookup-error fallback retains all enabled native entries and manual selection');
$hook = (new ReflectionClass(\FOG\Plugins\AssetManagement\Hooks\DeviceTypeImages::class))->newInstanceWithoutConstructor();
$run = static function (bool $enabled = true, bool $allImages = true) use ($hook, $menu, &$native) {
    FogTestHarness::setStatic('FOGBase', '_settingsCache', [
        'FOG_IMAGE_LIST_MENU' => ['value' => $allImages ? '1' : '0', 'ts' => time()],
        PxeImageMenu::SETTING => ['value' => $enabled ? '1' : '0', 'ts' => time()],
    ]);
    ob_start(); $menu->printImageList(); ob_end_clean();
    $send = $native;
    $before = $send;
    $hostProperty = new ReflectionProperty(\FOG\Base\FOGBase::class, 'Host'); $hostProperty->setAccessible(true);
    $hook->images(['ipxe' => &$send, 'Host' => $hostProperty->getValue()]);
    return [$send, $before];
};
[$hooked, $before] = $run();
verify(isset($hooked['assetimage1'], $hooked['assetimage2'], $hooked['assetimage3'])
    && !isset($hooked['assetimage4']), 'production hook uses real Route Inventory.other2 for the resolved Host ID and registry');
verify($host->assigned->get('id') === 4 && $db->pdo->inventory[0]['iOtherTag'] === 'Q12'
    && $db->pdo->inventory[0]['iOtherTag1'] === ' Q11 ', 'filter preserves persistent assignment and both native tags');
verify((bool)preg_match('/WHERE\s+`iHostID`\s*=\s*\x2771\x27/', implode("\n", $db->pdo->log)),
    'native Inventory query is bound to resolved FOG Host ID 71');
$nativeSubset = $before;
unset($nativeSubset['pathofimage' . $names[1]]);
$nativeSubset['ImageListing'] = array_values(array_filter($nativeSubset['ImageListing'], static function ($line) {
    return strpos($line, 'item path2 ') !== 0;
}));
$scoped = $nativeSubset;
$hook->images(['ipxe' => &$scoped, 'Host' => $host]);
verify(isset($scoped['assetimage1'], $scoped['assetimage3']) && !isset($scoped['assetimage2']),
    'filtered menu is limited to the authorized image branches supplied by native FOG');
$changed = [];
foreach ($nativeSubset as $key => $lines) {
    $changed[strpos($key, 'pathofimage') === 0 ? 'futureImage' . substr($key, 11) : $key] = $lines;
}
$expected = $changed;
foreach ($expected['ImageListing'] as &$line) {
    if (strpos($line, 'choose ') === 0) { $line = 'choose target && goto ${target} || goto MENU'; }
}
unset($line);
array_splice($expected['ImageListing'], 3, 0,
    ['item --gap -- Device type filter unavailable - showing the native enabled image list.']);
$hook->images(['ipxe' => &$changed, 'Host' => $host]);
verify($changed === $expected, 'unknown native branch keys preserve the scoped branches and require manual selection');
$noListing = $nativeSubset;
unset($noListing['ImageListing']);
$unchanged = $noListing;
$hook->images(['ipxe' => &$noListing, 'Host' => $host]);
verify($noListing === $unchanged, 'a missing list marker leaves the hook batch alone');
$scopedFallback = PxeImageMenu::fallback($nativeSubset);
verify(!isset($scopedFallback['assetimage2']) && isset($scopedFallback['assetimage4']),
    'fallback retains only the original authorized image choices');
foreach ([[false, true], [true, false]] as $flags) {
    [$actual, $original] = $run($flags[0], $flags[1]);
    verify($actual === $original, 'disabled feature or disabled FOG_IMAGE_LIST_MENU preserves native output byte for byte');
}
foreach ([[], [['iID' => 92, 'iHostID' => 71, 'iOtherTag' => 'Q11', 'iOtherTag1' => '']],
    [['iID' => 92, 'iHostID' => 71, 'iOtherTag1' => 'UNKNOWN']],
    [['iID' => 92, 'iHostID' => 71, 'iOtherTag1' => 'P99']]] as $inventory) {
    $db->pdo->inventory = $inventory;
    [$actual] = $run();
    verify(isset($actual['assetimage6']) && strpos(implode("\n", $actual['ImageListing']), '--timeout') === false,
        'production hook fallback retains all enabled images and requires manual selection');
}
$host->registered = false;
[$actual] = $run();
verify(isset($actual['assetimage6']) && strpos(implode("\n", $actual['ImageListing']), 'not registered') !== false,
    'unregistered host keeps all enabled images with informational message');
$other = ['multijoin' => [':session', 'echo Fixture multicast']]; $copy = $other;
$hook->images(['ipxe' => &$other, 'Host' => $host]);
verify($other === $copy, 'multicast and non-image-list hook batches remain byte identical');
$host->registered = true;
$db->pdo->inventory = [['iID' => 92, 'iHostID' => 71, 'iOtherTag' => 'Q12', 'iOtherTag1' => 'Q11']];
$hooks->register('IPXE_EDIT', [$hook, 'images']);
ob_start(); $menu->printImageList(); $output = ob_get_clean();
verify(substr_count($output, 'set imageID ') === 3 && strpos($output, 'item assetimage1 ') !== false
    && strpos($output, 'item assetimage4 ') === false && strpos($output, '--timeout') === false,
    'registered production hook transforms the actual native printable iPXE batch');
$db->pdo->inventory[] = ['iID' => 93, 'iHostID' => 71, 'iOtherTag1' => 'Q12'];
ob_start(); $menu->printImageList(); $output = ob_get_clean();
verify(substr_count($output, 'set imageID ') === 6 && strpos($output, 'missing or ambiguous') !== false,
    'duplicate Inventory falls back rather than choosing an arbitrary device type');
$db->pdo->registry->exec('DROP TABLE assetType');
ob_start(); $menu->printImageList(); $output = ob_get_clean();
verify(substr_count($output, 'set imageID ') === 6 && strpos($output, 'filter unavailable') !== false
    && strpos($output, '--timeout') === false, 'production lookup exception renders a safe all-enabled manual fallback');
foreach (array_merge($db->log, $db->pdo->log) as $sql) {
    if (preg_match('/^\s*(UPDATE|INSERT|DELETE|REPLACE).*\b(hosts|inventory|tasks)\b/is', $sql)) { throw new RuntimeException('Menu issued a data write.'); }
}
verify(true, 'real menu/hook query log contains no Host, Inventory or task writes');
echo "Pinned native menu and pure selection fixtures passed; no PXE boot or deployment performed.\n";
