<?php
declare(strict_types=1);
namespace FOG\Plugins\AssetManagement\Util;

/** All browser access must provide the server-derived host scope. No request SQL is accepted. */
final class Repository
{
    private $db;
    private $scope;
    private $where;
    private $actor;
    private $diagnostic;

    public function __construct(\PDO $db, callable $scope, string $scopeWhere, string $actor, ?callable $diagnostic = null)
    {
        $this->db = $db;
        $this->scope = $scope;
        $this->where = $scopeWhere;
        $this->actor = Catalog::text($actor, 64);
        $this->diagnostic = $diagnostic;
    }

    private function diagnostic(string $event, array $detail = []): void
    {
        // Diagnostic sinks must never change transaction success or rollback.
        if ($this->diagnostic) {
            try { ($this->diagnostic)($event, $detail); } catch (\Throwable $ignored) { }
        }
    }

    private function query(string $sql, array $values = []): \PDOStatement
    {
        try {
            $statement = $this->db->prepare($sql);
            if (!$statement || !$statement->execute($values)) {
                $info = $statement ? $statement->errorInfo() : $this->db->errorInfo();
                $this->diagnostic('database.failed', ['sqlstate' => preg_match('/^[A-Z0-9]{5}$/D', (string)$info[0]) ? $info[0] : 'unknown']);
                throw new \RuntimeException('Asset database operation failed.');
            }
        } catch (\PDOException $error) {
            $state = (string)$error->getCode();
            $this->diagnostic('database.failed', ['sqlstate' => preg_match('/^[A-Z0-9]{5}$/D', $state) ? $state : 'unknown']);
            throw $error;
        }
        $this->diagnostic('database.statement', ['operation' => strtok($sql, ' '), 'rows' => $statement->rowCount()]);
        return $statement;
    }

    private function transaction(callable $work)
    {
        if (!$this->db->beginTransaction()) {
            throw new \RuntimeException('Unable to start asset transaction.');
        }
        try {
            $this->diagnostic('transaction.started', ['driver' => $this->db->getAttribute(\PDO::ATTR_DRIVER_NAME)]);
            // Serializes plugin catalog, task and tag changes on a single durable row.
            $this->query('UPDATE assetState SET asRevision = asRevision WHERE asID = 1');
            if ($this->query('SELECT asID FROM assetState WHERE asID = 1')->fetchColumn() === false) {
                throw new \RuntimeException('Asset state is missing; complete plugin installation.');
            }
            $result = $work();
            if (!$this->db->commit()) {
                throw new \RuntimeException('Unable to commit asset transaction.');
            }
            $this->diagnostic('transaction.committed');
            return $result;
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
                $this->diagnostic('transaction.rolled_back');
            }
            throw $error;
        }
    }

    private function audit(string $action, array $detail): void
    {
        $this->query('INSERT INTO assetAudit (aaTime, aaActor, aaAction, aaDetail) VALUES (?, ?, ?, ?)',
            [gmdate('Y-m-d H:i:s'), $this->actor, $action, json_encode($detail, JSON_THROW_ON_ERROR)]);
    }

    public function catalog(): array
    {
        $catalog = ['version' => 1, 'manufacturers' => [], 'types' => [], 'rules' => []];
        foreach ($this->query('SELECT * FROM assetManufacturer ORDER BY amKey')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $catalog['manufacturers'][] = ['id' => $row['amKey'], 'names' => json_decode($row['amNames'], true, 32, JSON_THROW_ON_ERROR)];
        }
        foreach ($this->query('SELECT * FROM assetType ORDER BY atCode')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!array_key_exists('atExpectedRamGiB',$row) || !array_key_exists('atExpectedDiskGB',$row)) {
                throw new \RuntimeException('Complete the Asset Management schema update to step 9 before using the catalog.');
            }
            $catalog['types'][] = ['code' => $row['atCode'], 'alias' => $row['atAlias'], 'description' => $row['atDescription'],
                'expectedRamGiB'=>Catalog::capacity($row['atExpectedRamGiB'], 'Expected RAM'),
                'expectedDiskGB'=>Catalog::capacity($row['atExpectedDiskGB'], 'Expected Disk Capacity')];
        }
        foreach ($this->query('SELECT * FROM assetRule ORDER BY arID')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $catalog['rules'][] = ['manufacturer' => $row['arManufacturer'], 'source' => $row['arSource'],
                'mode' => $row['arMode'], 'pattern' => $row['arPattern'], 'type' => $row['arType']];
        }
        return $catalog;
    }

    public function revision(): int
    {
        return (int)$this->query('SELECT asRevision FROM assetState WHERE asID = 1')->fetchColumn();
    }

    public function pxeFilterEnabled(): bool
    {
        return (string)$this->query('SELECT settingValue FROM globalSettings WHERE settingKey = ?',
            [PxeImageMenu::SETTING])->fetchColumn() === '1';
    }

    public function savePxeFilter(int $revision, bool $enabled): void
    {
        $this->transaction(function () use ($revision, $enabled) {
            if ($revision !== $this->revision()) { throw new \RuntimeException('Configuration changed. Reload before saving.'); }
            $old = $this->query('SELECT settingValue FROM globalSettings WHERE settingKey = ?',
                [PxeImageMenu::SETTING])->fetchColumn();
            if ($old === false) { throw new \RuntimeException('Complete the plugin settings migration before saving.'); }
            $value = $enabled ? '1' : '0';
            if ((string)$old === $value) { return; }
            $this->query('UPDATE globalSettings SET settingValue = ? WHERE settingKey = ?', [ $value, PxeImageMenu::SETTING ]);
            $this->query('UPDATE assetState SET asRevision = asRevision + 1 WHERE asID = 1');
            $this->audit('pxe_filter', ['before' => (string)$old, 'after' => $value]);
        });
    }

    /** Scoped, aggregated discovery; does not copy or write host inventory. */
    public function discoveredModels(): array
    {
        $groups = $this->query('SELECT i.iSysman AS manufacturer, i.iSysproduct AS model,
            COUNT(DISTINCT h.hostID) AS hostCount FROM hosts h INNER JOIN inventory i ON i.iHostID = h.hostID
            WHERE (' . $this->where . ') AND NOT EXISTS (SELECT 1 FROM inventory d
                WHERE d.iHostID = i.iHostID AND d.iID <> i.iID)
            GROUP BY i.iSysman, i.iSysproduct ORDER BY i.iSysproduct, i.iSysman')->fetchAll(\PDO::FETCH_ASSOC);
        return ModelMappings::discover($groups, $this->catalog());
    }

    public function saveModels(int $revision, string $code, string $alias, array $selected,
        array $remove, array $manual, string $manufacturer, bool $review, array $convert = [], ?string $expectedPreview = null, ?string $description = null, array $capacities = []): void
    {
        if (count($selected) + count($remove) + count($manual) + count($convert) > 500) {
            throw new \InvalidArgumentException('Select at most 500 model changes per save.');
        }
        $wildcard = ModelMappings::needsPreview($manual, $convert);
        if ($wildcard && $expectedPreview === null) { throw new \InvalidArgumentException('Preview and confirm wildcard changes before saving.'); }
        $this->editCatalog($revision, function ($catalog) use ($code, $alias, $selected, $remove, $manual, $manufacturer, $review, $convert, $expectedPreview, $wildcard, $description, $capacities) {
            if ($wildcard) {
                $plan = ModelMappings::plan($catalog, $this->discoveredModels(), $code, $alias, $selected, $remove, $manual, $manufacturer, $review, $convert);
                $plan['catalog'] = self::modelTypeMetadata($plan['catalog'], $code, $description, $capacities);
                if ($plan['blocked'] || !hash_equals($expectedPreview, ModelMappings::digest($plan))) {
                    throw new \RuntimeException('Wildcard preview changed or contains conflicts. Preview again.');
                }
                return $plan['catalog'];
            }
            return self::modelTypeMetadata(ModelMappings::save($catalog, $this->discoveredModels(), $code, $alias,
                $selected, $remove, $manual, $manufacturer, $review, $convert), $code, $description, $capacities);
        });
    }

    public function previewModels(int $revision, string $code, string $alias, array $selected,
        array $remove, array $manual, string $manufacturer, bool $review, array $convert = [], ?string $description = null, array $capacities = []): array
    {
        if (count($selected) + count($remove) + count($manual) + count($convert) > 500) {
            throw new \InvalidArgumentException('Select at most 500 model changes per save.');
        }
        $snapshot = $this->configurationSnapshot();
        if ($snapshot['revision'] !== $revision) { throw new \RuntimeException('Mappings changed. Reload before editing.'); }
        $plan = ModelMappings::plan($snapshot['catalog'], $this->discoveredModels(), $code, $alias,
            $selected, $remove, $manual, $manufacturer, $review, $convert);
        $plan['catalog'] = self::modelTypeMetadata($plan['catalog'], $code, $description, $capacities);
        if ($this->revision() !== $revision) { throw new \RuntimeException('Mappings changed. Preview again.'); }
        return $plan;
    }

    /** Type metadata shares the mapping transaction and signed wildcard plan. Omitted fields are preserved. */
    private static function modelTypeMetadata(array $catalog, string $code, ?string $description, array $capacities): array
    {
        foreach ($capacities as $field=>$value) {
            if (!in_array($field,['expectedRamGiB','expectedDiskGB'],true)) { throw new \InvalidArgumentException('Unsupported capacity field.'); }
            $capacities[$field] = Catalog::capacity($value, $field === 'expectedRamGiB' ? 'Expected RAM' : 'Expected Disk Capacity');
        }
        if ($description !== null) {
            $description = Catalog::text($description, 4096, true);
        }
        foreach ($catalog['types'] as &$type) {
            if ($type['code'] === trim($code)) {
                $type = array_replace($type, $capacities);
                if ($description !== null) { $type['description'] = $description; }
            }
        } unset($type);
        return $catalog;
    }

    /** Edits are applied to the latest catalog under lock; stale browser forms are rejected. */
    public function editCatalog(int $revision, callable $edit): void
    {
        $this->transaction(function () use ($revision, $edit) {
            if ($revision !== $this->revision()) {
                throw new \RuntimeException('Mappings changed. Reload before editing.');
            }
            $catalog = $this->catalog();
            $before = $catalog;
            $catalog = $edit($catalog);
            $this->storeCatalog($before, $catalog);
        });
    }

    /** Shared validated writer; callers hold the singleton transaction lock. */
    private function storeCatalog(array $before, array $catalog, bool $removeMissingTypes = false, string $action = 'catalog', array $detail = []): void
    {
        Catalog::validate($catalog);
        if ($removeMissingTypes) {
            $keep = array_column($catalog['types'], 'code');
            foreach ($before['types'] as $type) {
                if (!in_array($type['code'], $keep, true)) {
                    $this->query('DELETE FROM assetType WHERE atCode = ?', [$type['code']]);
                }
            }
        }
        foreach ($catalog['types'] as $type) {
            $exists = $this->query('SELECT atID FROM assetType WHERE atCode = ?', [$type['code']])->fetchColumn();
            if ($exists) {
                $this->query('UPDATE assetType SET atAlias = ?, atDescription = ?, atExpectedRamGiB = ?, atExpectedDiskGB = ? WHERE atCode = ?',
                    [$type['alias'], $type['description'] ?? '', Catalog::capacity($type['expectedRamGiB'] ?? null), Catalog::capacity($type['expectedDiskGB'] ?? null), $type['code']]);
            } else {
                $this->query('INSERT INTO assetType (atCode, atAlias, atDescription, atExpectedRamGiB, atExpectedDiskGB) VALUES (?, ?, ?, ?, ?)',
                    [$type['code'], $type['alias'], $type['description'] ?? '', Catalog::capacity($type['expectedRamGiB'] ?? null), Catalog::capacity($type['expectedDiskGB'] ?? null)]);
            }
        }
        // Only explicit catalog edits replace mapping definitions; inventory is never copied.
        $this->query('DELETE FROM assetRule');
        $this->query('DELETE FROM assetManufacturer');
        foreach ($catalog['manufacturers'] as $manufacturer) {
            $this->query('INSERT INTO assetManufacturer (amKey, amNames) VALUES (?, ?)',
                [$manufacturer['id'], json_encode($manufacturer['names'], JSON_THROW_ON_ERROR)]);
        }
        foreach ($catalog['rules'] as $rule) {
            $this->query('INSERT INTO assetRule (arManufacturer, arSource, arMode, arPattern, arType) VALUES (?, ?, ?, ?, ?)',
                [$rule['manufacturer'], $rule['source'], $rule['mode'], $rule['pattern'], $rule['type']]);
        }
        $this->query('UPDATE assetState SET asRevision = asRevision + 1 WHERE asID = 1');
        $this->audit($action, ['before' => $before, 'after' => $catalog] + $detail);
    }

    /** No writes or lock updates during preview/export. Detect mixed concurrent reads. */
    public function configurationSnapshot(): array
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $revision = $this->revision();
            $catalog = $this->catalog();
            if ($revision === $this->revision()) { return ['revision' => $revision, 'catalog' => $catalog]; }
        }
        throw new \RuntimeException('Mappings changed while reading. Retry the configuration operation.');
    }

    public function importConfiguration(array $incoming, int $revision, string $mode, bool $overwrite, bool $confirmed): array
    {
        if (!$confirmed) { throw new \InvalidArgumentException('Explicit import confirmation is required.'); }
        return $this->transaction(function () use ($incoming, $revision, $mode, $overwrite) {
            if ($revision !== $this->revision()) { throw new \RuntimeException('Mappings changed. Preview the import again.'); }
            $before = $this->catalog();
            $plan = Configuration::plan($before, $incoming, $mode, $overwrite);
            if ($plan['blocked']) { throw new \InvalidArgumentException($plan['error'] ?: 'Review conflicting definitions before importing.'); }
            $changed = Configuration::canonical($before) !== Configuration::canonical($plan['target']);
            if ($changed) { $this->storeCatalog($before, $plan['target'], $mode === 'restore', 'configuration_import', ['mode' => $mode, 'overwrite' => $overwrite]); }
            return ['changed' => $changed, 'counts' => $plan['counts']];
        });
    }

    public function rows(string $search = '', string $type = '', string $sort = 'hostName', int $page = 0, string $searchBy = 'all'): array
    {
        $columns = ['hostName' => 'h.hostName', 'assetNumber' => 'i.iOtherTag', 'deviceType' => 'i.iOtherTag1'];
        if (!isset($columns[$sort]) || $page < 0 || $page > 1000000 || !in_array($searchBy, ['all', 'asset', 'hostname'], true)) {
            throw new \InvalidArgumentException('Invalid pagination, sorting or search mode.');
        }
        Catalog::text($search, 255, true);
        Catalog::inventoryTag($type);
        $searchSql = $searchBy === 'asset' ? 'i.iOtherTag = ?'
            : ($searchBy === 'hostname' ? 'h.hostName LIKE ?' : '(i.iOtherTag = ? OR h.hostName LIKE ?)');
        $values = [$search];
        if ($searchBy !== 'hostname') { $values[] = $search; }
        if ($searchBy !== 'asset') { $values[] = '%' . $search . '%'; }
        return $this->query($this->select() . ' WHERE (' . $this->where . ')
            AND (? = \'\' OR ' . $searchSql . ')
            AND (? = \'\' OR i.iOtherTag1 = ?)
            ORDER BY ' . $columns[$sort] . ', i.iID LIMIT 100 OFFSET ' . ($page * 100),
            array_merge($values, [$type, $type]))->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** Native DataTables projection: scoped counts and bounded rows, one representative per host. */
    public function table(array $input): array
    {
        // Normalize even direct callers through the same boundary, never accept SQL fragments.
        $r = TableRequest::parse(['draw' => $input['draw'] ?? 0, 'start' => $input['start'] ?? 0,
            'length' => $input['length'] ?? 25, 'search' => ['value' => $input['value'] ?? ''],
            'searchBy' => $input['mode'] ?? 'asset', 'type' => $input['type'] ?? '',
            'order' => [['column' => array_search($input['sort'] ?? 'hostName', TableRequest::COLUMNS, true),
                'dir' => $input['direction'] ?? 'asc']]]);
        $search = $r['value']; $type = $r['type']; $values = []; $criteria = [];
        if ($search !== '') {
            if ($r['mode'] === 'asset') { $criteria[] = 's.iOtherTag = ?'; $values[] = $search; }
            elseif ($r['mode'] === 'hostname') { $criteria[] = 'h.hostName LIKE ?'; $values[] = '%' . $search . '%'; }
            else { $criteria[] = '(s.iOtherTag = ? OR h.hostName LIKE ?)'; $values[] = $search; $values[] = '%' . $search . '%'; }
        }
        if ($type !== '') { $criteria[] = 's.iOtherTag1 = ?'; $values[] = $type; }
        $from = ' FROM hosts h LEFT JOIN inventory i ON i.iID = (SELECT MIN(s.iID) FROM inventory s
            WHERE s.iHostID = h.hostID' . ($criteria ? ' AND ' . implode(' AND ', $criteria) : '') . ')';
        $where = ' WHERE (' . $this->where . ')';
        if ($search !== '' || $type !== '') {
            $where .= ' AND (i.iID IS NOT NULL';
            if ($type === '' && $search !== '' && $r['mode'] !== 'asset') {
                $where .= ' OR h.hostName LIKE ?'; $values[] = '%' . $search . '%';
            }
            $where .= ')';
        }
        $total = (int)$this->query('SELECT COUNT(*) FROM hosts h WHERE (' . $this->where . ')')->fetchColumn();
        $filtered = (int)$this->query('SELECT COUNT(*)' . $from . $where, $values)->fetchColumn();
        $sorts = ['hostName'=>'h.hostName','assetNumber'=>'i.iOtherTag','deviceType'=>'i.iOtherTag1',
            'sysman'=>'i.iSysman','sysproduct'=>'i.iSysproduct','serial'=>'i.iSysserial'];
        $rows = $this->query('SELECT i.iID AS inventoryID, h.hostID, h.hostName, i.iOtherTag AS assetNumber,
            i.iOtherTag1 AS deviceType, i.iSysman AS sysman, i.iSysproduct AS sysproduct,
            i.iSysversion AS sysversion, i.iMbproductname AS mbproductname, i.iSysserial AS serial,
            (SELECT COUNT(*) FROM inventory d WHERE d.iHostID = h.hostID) AS inventoryCount'
            . $from . $where . ' ORDER BY ' . $sorts[$r['sort']] . ' ' . strtoupper($r['direction'])
            . ', h.hostID ASC LIMIT ' . $r['length'] . ' OFFSET ' . $r['start'], $values)->fetchAll(\PDO::FETCH_ASSOC);
        $lookup = $search !== '' && $r['mode'] === 'asset' ? $this->assetLookup($search) : null;
        return ['draw'=>$r['draw'], 'recordsTotal'=>$total, 'recordsFiltered'=>$filtered, 'data'=>$rows, 'lookup'=>$lookup];
    }

    public function tagRow(int $hostID): array
    {
        if ($hostID < 1 || !($this->scope)($hostID)) { throw new \RuntimeException('Host unavailable or outside your scope.'); }
        $rows = $this->query($this->select() . ' WHERE (' . $this->where . ') AND h.hostID = ?', [$hostID])->fetchAll(\PDO::FETCH_ASSOC);
        if (count($rows) !== 1) { throw new \RuntimeException('Host requires exactly one inventory record.'); }
        return $rows[0];
    }

    /** Exact lookup counts before UI filtering/pagination; never discloses out-of-scope hosts. */
    public function assetLookup(string $asset): array
    {
        Catalog::text($asset, 255);
        $row = $this->query('SELECT COUNT(DISTINCT h.hostID) AS hosts, COUNT(*) AS records,
            MAX(CASE WHEN EXISTS (SELECT 1 FROM inventory d WHERE d.iHostID = i.iHostID AND d.iID <> i.iID)
                THEN 1 ELSE 0 END) AS inconsistent
            FROM hosts h INNER JOIN inventory i ON i.iHostID = h.hostID
            WHERE (' . $this->where . ') AND i.iOtherTag = ?', [$asset])->fetch(\PDO::FETCH_ASSOC);
        return ['hosts' => (int)$row['hosts'], 'records' => (int)$row['records'], 'inconsistent' => (bool)$row['inconsistent']];
    }

    private function select(): string
    {
        return 'SELECT i.iID AS inventoryID, h.hostID, h.hostName, i.iOtherTag AS assetNumber,
            i.iOtherTag1 AS deviceType, i.iSysman AS sysman, i.iSysproduct AS sysproduct,
            i.iSysversion AS sysversion, i.iMbproductname AS mbproductname, i.iSysserial AS serial
            FROM hosts h INNER JOIN inventory i ON i.iHostID = h.hostID';
    }

    private function host(int $hostID): array
    {
        if ($hostID < 1 || !($this->scope)($hostID)) {
            throw new \RuntimeException('Host unavailable or outside your scope.');
        }
        $lock = $this->db->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $rows = $this->query($this->select() . ' WHERE h.hostID = ?' . $lock, [$hostID])->fetchAll(\PDO::FETCH_ASSOC);
        if (count($rows) !== 1) {
            throw new \RuntimeException('Host requires exactly one inventory record.');
        }
        return $rows[0];
    }

    public function preview(array $rows): array
    {
        $matcher = new ModelMatcher($this->catalog());
        $preview = [];
        foreach ($rows as $row) {
            $preview[] = ['hostID' => (int)$row['hostID'], 'name' => $row['hostName'],
                'fingerprint' => Assignment::fingerprint($row), 'proposal' => Assignment::propose($row, $matcher)];
        }
        return $preview;
    }

    public function apply(array $preview, int $revision, bool $overwrite = false): int
    {
        return $this->transaction(function () use ($preview, $revision, $overwrite) {
            if ($revision !== $this->revision()) {
                throw new \RuntimeException('Mappings changed. Preview again.');
            }
            $matcher = new ModelMatcher($this->catalog());
            $count = 0;
            foreach ($preview as $item) {
                $row = $this->host($item['hostID']);
                if (!hash_equals($item['fingerprint'], Assignment::fingerprint($row))) {
                    throw new \RuntimeException('Inventory changed. Preview again.');
                }
                $count += $this->assign($row, $matcher, $overwrite);
            }
            return $count;
        });
    }

    /** Shared policy for manually previewed and automatic, freshly locked inventory. */
    private function assign(array $row, ModelMatcher $matcher, bool $overwrite): int
    {
        $proposal = Assignment::propose($row, $matcher);
        if (!$proposal['change'] || ($proposal['protected'] && !$overwrite)) {
            return 0;
        }
        $target = Catalog::inventoryTag($proposal['target']);
        $this->query('UPDATE inventory SET iOtherTag1 = ? WHERE iID = ?', [$target, $row['inventoryID']]);
        $this->verifyTags((int)$row['inventoryID'], ['iOtherTag1'=>$target]);
        $this->audit('assign', ['hostID' => (int)$row['hostID'], 'before' => $proposal['current'], 'after' => $proposal['target']]);
        return 1;
    }

    /** Manual edits require the same stale-inventory protection as reconciliation. */
    public function tags(int $hostID, string $fingerprint, string $asset, string $type): void
    {
        Catalog::inventoryTag($asset);
        Catalog::inventoryTag($type);
        $this->transaction(function () use ($hostID, $fingerprint, $asset, $type) {
            $row = $this->host($hostID);
            if (!hash_equals($fingerprint, Assignment::fingerprint($row))) {
                throw new \RuntimeException('Inventory changed. Reload before editing.');
            }
            if ($asset !== '' && $this->query('SELECT iHostID FROM inventory WHERE iOtherTag = ? AND iHostID <> ?', [$asset, $hostID])->fetchColumn()) {
                throw new \InvalidArgumentException('Asset number already assigned to another host.');
            }
            $this->query('UPDATE inventory SET iOtherTag = ?, iOtherTag1 = ? WHERE iID = ?', [$asset, $type, $row['inventoryID']]);
            $this->verifyTags((int)$row['inventoryID'], ['iOtherTag'=>$asset, 'iOtherTag1'=>$type]);
            $this->audit('tags', ['hostID' => $hostID, 'before' => [$row['assetNumber'], $row['deviceType']], 'after' => [$asset, $type]]);
        });
    }

    /** A non-strict native column/charset must never silently alter a submitted tag. */
    private function verifyTags(int $inventoryID, array $expected): void
    {
        $stored = $this->query('SELECT iOtherTag, iOtherTag1 FROM inventory WHERE iID = ?', [$inventoryID])->fetch(\PDO::FETCH_ASSOC);
        foreach ($expected as $column=>$value) {
            if (!$stored || $stored[$column] !== $value) {
                throw new \RuntimeException('Native inventory could not preserve the tag value. The update was rolled back.');
            }
        }
    }

    /** Bounded round-robin scan using the existing FOGPluginRunner service. */
    public function reconcile(): int
    {
        // Read the cursor AFTER acquiring the shared lock, and commit it WITH assignments.
        // A failed batch leaves both untouched. Concurrent workers cannot regress the cursor.
        return $this->transaction(function () {
            $cursor = (int)$this->query('SELECT asCursor FROM assetState WHERE asID = 1')->fetchColumn();
            $rows = $this->query($this->select() . ' WHERE (' . $this->where . ') AND i.iID > ? AND NOT EXISTS
                (SELECT 1 FROM inventory duplicateInventory WHERE duplicateInventory.iHostID = i.iHostID
                AND duplicateInventory.iID <> i.iID) ORDER BY i.iID LIMIT 100', [$cursor])->fetchAll(\PDO::FETCH_ASSOC);
            $matcher = new ModelMatcher($this->catalog());
            $count = 0;
            foreach ($rows as $row) {
                // Read current committed values under a row lock: no stale preview window.
                $count += $this->assign($this->host((int)$row['hostID']), $matcher, false);
            }
            $next = count($rows) === 100 ? (int)end($rows)['inventoryID'] : 0;
            if ($next !== $cursor) {
                $this->query('UPDATE assetState SET asCursor = ? WHERE asID = 1', [$next]);
            }
            return $count;
        });
    }
}
