<?php
// Test-only SQL adaptation. Native Schema::applyUpdates skips duplicate column error 1060.
function assetTestSchemaStep(PDO $db, string $sql): void
{
    $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        $sql = str_replace('INTEGER AUTO_INCREMENT PRIMARY KEY', 'INTEGER PRIMARY KEY AUTOINCREMENT', preg_replace('/ ENGINE=InnoDB.*$/s', '', $sql));
    }
    try { $db->exec($sql); }
    catch (PDOException $error) {
        $capacityStep = preg_match('/^ALTER TABLE assetType ADD COLUMN atExpected(?:RamGiB|DiskGB) /D', $sql);
        if ($capacityStep && (($driver === 'mysql' && ($error->errorInfo[1] ?? null) === 1060)
            || ($driver === 'sqlite' && strpos($error->getMessage(),'duplicate column name: atExpected') !== false))) { return; }
        throw $error;
    }
}
