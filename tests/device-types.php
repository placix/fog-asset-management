<?php
declare(strict_types=1);

namespace FOG\Base { class FOGBase { public static $DB; public static $FOGUser; } }
namespace FOG\Auth {
    class Authorization {
        public static $allowed = true;
        public static $checked = [];
        public static function can($permission) { self::$checked[] = $permission; return self::$allowed; }
    }
}
namespace FOG\Router {
    class HTTPResponseCodes {
        public static function breakHead($status, $body) { throw new \AssetApiResponse($status, $body); }
    }
}
namespace {
    ob_start(); // Keep CLI output buffered while exercising production header calls.
    require __DIR__ . '/bootstrap.php';
    use FOG\Plugins\AssetManagement\Util\DeviceTypeCatalog;
    use FOG\Plugins\AssetManagement\Util\DeviceTypeRoutes;
    use FOG\Auth\Authorization;

    final class AssetApiResponse extends \RuntimeException {
        public $status; public $body;
        public function __construct($status, $body) { parent::__construct('Captured response'); $this->status = $status; $this->body = $body; }
    }
    function request(): AssetApiResponse {
        try { DeviceTypeRoutes::deviceTypes(); } catch (AssetApiResponse $response) { return $response; }
        throw new \RuntimeException('Response not emitted.');
    }
    $db = new \PDO('sqlite::memory:');
    $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $db->exec('CREATE TABLE assetType (atCode TEXT PRIMARY KEY, atAlias TEXT, atDescription TEXT)');
    $db->exec('CREATE TABLE inventory (iOtherTag1 TEXT)');
    $db->exec("INSERT INTO inventory VALUES ('INVENTORY_ONLY')");
    $insert = $db->prepare('INSERT INTO assetType VALUES (?, ?, ?)');
    foreach (['Q11', 'UNUSED', 'Gerät_一', 'A,B'] as $code) { $insert->execute([$code, 'PRIVATE_ALIAS', 'PRIVATE_DESCRIPTION']); }
    $before = $db->query('SELECT * FROM assetType ORDER BY atCode')->fetchAll(\PDO::FETCH_ASSOC);
    $changes = $db->query('SELECT total_changes()')->fetchColumn();
    $catalog = DeviceTypeCatalog::read($db);
    verify($catalog['protocol'] === 1 && $catalog['source'] === 'fogassetmanagement' && $catalog['recordsTotal'] === 4, 'catalog protocol and complete count');
    verify(array_column($catalog['data'], 'code') === ['A,B', 'Gerät_一', 'Q11', 'UNUSED'], 'configured types include unused codes; no inventory-derived list');
    verify(strpos(json_encode($catalog), 'PRIVATE_') === false && strpos(json_encode($catalog), 'INVENTORY_ONLY') === false, 'only code metadata is exposed');
    verify($db->query('SELECT total_changes()')->fetchColumn() === $changes && $db->query('SELECT * FROM assetType ORDER BY atCode')->fetchAll(\PDO::FETCH_ASSOC) === $before, 'read performs no writes or catalog changes');
    $connector = new class($db) { public $links = 0; private $db; public function __construct($db) { $this->db = $db; } public function link() { $this->links++; return $this->db; } };
    \FOG\Base\FOGBase::$DB = $connector;
    \FOG\Base\FOGBase::$FOGUser = null;
    $response = request();
    verify($response->status === 401 && $connector->links === 0, 'anonymous request refused before database access');
    \FOG\Base\FOGBase::$FOGUser = new class { public function isValid() { return true; } };
    Authorization::$allowed = false;
    $response = request();
    verify($response->status === 403 && $connector->links === 0 && Authorization::$checked === ['fogassetmanagement.view'], 'exact view permission required before database access');
    Authorization::$allowed = true;
    $response = request();
    verify($response->status === 200 && json_decode($response->body, true, 16, JSON_THROW_ON_ERROR) === $catalog, 'actual handler emits the complete read-only catalog contract');
    verify($db->query('SELECT total_changes()')->fetchColumn() === $changes, 'authorized handler does not write');
    $empty = new \PDO('sqlite::memory:');
    $empty->exec('CREATE TABLE assetType (atCode TEXT)');
    verify(DeviceTypeCatalog::read($empty)['data'] === [], 'empty configured catalog is a successful empty response');
    $empty->exec("INSERT INTO assetType VALUES ('bad' || char(10) || 'code')");
    fails(static function () use ($empty) { DeviceTypeCatalog::read($empty); }, 'malformed code fails rather than inventing a type');
    $empty->exec('DELETE FROM assetType');
    $empty->beginTransaction();
    $statement = $empty->prepare('INSERT INTO assetType VALUES (?)');
    for ($i = 0; $i <= 2000; $i++) { $statement->execute(['T' . $i]); }
    $empty->commit();
    fails(static function () use ($empty) { DeviceTypeCatalog::read($empty); }, 'oversized catalog is refused rather than truncated');
    \FOG\Base\FOGBase::$DB = new class { public function link() { throw new \RuntimeException('PRIVATE_SQL_OR_CREDENTIAL'); } };
    $response = request();
    verify($response->status === 500 && strpos($response->body, 'PRIVATE_') === false, 'database errors return fixed safe error without secrets');
    ob_end_flush();
}
