<?php
namespace FOG\Plugins\AssetManagement\Pages;

use FOG\Auth\Authorization;
use FOG\Auth\CSRF;
use FOG\Auth\Identity;
use FOG\Plugins\AssetManagement\Util\Assignment;
use FOG\Plugins\AssetManagement\Util\Catalog;
use FOG\Plugins\AssetManagement\Util\Configuration;
use FOG\Plugins\AssetManagement\Util\Repository;
use FOG\Plugins\AssetManagement\Util\TableRequest;
use FOG\Plugins\AssetManagement\Util\ModelMappings;
use FOG\Plugins\AssetManagement\Util\ModelMatcher;

class AssetManagementManagement extends \FOG\Base\FOGPage
{
    public $node = 'fogassetmanagement';
    private $section = 'assets';
    private $requestId;
    private $fieldId = 0;
    private $modelDraft;
    private $modelErrors = [];
    private $modelTarget = '';

    private function wantsFeedback(): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['_assetFeedback'] ?? '') === '1';
    }

    private function forbidden(string $message): void
    {
        http_response_code(403);
        if ($this->wantsFeedback()) {
            $this->jsonReply(['title'=>'Asset Management', 'error'=>$message, 'errors'=>['form'=>$message]]);
        }
        exit($message);
    }

    private function diagnostic(string $event, array $detail = [], bool $always = false): void
    {
        if ($this->requestId === null) { $this->requestId = bin2hex(random_bytes(8)); }
        if ($always || getenv('FOG_ASSET_DIAGNOSTICS') === '1') {
            error_log('fogassetmanagement ' . json_encode(['request' => $this->requestId, 'event' => $event] + $detail));
        }
    }

    public function __construct($name = '')
    {
        global $node, $sub;
        // Block inherited import, delete, export and mutation routes even for administrators.
        if ($node === $this->node && !in_array(strtolower($sub ?: 'list'), ['list', 'index'], true)) {
            http_response_code(404);
            exit;
        }
        parent::__construct($name ?: 'Asset Management');
    }

    private static function e($value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function guard(bool $write = false): void
    {
        self::is_authorized();
        if (!Authorization::can('fogassetmanagement.' . ($write ? 'manage' : 'view'))) {
            $this->diagnostic('request.denied', ['gate' => $write ? 'manage' : 'view'], true);
            $this->forbidden('Forbidden');
        }
        if ($write) {
            // The outer list route is a view gate; preserve FOG's read-only impersonation policy.
            if (Identity::isImpersonating()) {
                $this->diagnostic('request.denied', ['gate' => 'impersonation'], true);
                $this->forbidden('Forbidden (impersonation is read-only)');
            }
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !CSRF::validate($_POST['_csrf'] ?? null)) {
                $this->diagnostic('request.denied', ['gate' => 'csrf_or_method'], true);
                $this->forbidden('Forbidden (invalid or expired CSRF token, or method). Reload and sign in again if needed.');
            }
        }
        header('Cache-Control: no-store');
    }

    private function repository(): Repository
    {
        $hostView = Authorization::can('host.view');
        return new Repository(self::$DB->link(), static function ($id) use ($hostView) {
            return $hostView && Authorization::objectInScope('host', $id);
        }, $hostView ? (Authorization::scopedObjectWhere('host', 'h.hostID') ?: '1=1') : '1=0',
            (string)self::$FOGUser->get('id'), function ($event, $detail) { $this->diagnostic($event, $detail); });
    }

    private static function input(string $key, int $limit = 255, bool $empty = false): string
    {
        return Catalog::text($_POST[$key] ?? '', $limit, $empty);
    }

    private static function integer($value, int $minimum = 0): int
    {
        $result = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum]]);
        if ($result === false) {
            throw new \InvalidArgumentException('Invalid integer input.');
        }
        return $result;
    }

    private function form(string $action, int $revision, bool $upload = false, string $id = ''): void
    {
        // RC-17 resolves POST index to .edit, an undeclared action for this .view/.manage node.
        // Use the supported list route; post() separately enforces .manage, POST and CSRF.
        $view = $this->section === 'assets' ? '' : '&amp;view=' . self::e($this->section);
        echo '<form data-asset-management-form method="post" action="?node=fogassetmanagement&amp;sub=list' . $view
            . '" class="row ' . ($this->section === 'mappings' ? 'g-2 mb-2' : 'g-3 mb-3') . ' align-items-end"'
            . ($id ? ' id="' . self::e($id) . '"' : '') . ($upload ? ' enctype="multipart/form-data"' : '') . '>';
        foreach (['_csrf' => CSRF::token(), 'action' => $action, 'revision' => $revision] as $key => $value) {
            echo '<input type="hidden" name="' . self::e($key) . '" value="' . self::e($value) . '">';
        }
    }

    private function field(string $name, string $label, string $value = '', string $column = 'col-12 col-md-6'): void
    {
        $id = 'asset-field-' . ++$this->fieldId;
        echo '<div class="' . $column . '"><label class="form-label" for="' . $id . '">' . self::e($label)
            . '</label><input class="form-control" id="' . $id . '" name="' . self::e($name)
            . '" value="' . self::e($value) . '"></div>';
    }

    private function card(string $title): void
    {
        echo '<section class="card card-outline card-primary mb-3"><div class="card-header"><h3 class="card-title">'
            . self::e($title) . '</h3></div><div class="card-body">';
    }

    private function endCard(): void { echo '</div></section>'; }

    private function navigation(): void
    {
        echo '<nav aria-label="Asset management sections" class="mb-3"><ul class="nav nav-tabs">';
        foreach (['assets' => 'Assets', 'mappings' => 'Device Types & Models', 'transfer' => 'Import / Export'] as $view => $label) {
            $active = $this->section === $view;
            echo '<li class="nav-item"><a class="nav-link' . ($active ? ' active' : '') . '"'
                . ($active ? ' aria-current="page"' : '') . ' href="?node=fogassetmanagement&amp;sub=list'
                . ($view === 'assets' ? '' : '&amp;view=' . $view) . '">' . self::e($label) . '</a></li>';
        }
        echo '</ul></nav>';
    }

    /** Presentation only: never changes the proposal or assignment policy. */
    private static function proposalStatus(array $proposal): string
    {
        if ($proposal['status'] === 'ambiguous') { return 'Ambiguous match' . ($proposal['current'] !== '' ? '; existing value protected' : ''); }
        if ($proposal['status'] !== 'matched') { return $proposal['current'] !== '' ? 'Protected existing value; unknown model' : 'Unknown model'; }
        if (!$proposal['change']) { return 'Already up to date'; }
        return $proposal['protected'] ? 'Protected existing value; overwrite required' : 'Change available';
    }

    private static function status(string $label, string $tone = 'secondary'): string
    {
        return '<span class="badge text-wrap text-start text-bg-' . $tone . '">' . self::e($label) . '</span>';
    }

    private function post(Repository $repository): string
    {
        $this->guard(true);
        $action = self::input('action', 32);
        if (in_array($action, ['tags', 'apply'], true) && !Authorization::can('host.edit')) {
            $this->diagnostic('request.denied', ['gate' => 'host.edit'], true);
            $this->forbidden('Forbidden (host.edit required)');
        }
        $this->diagnostic('action.accepted', ['action' => in_array($action,
            ['saveModels', 'preview', 'apply', 'tags', 'type', 'manufacturer', 'rule', 'removeRule',
                'previewImport', 'reviewImport', 'confirmImport', 'pxeFilter', 'confirmModels', 'cancelModels'], true) ? $action : 'unknown']);
        $revision = self::integer($_POST['revision'] ?? null);
        if ($action === 'cancelModels') {
            if (isset($_SESSION['asset_models'])) { $this->modelDraft = $this->pendingModelDraft($_SESSION['asset_models']); }
            unset($_SESSION['asset_models']);
            return 'Returned to editing. No mappings were changed.';
        }
        if ($action === 'confirmModels') {
            $pending = $_SESSION['asset_models'] ?? null;
            if (!$pending || time() - $pending['time'] > 900
                || !hash_equals($pending['token'], self::input('modelToken', 64))) {
                throw new \RuntimeException('Model preview expired. Preview again.');
            }
            if ($revision !== $pending['revision'] || ($_POST['confirmPrefixes'] ?? '') !== 'yes') {
                throw new \InvalidArgumentException('Review the wildcard preview and explicitly confirm it.');
            }
            $repository->saveModels(...array_merge([$pending['revision']], $pending['arguments'], [$pending['digest'], $pending['description'] ?? null, $pending['capacities'] ?? []]));
            $this->modelTarget = $pending['arguments'][0];
            unset($_SESSION['asset_models'], $_SESSION['asset_preview']);
            return 'Device type and hardware model associations saved. Existing host tags were preserved.';
        }
        if ($action === 'pxeFilter') {
            $value = $_POST['pxeFilter'] ?? '0';
            if (!in_array($value, ['0', '1'], true)) { throw new \InvalidArgumentException('Invalid PXE setting.'); }
            $repository->savePxeFilter($revision, $value === '1');
            self::clearSettingsCache(\FOG\Plugins\AssetManagement\Util\PxeImageMenu::SETTING);
            return 'PXE image filtering setting saved.';
        }
        if ($action === 'previewImport') {
            unset($_SESSION['asset_import']);
            $file = $_FILES['configuration'] ?? null;
            if (!is_array($file)) { throw new \InvalidArgumentException('Select a JSON configuration file (maximum 1 MiB).'); }
            $incoming = Configuration::upload($file);
            $snapshot = $repository->configurationSnapshot();
            $_SESSION['asset_import'] = ['catalog' => $incoming, 'revision' => $snapshot['revision'],
                'mode' => 'merge', 'overwrite' => false, 'time' => time(), 'token' => bin2hex(random_bytes(32))];
            return 'Import preview prepared. No configuration or inventory was changed.';
        }
        if (in_array($action, ['reviewImport', 'confirmImport'], true)) {
            $pending = $_SESSION['asset_import'] ?? null;
            if (!$pending || time() - $pending['time'] > 900
                || !hash_equals($pending['token'], self::input('importToken', 64))) {
                unset($_SESSION['asset_import']);
                throw new \RuntimeException('Import preview expired. Select the file again.');
            }
            if ($action === 'reviewImport') {
                $mode = self::input('importMode', 16);
                $snapshot = $repository->configurationSnapshot();
                $overwrite = ($_POST['overwriteDefinitions'] ?? '') === 'yes';
                Configuration::plan($snapshot['catalog'], $pending['catalog'], $mode, $overwrite);
                $_SESSION['asset_import'] = array_replace($pending, ['revision' => $snapshot['revision'],
                    'mode' => $mode, 'overwrite' => $overwrite, 'time' => time(), 'token' => bin2hex(random_bytes(32))]);
                return 'Import preview recalculated. Review the displayed changes before confirming.';
            }
            $confirmed = ($_POST['confirmConfiguration'] ?? '') === 'yes'
                && ($pending['mode'] !== 'restore' || ($_POST['confirmRestore'] ?? '') === 'yes');
            if ($revision !== $pending['revision']) { throw new \RuntimeException('Import preview changed. Review it again.'); }
            $result = $repository->importConfiguration($pending['catalog'], $pending['revision'],
                $pending['mode'], $pending['overwrite'], $confirmed);
            unset($_SESSION['asset_import'], $_SESSION['asset_preview']);
            return $result['changed'] ? 'Configuration imported atomically. Host inventory was not changed by the import.'
                : 'Configuration is already identical. No configuration revision or inventory was changed.';
        }
        if ($action === 'saveModels') {
            $this->captureModelDraft();
            $arrays = [];
            foreach (['models', 'removeAssociations', 'convertAssociations'] as $key) {
                $value = $_POST[$key] ?? [];
                if (!is_array($value) || count($value) > 500) { throw new \InvalidArgumentException('Invalid model selection.'); }
                foreach ($value as $item) {
                    if (!is_string($item)) { throw new \InvalidArgumentException('Invalid model selection.'); }
                }
                $arrays[$key] = $value;
            }
            $raw = $_POST['manualModels'] ?? '';
            if (!is_string($raw) || strlen($raw) > 65536) { throw new \InvalidArgumentException('Invalid hardware model list.'); }
            $manual = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $raw)), static function ($value) { return $value !== ''; }));
            $arguments = [self::input('code', 64), self::input('alias', 255, true),
                $arrays['models'], $arrays['removeAssociations'], $manual, self::input('modelManufacturer', 255, true),
                ($_POST['reviewModels'] ?? '') === 'yes', $arrays['convertAssociations']];
            $description = array_key_exists('description', $_POST) ? self::input('description', 4096, true) : null;
            $capacities = [];
            foreach (['expectedRamGiB'=>'Expected RAM','expectedDiskGB'=>'Expected Disk Capacity'] as $field=>$label) {
                if (array_key_exists($field,$_POST)) { $capacities[$field] = Catalog::capacity($_POST[$field], $label); }
            }
            unset($_SESSION['asset_models']);
            if (ModelMappings::needsPreview($manual, $arrays['convertAssociations'])) {
                $plan = $repository->previewModels(...array_merge([$revision], $arguments, [$description, $capacities]));
                $_SESSION['asset_models'] = ['revision'=>$revision, 'arguments'=>$arguments, 'plan'=>$plan,
                    'digest'=>ModelMappings::digest($plan), 'description'=>$description, 'capacities'=>$capacities, 'draft'=>$this->modelDraft,
                    'time'=>time(), 'token'=>bin2hex(random_bytes(32))];
                return 'Wildcard preview prepared. No mappings or host inventory were changed. Review before confirming.';
            }
            $repository->saveModels(...array_merge([$revision], $arguments, [null, $description, $capacities]));
            $this->modelTarget = $arguments[0];
            unset($_SESSION['asset_preview']);
            return 'Device type and hardware model associations saved. Existing host tags were preserved.';
        }
        if ($action === 'preview') {
            if (isset($_POST['tableRequest'])) {
                $request = TableRequest::decode($_POST['tableRequest']);
                $rows = array_values(array_filter($repository->table($request)['data'], static function ($row) {
                    return (int)$row['inventoryCount'] === 1;
                }));
                foreach ($rows as &$row) { unset($row['inventoryCount']); } unset($row);
            } else { $rows = $repository->rows(self::input('search', 255, true), self::input('type', 64, true),
                self::input('sort', 32), self::integer($_POST['page'] ?? null),
                Catalog::text($_POST['searchBy'] ?? 'asset', 16)); }
            $_SESSION['asset_preview'] = ['revision' => $repository->revision(), 'time' => time(),
                'rows' => $repository->preview($rows), 'token' => bin2hex(random_bytes(32))];
            return 'Preview created for this page (up to 100 inventory records).';
        }
        if ($action === 'apply') {
            $preview = $_SESSION['asset_preview'] ?? null;
            unset($_SESSION['asset_preview']);
            if (!$preview || time() - $preview['time'] > 900 || !hash_equals($preview['token'], self::input('previewToken', 64))) {
                throw new \RuntimeException('Preview expired. Preview again.');
            }
            $selected = $_POST['selected'] ?? [];
            if (!is_array($selected) || count($selected) > 100) {
                throw new \InvalidArgumentException('Invalid selection.');
            }
            $ids = array_map(static function ($id) { return self::integer($id, 1); }, $selected);
            $items = array_values(array_filter($preview['rows'], static function ($item) use ($ids) {
                return in_array($item['hostID'], $ids, true);
            }));
            return 'Updated hosts: ' . $repository->apply($items, $preview['revision'], ($_POST['overwrite'] ?? '') === 'yes');
        }
        if ($action === 'tags') {
            $repository->tags(self::integer($_POST['hostID'] ?? null, 1), self::input('fingerprint', 64),
                Catalog::inventoryTag($_POST['asset'] ?? ''), Catalog::inventoryTag($_POST['deviceType'] ?? ''));
            return 'Inventory tags updated.';
        }
        if (!in_array($action, ['type', 'manufacturer', 'rule', 'removeRule'], true)) {
            throw new \InvalidArgumentException('Unknown action.');
        }
        $repository->editCatalog($revision, static function ($catalog) use ($action) {
            if ($action === 'type') {
                $entry = ['code' => self::input('code', 64), 'alias' => self::input('alias'),
                    'description' => self::input('description', 4096, true)];
                foreach (['expectedRamGiB'=>'Expected RAM','expectedDiskGB'=>'Expected Disk Capacity'] as $field=>$label) {
                    $old = null;
                    foreach ($catalog['types'] as $type) { if ($type['code'] === $entry['code']) { $old = $type[$field] ?? null; } }
                    $entry[$field] = array_key_exists($field,$_POST) ? Catalog::capacity($_POST[$field],$label) : $old;
                }
                $catalog['types'] = array_values(array_filter($catalog['types'], static function ($type) use ($entry) {
                    return $type['code'] !== $entry['code'];
                }));
                $catalog['types'][] = $entry;
            } elseif ($action === 'manufacturer') {
                $entry = ['id' => self::input('manufacturer', 64), 'names' => array_map('trim', explode(';', self::input('names', 4096)))];
                $catalog['manufacturers'] = array_values(array_filter($catalog['manufacturers'], static function ($manufacturer) use ($entry) {
                    return $manufacturer['id'] !== $entry['id'];
                }));
                $catalog['manufacturers'][] = $entry;
            } elseif ($action === 'rule') {
                $catalog['rules'][] = ['manufacturer' => self::input('manufacturer', 64), 'source' => self::input('source', 32),
                    'mode' => self::input('mode', 8), 'pattern' => self::input('pattern'), 'type' => self::input('code', 64)];
            } else {
                $index = self::integer($_POST['ruleIndex'] ?? null);
                if (!isset($catalog['rules'][$index])) {
                    throw new \InvalidArgumentException('Unknown rule.');
                }
                array_splice($catalog['rules'], $index, 1);
            }
            return $catalog;
        });
        unset($_SESSION['asset_preview']);
        return 'Model catalog updated.';
    }

    public function index(...$args)
    {
        $this->modelDraft = null;
        $this->modelErrors = [];
        $this->modelTarget = '';
        $this->diagnostic('page.entered', ['post' => ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST']);
        header('X-FOG-Asset-Request: ' . $this->requestId);
        $this->guard();
        try {
            $view = $_GET['view'] ?? 'assets';
            if (!is_string($view) || !in_array($view, ['assets', 'mappings', 'transfer'], true)) {
                throw new \InvalidArgumentException('Unknown section.');
            }
            $this->section = $view;
            $repository = $this->repository();
            if (isset($_GET['table'])) {
                if ($_GET['table'] !== 'assets' || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
                    throw new \InvalidArgumentException('Invalid table route.');
                }
                $this->jsonReply($this->tableData($repository, TableRequest::decode($_GET['parameters'] ?? null)));
            }
            if (isset($_GET['download'])) {
                if ($_GET['download'] !== 'configuration' || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
                    throw new \InvalidArgumentException('Invalid configuration download request.');
                }
                $json = Configuration::encode($repository->configurationSnapshot()['catalog']);
                while (ob_get_level()) { ob_end_clean(); }
                header('Content-Type: application/json; charset=UTF-8');
                header('Content-Disposition: attachment; filename="fogassetmanagement-config-' . gmdate('Y-m-d') . '.json"');
                header('X-Content-Type-Options: nosniff');
                echo $json;
                exit;
            }
            if ($this->wantsFeedback()) { $this->feedback($repository); }
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
                $this->captureModelDraft();
                $message = $this->post($repository);
                $this->diagnostic('action.completed');
                if (($_POST['action'] ?? '') !== 'cancelModels') { $this->modelDraft = null; }
            }
            $this->renderContent($repository, $message ?? '');
        } catch (\Throwable $error) {
            $detail = ['class' => get_class($error)];
            if ($error instanceof \PDOException && preg_match('/^[A-Z0-9]{5}$/D', (string)$error->getCode())) {
                $detail['sqlstate'] = (string)$error->getCode();
            }
            $this->diagnostic('request.failed', $detail, true);
            http_response_code($error instanceof \InvalidArgumentException ? 400 : 500);
            if (isset($_GET['table'])) {
                $this->jsonReply(['error' => 'Asset table could not be loaded. Reference: ' . $this->requestId,
                    'draw'=>0, 'recordsTotal'=>0, 'recordsFiltered'=>0, 'data'=>[]]);
            }
            $message = $error instanceof \PDOException ? 'Database operation failed; consult the server log.' : $error->getMessage();
            if ($this->wantsFeedback()) {
                $this->jsonReply(['title'=>'Asset Management','error'=>$message,'errors'=>['form'=>$message]]);
            }
            if (isset($repository) && $this->modelDraft !== null) {
                $this->modelErrors = $this->modelActionErrors($message, $repository);
                $this->renderContent($repository);
                return;
            }
            $this->navigation();
            echo '<div class="alert alert-danger" role="alert">' . self::e($message) . ' Reference: ' . self::e($this->requestId) . '</div>';
        }
    }

    private function renderContent(Repository $repository, string $message = ''): void
    {
        echo '<div id="asset-management-content">';
        $revision = $repository->revision();
        $this->navigation();
        if ($message !== '') { echo '<div class="alert alert-success" role="status">' . self::e($message) . '</div>'; }
        if ($this->section === 'transfer') {
            $this->renderConfiguration($repository, $revision, Authorization::can('fogassetmanagement.manage'));
        } elseif ($this->section === 'mappings') {
            $this->renderMappings($repository, $repository->catalog(), $revision);
            $this->renderPxeSetting($repository, $revision);
        } else { $this->renderAssets($repository, $revision); }
        echo '</div>';
    }

    private function captureModelDraft(): void
    {
        if (in_array($_POST['action'] ?? '', ['confirmModels','cancelModels'],true) && isset($_SESSION['asset_models'])) {
            $this->modelDraft = $this->pendingModelDraft($_SESSION['asset_models']);
            return;
        }
        if (($_POST['action'] ?? '') !== 'saveModels') { return; }
        $this->modelDraft = [];
        foreach (['code','alias','description','expectedRamGiB','expectedDiskGB','manualModels','modelManufacturer','reviewModels','revision'] as $key) {
            $value = $_POST[$key] ?? '';
            $this->modelDraft[$key] = is_string($value) ? substr($value, 0, 65536) : '';
        }
        foreach (['models','removeAssociations','convertAssociations'] as $key) {
            $values = $_POST[$key] ?? [];
            $this->modelDraft[$key] = is_array($values) ? array_slice(array_values(array_filter($values, 'is_string')), 0, 500) : [];
        }
        if (!array_key_exists('description', $_POST)) { $this->modelDraft['description'] = null; }
        foreach (['expectedRamGiB','expectedDiskGB'] as $field) { if (!array_key_exists($field,$_POST)) { $this->modelDraft[$field] = null; } }
    }

    private function pendingModelDraft(array $pending): array
    {
        if (isset($pending['draft'])) { return $pending['draft']; }
        $a = $pending['arguments'];
        return ['code'=>$a[0],'alias'=>$a[1],'models'=>$a[2],'removeAssociations'=>$a[3],
            'manualModels'=>implode("\n",$a[4]),'modelManufacturer'=>$a[5],'reviewModels'=>$a[6] ? 'yes' : '',
            'convertAssociations'=>$a[7] ?? [],'description'=>$pending['description'] ?? null];
    }

    /** Field attribution is presentation only; the unchanged model policy remains authoritative. */
    private function modelFieldErrors(string $message, Repository $repository): array
    {
        $errors = [];
        foreach (['expectedRamGiB'=>'Expected RAM','expectedDiskGB'=>'Expected Disk Capacity'] as $field=>$label) {
            if (strpos($message,$label) === 0) { return [$field=>$message]; }
        }
        $code = $_POST['code'] ?? '';
        if (!is_string($code) || trim($code) === '' || strlen($code) > 64) { $errors['code'] = 'Enter an internal device type (up to 64 bytes).'; }
        try {
            $catalog = $repository->catalog();
            if (is_string($code) && !in_array(trim($code), array_column($catalog['types'],'code'),true)
                && trim(is_string($_POST['alias'] ?? '') ? ($_POST['alias'] ?? '') : '') === '') {
                $errors['alias'] = 'Enter a model alias when creating a new device type.';
            }
        } catch (\Throwable $ignored) { }
        if (strpos($message,'confirm') !== false && (strpos($message,'manufacturer') !== false || strpos($message,'model pairs') !== false)) {
            $errors['reviewModels'] = $message;
        } elseif (strpos($message,'Model Alias') !== false) { $errors['alias'] = $message;
        } elseif (stripos($message,'manufacturer') !== false) { $errors['modelManufacturer'] = $message;
        } elseif (stripos($message,'identifier') !== false || stripos($message,'prefix') !== false || stripos($message,'wildcard') !== false) {
            $errors['manualModels'] = $message;
        } elseif (stripos($message,'belongs to another type') !== false || stripos($message,'association') !== false) {
            $errors['manualModels'] = $message; $errors['models'] = $message;
        }
        return $errors ?: ['form'=>$message];
    }

    private function modelActionErrors(string $message, Repository $repository): array
    {
        if (($_POST['action'] ?? '') === 'saveModels') { return $this->modelFieldErrors($message,$repository); }
        if (($_POST['action'] ?? '') === 'confirmModels' && strpos($message,'explicitly confirm') !== false) {
            return ['confirmPrefixes'=>$message];
        }
        return ['form'=>$message];
    }

    /** Native processForm/API message contract on the existing authenticated list route. */
    private function feedback(Repository $repository): void
    {
        $this->captureModelDraft();
        try {
            $message = $this->post($repository);
            $this->diagnostic('action.completed');
        } catch (\Throwable $error) {
            $this->diagnostic('request.failed', ['class'=>get_class($error)], true);
            $message = $error instanceof \PDOException ? 'Database operation failed. Check the saved state and server log before retrying.' : $error->getMessage();
            http_response_code($error instanceof \InvalidArgumentException ? 400
                : ($error instanceof \RuntimeException && preg_match('/changed|expired|Reload/i', $message) ? 409 : 500));
            $errors = $this->modelActionErrors($message,$repository);
            $this->jsonReply(['title'=>'Asset Management','error'=>$message,'errors'=>$errors]);
        }
        if (($_POST['action'] ?? '') !== 'cancelModels'
            && (($_POST['action'] ?? '') !== 'saveModels' || !isset($_SESSION['asset_models']))) { $this->modelDraft = null; }
        $level = 'msg';
        if (($_POST['action'] ?? '') === 'saveModels' && !empty($_SESSION['asset_models']['plan']['blocked'])) {
            $level = 'warning';
        }
        ob_start();
        try { $this->renderContent($repository, $message); $html = ob_get_clean(); }
        catch (\Throwable $error) {
            ob_end_clean();
            $this->diagnostic('page.refresh_failed', ['class'=>get_class($error)], true);
            $this->jsonReply(['title'=>'Asset Management','warning'=>$message . ' The page could not refresh. Reload before another operation.']);
        }
        $this->jsonReply(['title'=>'Asset Management',$level=>$message,'html'=>$html]);
    }

    /** @return never Terminates the native page response after emitting JSON. */
    private function jsonReply(array $data): void
    {
        while (ob_get_level()) { ob_end_clean(); }
        header('Content-Type: application/json; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    private static function lookupMessage(?array $lookup): string
    {
        if ($lookup === null) { return ''; }
        if ($lookup['hosts'] === 0) { return 'No registered hosts in your scope have this asset number.'; }
        if ($lookup['hosts'] > 1 || $lookup['inconsistent']) {
            return 'This asset number has duplicate or inconsistent inventory records in your scope. Review all matching hosts before opening one. No host is selected automatically.';
        }
        return 'One registered host in your scope has this asset number.';
    }

    private function tableData(Repository $repository, array $request): array
    {
        $result = $repository->table($request);
        $preview = $repository->preview($result['data']);
        foreach ($result['data'] as $index => &$row) {
            $id = filter_var($row['hostID'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            $count = (int)$row['inventoryCount'];
            $output = ['hostName' => $id ? self::entityLink('host', $id, $row['hostName']) : self::e($row['hostName'])];
            foreach (['assetNumber','deviceType','sysman','sysproduct','serial'] as $key) { $output[$key] = self::e($row[$key]); }
            $output['alias'] = self::e($preview[$index]['proposal']['alias']);
            $output['status'] = self::status($count === 0 ? 'Missing inventory' : ($count > 1
                ? 'Inconsistent inventory; review required' : self::proposalStatus($preview[$index]['proposal'])));
            $output['actions'] = $id && Authorization::can('fogassetmanagement.manage') && Authorization::can('host.edit') && $count === 1
                ? '<a class="btn btn-default btn-sm" href="?node=fogassetmanagement&amp;sub=list&amp;editHost=' . $id
                    . '&amp;' . self::e(http_build_query(['search'=>$request['value'], 'searchBy'=>$request['mode'], 'type'=>$request['type']]))
                    . '#asset-tag-editor">Edit tags</a>' : '';
            $output['id'] = $id;
            $row = $output;
        } unset($row);
        $result['notice'] = self::lookupMessage($result['lookup']);
        unset($result['lookup']);
        return $result;
    }

    private function renderAssets(Repository $repository, int $revision): void
    {
        $request = TableRequest::parse(['search'=>['value'=>$_GET['search'] ?? ''],
            'searchBy'=>$_GET['searchBy'] ?? 'asset', 'type'=>$_GET['type'] ?? '']);
        $wire = ['search'=>['value'=>$request['value']], 'searchBy'=>$request['mode'], 'type'=>$request['type']];
        $data = $this->tableData($repository, $request);
        $this->card('Assets');
        echo '<div id="asset-table-filters" class="row g-3 mb-3"><label class="col-12 col-md-6">Search by '
            . '<select id="asset-search-mode" class="form-select pe-5">';
        foreach (['asset'=>'Asset Number (exact)','hostname'=>'Hostname','all'=>'Asset Number or Hostname'] as $key=>$label) {
            echo '<option value="' . $key . '"' . ($request['mode'] === $key ? ' selected' : '') . '>' . $label . '</option>';
        }
        echo '</select></label><label class="col-12 col-md-6">Internal device type (exact) '
            . '<input id="asset-type-filter" class="form-control" value="' . self::e($request['type']) . '"></label></div>';
        echo '<p class="form-text">Use the table search box with the selected search mode. Asset numbers keep leading zeros. '
            . 'Model Alias and Mapping status are computed and cannot be sorted.</p><p id="asset-lookup-message" role="status">'
            . self::e($data['notice']) . '</p>';
        echo '<table id="asset-data-table" data-request="' . self::e(json_encode($wire))
            . '" class="table table-striped table-hover align-middle"><caption class="visually-hidden">Host inventory and mapping status</caption><thead><tr>';
        foreach (array_combine(TableRequest::COLUMNS, ['Hostname','Asset Number','Internal Device Type','Model Alias','Manufacturer','Hardware Model','Serial Number','Mapping status','Actions']) as $key=>$label) {
            echo '<th scope="col" data-col="' . $key . '">' . $label . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($data['data'] as $row) {
            echo '<tr>';
            foreach (TableRequest::COLUMNS as $key) { echo '<td>' . $row[$key] . '</td>'; }
            echo '</tr>';
        }
        echo '</tbody></table><noscript>JavaScript is required for native table pagination and searching.</noscript>';
        $this->endCard();
        if (!Authorization::can('fogassetmanagement.manage')) { return; }
        $this->card('Reconciliation');
        echo '<p class="form-text">Preview only the current table page (at most 100 hosts). Missing or inconsistent inventory is excluded. '
            . 'The saved preview below is a fixed set; changing table pages does not change or apply that preview.</p>';
        $this->form('preview', $revision);
        echo '<input id="asset-table-request" type="hidden" name="tableRequest" value="' . self::e(json_encode($wire))
            . '"><div class="col-12"><button id="asset-preview-page" type="submit" class="btn btn-primary">Preview reconciliation for this page</button></div></form>';
        $this->renderPreview($revision);
        $this->endCard();
        if (isset($_GET['editHost']) && Authorization::can('host.edit')) {
            $row = $repository->tagRow(self::integer($_GET['editHost'], 1));
            echo '<div id="asset-tag-editor">';
            $this->card('Manual inventory tags');
            echo '<details open><summary>Edit tags — ' . self::e($row['hostName']) . '</summary>';
            $this->form('tags', $revision);
            foreach (['hostID'=>$row['hostID'], 'fingerprint'=>Assignment::fingerprint($row)] as $key=>$value) {
                echo '<input type="hidden" name="' . $key . '" value="' . self::e($value) . '">';
            }
            $this->field('asset', 'Asset number', $row['assetNumber'] ?? '');
            $this->field('deviceType', 'Internal type', $row['deviceType'] ?? '');
            echo '<div class="col-12"><button type="submit" class="btn btn-primary">Save tags</button></div></form></details>';
            $this->endCard(); echo '</div>';
        }
    }

    private function renderPxeSetting(Repository $repository, int $revision): void
    {
        $enabled = $repository->pxeFilterEnabled();
        $this->card('PXE image selection');
        echo '<p>Optional assistance for the native Deploy Image menu. Requires FOG_IMAGE_LIST_MENU enabled. '
            . 'Operators must select an image manually, including when all enabled images are shown as a fallback. '
            . 'This is not an image access restriction.</p>';
        if (Authorization::can('fogassetmanagement.manage')) {
            $this->form('pxeFilter', $revision);
            echo '<div class="col-12 form-check"><input class="form-check-input" type="checkbox" id="asset-pxe-filter" '
                . 'name="pxeFilter" value="1"' . ($enabled ? ' checked' : '') . '>'
                . '<label class="form-check-label" for="asset-pxe-filter">Filter PXE images by internal device type</label></div>'
                . '<div class="col-12"><button class="btn btn-primary" type="submit">Save PXE setting</button></div></form>';
        } else { echo '<p>Device type filter: ' . ($enabled ? 'Enabled' : 'Disabled') . '</p>'; }
        $this->endCard();
    }

    private function renderConfiguration(Repository $repository, int $revision, bool $manage): void
    {
        $this->card('Export Configuration');
        echo '<p class="form-text">Back up device types, model aliases, manufacturers and their aliases, exact/prefix/suffix/contains rules and advanced matching options. Host-specific inventory and asset numbers are not included.</p>';
        echo '<a class="btn btn-primary" download href="?node=fogassetmanagement&amp;sub=list&amp;view=transfer&amp;download=configuration">Export Configuration</a>';
        $this->endCard();
        $this->card('Import Configuration');
        if (!$manage) {
            echo '<p class="form-text">Mapping management permission is required to import configuration.</p>';
            $this->endCard();
            return;
        }
        $pending = $_SESSION['asset_import'] ?? null;
        if ($pending && time() - $pending['time'] > 900) { unset($_SESSION['asset_import']); $pending = null; }
        echo '<p class="form-text">Select a backup, preview the changes, then confirm. Merge is the default.</p>';
        $this->form('previewImport', $revision, true);
        echo '<input type="hidden" name="MAX_FILE_SIZE" value="' . Configuration::MAX_BYTES . '">'
            . '<label class="col-12 col-lg-8">Configuration JSON <input class="form-control mt-2" type="file" name="configuration" accept=".json,application/json" required></label>'
            . '<div class="col-12 col-lg-4"><button type="submit" class="btn btn-primary">Preview Import</button></div></form>';
        echo '<details class="mb-3"><summary>File limits and inventory behavior</summary><p class="form-text">Use exported UTF-8 JSON, up to 1 MiB and 2000 definitions. Back up the current configuration first. Imports do not edit host inventory; later scheduled reconciliation can classify hosts with empty internal types. Existing nonempty types remain protected.</p></details>';
        if ($pending) {
            $snapshot = $repository->configurationSnapshot();
            if ($snapshot['revision'] !== $pending['revision']) {
                echo '<div class="alert alert-warning" role="alert">Mappings changed. Recalculate the preview before confirming.</div>';
            } else {
                $plan = Configuration::plan($snapshot['catalog'], $pending['catalog'], $pending['mode'], $pending['overwrite']);
                echo '<h4 class="h6">Import preview: ' . self::e($pending['mode']) . '</h4><dl class="row g-2">';
                $labels = ['added'=>'New definitions','updated'=>'Updated definitions','removed'=>'Removed by Restore',
                    'unchanged'=>'Unchanged definitions','conflicting'=>$pending['overwrite'] ? 'Conflicts reviewed' : 'Conflicting definitions'];
                foreach ($plan['counts'] as $status => $count) {
                    echo '<div class="col-6 col-lg"><dt class="small">' . $labels[$status] . '</dt><dd>'
                        . self::status((string)$count, in_array($status,['conflicting','removed'],true) ? 'warning' : 'secondary') . '</dd></div>';
                }
                echo '</dl>';
                if ($pending['mode'] === 'restore') { echo '<div class="alert alert-warning" role="alert">Restore replaces the complete configuration and removes definitions absent from the backup.</div>'; }
                if ($plan['error']) { echo '<div class="alert alert-danger" role="alert">Incompatible configuration: ' . self::e($plan['error']) . '</div>'; }
                if ($plan['blocked']) { echo '<div class="alert alert-warning" role="alert">Import is blocked. Resolve validation errors or explicitly review conflicting definitions.</div>'; }
                echo '<details class="mb-3"><summary>Review definition details</summary><table id="asset-import-table" class="table table-striped table-hover align-middle"><thead><tr><th scope="col">Status</th><th scope="col">Definition</th><th scope="col">Before / after</th></tr></thead><tbody>';
                foreach ($plan['changes'] as $change) {
                    $entry = $change['after'] ?? $change['before'];
                    $name = $entry['code'] ?? $entry['id'] ?? $entry['pattern'] ?? '';
                    echo '<tr><td>' . self::status($change['status'], in_array($change['status'],['conflicting','removed'],true) ? 'warning' : 'secondary')
                        . '</td><td>' . self::e($change['section'] . ' / ' . $name) . '</td><td>';
                    if ($change['status'] !== 'unchanged') {
                        echo '<details><summary>Compare definition</summary><pre class="text-break text-wrap">'
                            . self::e(json_encode(['before'=>$change['before'],'after'=>$change['after']],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)) . '</pre></details>';
                    } else { echo '<span class="text-muted">No change</span>'; }
                    echo '</td></tr>';
                }
                echo '</tbody></table></details>';
                if (!$plan['blocked']) {
                    $this->form('confirmImport', $pending['revision']);
                    echo '<input type="hidden" name="importToken" value="' . self::e($pending['token']) . '">'
                        . '<label class="col-12"><input class="form-check-input" type="checkbox" name="confirmConfiguration" value="yes" required> I confirm the displayed configuration changes.</label>';
                    if ($pending['mode'] === 'restore') {
                        echo '<label class="col-12"><input class="form-check-input" type="checkbox" name="confirmRestore" value="yes" required> Restore the complete backup, including removal of definitions absent from it.</label>';
                    }
                    echo '<div class="col-12"><button type="submit" class="btn ' . ($pending['mode'] === 'restore' ? 'btn-danger' : 'btn-primary') . '">Confirm Import</button></div></form>';
                }
            }
            $this->form('reviewImport', $revision);
            echo '<input type="hidden" name="importToken" value="' . self::e($pending['token']) . '">'
                . '<details class="col-12"><summary>Advanced import options</summary><div class="row g-3 mt-1"><label class="col-12 col-md-6">Mode <select class="form-select pe-5 mt-2" name="importMode">'
                . '<option value="merge"' . ($pending['mode'] === 'merge' ? ' selected' : '') . '>Merge (default)</option>'
                . '<option value="restore"' . ($pending['mode'] === 'restore' ? ' selected' : '') . '>Restore complete backup</option></select></label>'
                . '<label class="col-12"><input class="form-check-input" type="checkbox" name="overwriteDefinitions" value="yes"'
                . ($pending['overwrite'] ? ' checked' : '') . '> I reviewed the conflicts and allow replacement of conflicting merge definitions.</label>'
                . '<p class="col-12 form-text">Restore can remove configuration definitions. Review the recalculated removals before confirming.</p></div></details>'
                . '<div class="col-12"><button type="submit" class="btn btn-default">Recalculate Preview</button></div></form>';
        }
        $this->endCard();
    }
    private function renderMappings(Repository $repository, array $catalog, int $revision): void
    {
        $models = $repository->discoveredModels();
        $manage = Authorization::can('fogassetmanagement.manage');
        $types = [];
        foreach ($catalog['types'] as $type) {
            $type['associations'] = []; $type['advanced'] = 0;
            foreach ($catalog['rules'] as $index=>$rule) {
                if ($rule['type'] !== $type['code']) { continue; }
                if ($rule['source'] !== 'sysproduct') { $type['advanced']++; continue; }
                $names = [];
                foreach ($catalog['manufacturers'] as $vendor) { if ($vendor['id'] === $rule['manufacturer']) { $names = $vendor['names']; } }
                $type['associations'][] = ['index'=>$index,'identifier'=>ModelMatcher::notation($rule),
                    'mode'=>$rule['mode'],'manufacturer'=>implode(' / ',$names)];
            }
            $types[] = $type;
        }
        echo '<section class="card mb-2"><div class="card-header d-flex align-items-center gap-2"><h3 class="card-title">Device Types &amp; Models</h3>';
        if ($manage) { echo '<a class="btn btn-primary btn-sm ms-auto" data-asset-add href="?node=fogassetmanagement&amp;sub=list&amp;view=mappings&amp;addType=1#asset-type-editor">Add Device Type</a>'; }
        echo '</div><div class="card-body p-2"><div class="table-responsive"><table id="asset-type-table" class="table table-sm table-striped align-middle mb-0">'
            . '<thead><tr><th>Internal Device Type</th><th>Model Alias</th><th>Expected RAM</th><th>Expected Disk Capacity</th><th>Associated model identifiers</th><th>Rules</th>' . ($manage ? '<th>Action</th>' : '') . '</tr></thead><tbody>';
        foreach ($types as $type) {
            echo '<tr><td class="font-monospace">' . self::e($type['code']) . '</td><td>' . self::e($type['alias']) . '</td>'
                . '<td class="text-nowrap">' . ($type['expectedRamGiB'] === null ? '—' : self::e($type['expectedRamGiB']) . ' GiB') . '</td>'
                . '<td class="text-nowrap">' . ($type['expectedDiskGB'] === null ? '—' : self::e($type['expectedDiskGB']) . ' GB') . '</td><td>';
            foreach ($type['associations'] as $rule) {
                echo '<div class="small text-nowrap">' . self::e($rule['identifier']) . ' — ' . self::e(ucfirst($rule['mode']))
                    . ' <span class="text-muted">(' . self::e($rule['manufacturer']) . ')</span></div>';
            }
            if ($type['advanced']) { echo '<div class="small text-muted">' . $type['advanced'] . ' advanced rule(s)</div>'; }
            echo '</td><td>' . (count($type['associations']) + $type['advanced']) . '</td>';
            if ($manage) { echo '<td><a class="btn btn-default btn-sm" data-asset-edit="' . self::e($type['code']) . '" href="?node=fogassetmanagement&amp;sub=list&amp;view=mappings&amp;editType='
                . rawurlencode($type['code']) . '#asset-type-editor">Edit</a></td>'; }
            echo '</tr>';
        }
        if (!$types) { echo '<tr><td colspan="' . ($manage ? 7 : 6) . '">No device types configured yet.</td></tr>'; }
        echo '</tbody></table></div></div></section>';
        $draft = $this->modelDraft;
        $editRequest = $_GET['editType'] ?? null;
        if (isset($_SESSION['asset_models']) && (isset($_GET['addType'])
            || (is_string($editRequest) && $editRequest !== $_SESSION['asset_models']['arguments'][0]))) {
            unset($_SESSION['asset_models']);
        }
        if ($draft === null && $manage && isset($_SESSION['asset_models'])) {
            $draft = $this->pendingModelDraft($_SESSION['asset_models']);
        }
        $pending = $manage ? $this->modelPreview($repository, $revision) : null;
        if (!empty($pending['plan']['blocked'])) {
            $this->modelErrors['form'] = 'Conflicting assignments prevent saving. Return to editing and correct the identifiers.';
        }
        $edit = $_GET['editType'] ?? '';
        if (!is_string($edit)) { $edit = ''; }
        $code = $draft['code'] ?? ($this->modelTarget !== '' ? $this->modelTarget : $edit);
        $current = ['code'=>'','alias'=>'','description'=>'','associations'=>[],'advanced'=>0];
        foreach ($types as $type) { if ($type['code'] === $code) { $current = $type; } }
        $draft = ($draft ?? []) + ['code'=>$code,'alias'=>$current['alias'],'description'=>$current['description'],
            'models'=>[],'removeAssociations'=>[],'convertAssociations'=>[],'manualModels'=>'','modelManufacturer'=>'','reviewModels'=>''];
        $open = $draft['code'] !== '' || $this->modelDraft !== null || $pending !== null || isset($_GET['addType']) || $edit !== '';
        if ($manage) {
            $formRevision = isset($draft['revision']) && preg_match('/^[0-9]+$/D',$draft['revision']) ? (int)$draft['revision'] : $revision;
            $this->form($pending ? 'confirmModels' : 'saveModels', $formRevision, false, 'asset-type-form');
            echo '<div class="col-12"><section id="asset-type-editor" class="card card-outline card-primary mb-2" data-types="'
                . self::e(json_encode($types,JSON_THROW_ON_ERROR)) . '" data-state="' . ($pending ? 'reviewing' : 'editing') . '"'
                . ($open ? '' : ' hidden') . '><div class="card-header"><h3 class="card-title">Device type editor</h3></div><div class="card-body p-2">';
            $this->editorErrors();
            echo '<fieldset class="border-0 p-0 m-0" data-asset-editor-fields' . ($pending ? ' disabled' : '')
                . '><legend class="visually-hidden">Device type fields</legend><div class="row g-2">';
            $this->editorField('code','Internal Device Type',$draft['code'],false,true,$current['code'] !== '');
            $this->editorField('alias','Model Alias',$draft['alias']);
            $this->editorField('expectedRamGiB','Expected RAM (GiB)',$draft['expectedRamGiB'] ?? $current['expectedRamGiB'] ?? '');
            $this->editorField('expectedDiskGB','Expected Disk Capacity (GB, decimal)',$draft['expectedDiskGB'] ?? $current['expectedDiskGB'] ?? '');
            echo '<div class="col-12"><h4 class="h6 mb-1">Associated Hardware Models</h4><div id="asset-editor-associations">';
            foreach ($current['associations'] as $rule) { $this->editorAssociation($rule, $draft); }
            if (!$current['associations']) { echo '<p class="form-text mb-1">No hardware model associations.</p>'; }
            echo '</div><p class="form-text mb-1" id="asset-editor-advanced">' . ($current['advanced'] ? $current['advanced'] . ' advanced rule(s) retained below.' : '') . '</p></div>';
            $this->editorField('manualModels','Hardware Models (one per line)',$draft['manualModels'],true);
            $this->editorField('modelManufacturer','Manufacturer (for manual identifiers)',$draft['modelManufacturer']);
            echo '<p class="col-12 form-text mb-0">Use S7010 (Exact), S7010* (Prefix), *S7010 (Suffix) or *S7010* (Contains). Wildcards require at least four literal characters. Manufacturer is inferred from selected models or this type when unambiguous.</p>';
            $this->editorField('description','Description',$draft['description'] ?? $current['description'],true);
            $needsReview = trim($draft['manualModels']) !== '';
            foreach ($models as $model) { if (in_array($model['token'],$draft['models'],true) && $model['review']) { $needsReview = true; } }
            echo '<div class="col-12" id="asset-manufacturer-review"' . ($needsReview || isset($this->modelErrors['reviewModels']) ? '' : ' hidden') . '>'
                . '<p class="form-text mb-1" id="asset-review-reason">Manual identifiers and selected cross-manufacturer model codes require an explicit manufacturer/model review.</p>'
                . '<div class="form-check"><input class="form-check-input' . (isset($this->modelErrors['reviewModels']) ? ' is-invalid' : '')
                . '" id="asset-editor-reviewModels" type="checkbox" name="reviewModels" value="yes" aria-describedby="asset-review-reason"'
                . ($draft['reviewModels'] === 'yes' ? ' checked' : '') . ($needsReview ? ' required' : '') . '>'
                . '<label class="form-check-label" for="asset-editor-reviewModels">I reviewed the manufacturer/model pairs for cross-manufacturer identifiers or manually entered models.</label>'
                . (isset($this->modelErrors['reviewModels']) ? '<div class="invalid-feedback">' . self::e($this->modelErrors['reviewModels']) . '</div>' : '') . '</div></div>';
            echo '</div></fieldset>';
            if ($pending) { $this->renderModelPreview($pending); }
            else {
                echo '<p class="form-text my-1">Exact-only changes save after validation. Wildcard changes require a read-only preview and confirmation.</p>'
                    . '<div class="d-flex flex-wrap gap-2 mt-2"><button type="submit" class="btn btn-primary">Review Changes</button>'
                    . '<button type="button" class="btn btn-default" data-asset-close-editor>Close editor</button></div>';
            }
            echo '</div></section></div>';
            echo '<datalist id="asset-type-codes">';
            foreach ($types as $type) { echo '<option value="' . self::e($type['code']) . '">' . self::e($type['alias']) . '</option>'; }
            echo '</datalist><datalist id="asset-manufacturer-names">';
            foreach ($catalog['manufacturers'] as $vendor) { foreach ($vendor['names'] as $name) { echo '<option value="' . self::e($name) . '"></option>'; } }
            echo '</datalist>';
        }
        echo '<div class="' . ($manage ? 'col-12' : '') . '"><section class="card mb-2"><div class="card-header"><h3 class="card-title">Detected hardware models</h3></div><div class="card-body p-2">';
        echo '<p class="form-text mb-1">Registered hosts in your scope with one inventory record. Incomplete entries remain unavailable for assignment.</p>';
        if ($manage) {
            echo '<div class="d-flex flex-wrap align-items-center gap-2 mb-2"><button type="button" class="btn btn-default btn-sm" data-asset-open-editor>Assign selected models</button>'
                . '<div class="d-flex flex-wrap align-items-center gap-2 mw-100"><label for="asset-editor-type" class="form-label small mb-0">Device type</label>'
                . '<select id="asset-editor-type" class="form-select form-select-sm w-auto mw-100 pe-5 text-truncate"' . ($pending ? ' disabled' : '') . '><option value="">Create new device type</option>';
            foreach ($types as $type) { echo '<option value="' . self::e($type['code']) . '"' . ($type['code'] === $draft['code'] ? ' selected' : '') . '>' . self::e($type['code'] . ' — ' . $type['alias']) . '</option>'; }
            echo '</select></div><span id="asset-model-selection" class="small" role="status">Selections persist across search and pages.</span></div>';
        }
        echo '<table id="asset-model-table" class="table table-sm table-striped table-hover align-middle"><thead><tr>'
            . ($manage ? '<th scope="col" data-model-select>Select</th>' : '') . '<th scope="col">Hardware Model</th><th scope="col">Manufacturer</th><th scope="col">Registered hosts</th><th scope="col">Internal Device Type</th><th scope="col">Model Alias</th><th scope="col">Assignment status</th><th scope="col">Matching rule</th>'
            . ($manage ? '<th scope="col" data-prefix-action>Prefix action</th>' : '') . '</tr></thead><tbody>';
        $aliases = array_column($catalog['types'],'alias','code');
        foreach ($models as $model) {
            $status = !$model['available'] ? 'Review required: missing or unsupported manufacturer/model' : ($model['review'] ? 'Review required: model occurs under multiple manufacturers'
                : (['matched'=>'Mapped','unmatched'=>'Not mapped','ambiguous'=>'Ambiguous match'][$model['status']] ?? $model['status']));
            echo '<tr>';
            if ($manage) { echo '<td><input class="form-check-input" type="checkbox" name="models[]" value="' . self::e($model['token'])
                . '" data-review="' . ($model['review'] ? '1' : '0') . '" data-unavailable="' . ($model['available'] ? '0' : '1') . '" data-model="' . self::e($model['model']) . '" data-manufacturer="' . self::e($model['manufacturer']) . '"'
                . ($model['available'] && !$pending ? '' : ' disabled') . (in_array($model['token'],$draft['models'],true) ? ' checked' : '')
                . ' aria-label="Select ' . self::e($model['manufacturer'] . ' / ' . $model['model']) . '"></td>'; }
            echo '<td class="fw-semibold">' . self::e($model['model']) . '</td><td>' . self::e($model['manufacturer']) . '</td><td>' . (int)$model['hostCount'] . '</td><td>' . self::e($model['type'])
                . '</td><td>' . self::e($aliases[$model['type']] ?? '') . '</td><td>' . self::status($status,$model['review'] || !$model['available'] ? 'warning' : 'secondary') . '</td><td>';
            foreach ($model['rules'] as $rule) { echo '<div>' . self::e(ModelMatcher::notation($rule) . ' (' . $rule['mode'] . ')') . '</div>'; }
            echo '</td>';
            if ($manage) { echo '<td>' . ($model['available'] ? '<button type="button" class="btn btn-default btn-sm" data-asset-prefix-model="' . self::e($model['model'])
                . '" data-asset-prefix-manufacturer="' . self::e($model['manufacturer']) . '"' . ($pending ? ' disabled' : '') . '>Prepare prefix</button>' : '') . '</td>'; }
            echo '</tr>';
        }
        echo '</tbody></table></div></section></div>';
        if ($manage) {
            echo '</form><details class="mb-2"><summary>Advanced: manufacturer aliases and alternate inventory fields</summary><div class="mt-2">';
            $this->renderCatalog($catalog,$revision);
            echo '</div></details>';
        }
    }

    private function editorField(string $name, string $label, string $value, bool $multiline = false, bool $required = false, bool $readonly = false): void
    {
        $id = 'asset-editor-' . $name; $error = $this->modelErrors[$name] ?? '';
        echo '<div class="form-group col-12 col-md-6"><label class="form-label mb-1" for="' . $id . '">' . self::e($label) . '</label>';
        $attributes = ' id="' . $id . '" name="' . $name . '" class="form-control' . ($error ? ' is-invalid' : '') . '"'
            . ($required ? ' required' : '') . ($readonly ? ' readonly' : '') . ($error ? ' aria-invalid="true" aria-describedby="' . $id . '-error"' : '');
        if (in_array($name,['expectedRamGiB','expectedDiskGB'],true)) { $attributes .= ' type="number" min="0.001" max="999999999.999" step="0.001" inputmode="decimal"'; }
        if ($multiline) { echo '<textarea' . $attributes . ' rows="2">' . self::e($value) . '</textarea>'; }
        else { echo '<input' . $attributes . ' value="' . self::e($value) . '"' . ($name === 'code' ? ' list="asset-type-codes"' : ($name === 'modelManufacturer' ? ' list="asset-manufacturer-names"' : '')) . '>'; }
        if ($error) { echo '<div class="invalid-feedback" id="' . $id . '-error">' . self::e($error) . '</div>'; }
        echo '</div>';
    }

    private function editorErrors(): void
    {
        echo '<div id="asset-type-errors" class="alert alert-danger" role="alert" tabindex="-1"' . ($this->modelErrors ? '' : ' hidden') . '><p class="fw-semibold mb-1">Review the device type changes</p><ul class="mb-0">';
        foreach ($this->modelErrors as $key=>$error) {
            $target = $key === 'models' ? 'asset-model-table' : ($key === 'form' ? 'asset-type-editor' : 'asset-editor-' . $key);
            echo '<li><a href="#' . self::e($target) . '">' . self::e($error) . '</a></li>';
        }
        echo '</ul></div>';
    }

    private function editorAssociation(array $rule, array $draft): void
    {
        $index = (string)$rule['index'];
        echo '<div class="border-bottom py-1 small"><strong>' . self::e($rule['identifier']) . '</strong> — ' . self::e(ucfirst($rule['mode']))
            . ' <span class="text-muted">(' . self::e($rule['manufacturer']) . ')</span> <label class="ms-2"><input class="form-check-input" type="checkbox" name="removeAssociations[]" value="'
            . $index . '"' . (in_array($index,$draft['removeAssociations'],true) ? ' checked' : '') . '> Remove association</label>';
        if ($rule['mode'] === 'exact') { echo ' <label class="ms-2"><input class="form-check-input" type="checkbox" name="convertAssociations[]" value="'
            . $index . '"' . (in_array($index,$draft['convertAssociations'],true) ? ' checked' : '') . '> Convert to prefix</label>'; }
        echo '</div>';
    }

    private function modelPreview(Repository $repository, int $revision): ?array
    {
        $pending = $_SESSION['asset_models'] ?? null;
        if (!$pending) { return null; }
        if ($pending['revision'] !== $revision || time() - $pending['time'] > 900) {
            unset($_SESSION['asset_models']);
            $this->modelErrors['form'] = 'Model preview expired or configuration changed. Review Changes again.';
            return null;
        }
        try {
            $fresh = $repository->previewModels(...array_merge([$pending['revision']], $pending['arguments'], [$pending['description'] ?? null, $pending['capacities'] ?? []]));
            if (!hash_equals($pending['digest'], ModelMappings::digest($fresh))) { throw new \RuntimeException('Changed preview'); }
        } catch (\Throwable $changed) {
            unset($_SESSION['asset_models']);
            $this->modelErrors['form'] = 'Model preview scope, inventory or configuration changed. Review Changes again.';
            return null;
        }
        return $pending;
    }

    private function renderModelPreview(array $pending): void
    {
        $plan = $pending['plan'];
        echo '<section class="border-top pt-2 mt-2" id="asset-prefix-preview" aria-label="Mapping preview"><h4 class="h6">Mapping preview — not saved</h4>';
        foreach ($plan['catalog']['types'] as $type) {
            if ($type['code'] === $pending['arguments'][0]) {
                echo '<p><strong>' . self::e($type['code']) . '</strong> — ' . self::e($type['alias']) . '</p>';
            }
        }
        echo '<p class="form-text">Counts include only registered hosts in your scope. This preview evaluates manufacturer and hardware model with the existing matcher. '
            . 'Alternate SMBIOS fields can affect individual hosts. Existing host tags are preserved; future inventoried models may also match these wildcard rules.</p><ul>';
        foreach ($plan['changes'] as $change) {
            $rule = $change['rule']; $manufacturer = $rule['manufacturer'];
            foreach ($plan['catalog']['manufacturers'] as $vendor) { if ($vendor['id'] === $rule['manufacturer']) { $manufacturer = implode(' / ', $vendor['names']); } }
            echo '<li>' . self::e($change['action'] . ': ' . $manufacturer . ' / ' . ModelMatcher::notation($rule) . ' (' . $rule['mode'] . ') → ' . $rule['type']) . '</li>';
        }
        echo '</ul>';
        if (!$plan['rows']) { echo '<p>No currently inventoried hardware models match these wildcard rules. Future inventory may match.</p>'; }
        else {
            echo '<div class="table-responsive"><table id="asset-prefix-preview-table" class="table table-striped table-hover"><thead><tr>'
                . '<th>Rule</th><th>Manufacturer</th><th>Hardware Model</th><th>Registered hosts</th><th>Before</th><th>After</th><th>Result</th></tr></thead><tbody>';
            foreach ($plan['rows'] as $row) {
                echo '<tr><td>' . self::e(implode(', ', $row['rules'])) . '</td>';
                foreach (['manufacturer','model','hostCount','before','after','status'] as $key) { echo '<td>' . self::e($row[$key]) . '</td>'; }
                echo '</tr>';
            }
            echo '</tbody></table></div>';
        }
        if ($plan['blocked']) {
            echo '<div class="alert alert-warning">Conflicting assignments prevent saving this preview. Resolve the associations and preview again.<ul>';
            foreach ($plan['conflicts'] as $conflict) { echo '<li>' . self::e($conflict['pattern'] . ' → ' . $conflict['type']) . '</li>'; }
            echo '</ul></div>';
        } else {
            echo '<input type="hidden" name="modelToken" value="' . self::e($pending['token']) . '">'
                . '<label class="col-12"><input type="checkbox" id="asset-editor-confirmPrefixes" class="form-check-input'
                . (isset($this->modelErrors['confirmPrefixes']) ? ' is-invalid" aria-invalid="true" aria-describedby="asset-prefix-confirm-error' : '')
                . '" name="confirmPrefixes" value="yes" required> '
                . 'I reviewed these associations and model counts, including matches for future inventory.</label>';
            if (isset($this->modelErrors['confirmPrefixes'])) { echo '<div class="invalid-feedback d-block" id="asset-prefix-confirm-error">' . self::e($this->modelErrors['confirmPrefixes']) . '</div>'; }
        }
        echo '<div class="d-flex flex-wrap gap-2 mt-2">';
        if (!$plan['blocked']) { echo '<button class="btn btn-primary" type="submit">Confirm and Save</button>'; }
        echo '<button type="submit" class="btn btn-default" name="action" value="cancelModels" data-asset-model-action="cancelModels" formnovalidate>Back to Editing</button></div></section>';
    }

    private function renderPreview(int $revision): void
    {
        $preview = $_SESSION['asset_preview'] ?? null;
        if (!$preview) {
            return;
        }
        echo '<h4 class="h6">Reconciliation preview</h4><p class="form-text">Only rows with a different recognized target can be selected. Protected values need explicit overwrite authorization.</p>';
        $this->form('apply', $revision);
        echo '<input type="hidden" name="previewToken" value="' . self::e($preview['token']) . '"><div class="col-12 table-responsive"><table class="table table-striped table-hover align-middle"><thead><tr><th scope="col">Select</th><th scope="col">Host</th><th scope="col">Current type</th><th scope="col">Proposed type</th><th scope="col">Status</th></tr></thead><tbody>';
        $actionable = 0;
        foreach ($preview['rows'] as $item) {
            $p = $item['proposal'];
            $actionable += $p['change'] ? 1 : 0;
            echo '<tr><td>';
            if ($p['change']) {
                echo '<input type="checkbox" class="form-check-input" name="selected[]" value="' . (int)$item['hostID']
                    . '" aria-label="Select change for ' . self::e($item['name']) . '">';
            } else { echo '<span class="text-muted">—</span>'; }
            echo '</td><td>' . self::e($item['name']) . '</td><td class="font-monospace">' . self::e($p['current'])
                . '</td><td class="font-monospace">' . ($p['change'] ? self::e($p['target']) : '—')
                . '</td><td>' . self::status(self::proposalStatus($p), $p['protected'] ? 'warning' : 'secondary') . '</td></tr>';
        }
        echo '</tbody></table></div><label class="col-12"><input class="form-check-input" type="checkbox" name="overwrite" value="yes"> Authorize replacement of existing device types for selected hosts</label> '
            . '<div class="col-12"><button type="submit" class="btn btn-primary"' . (!$actionable ? ' disabled' : '')
            . '>Apply selected changes</button>' . (!$actionable ? '<span class="ms-2 form-text">No changes available.</span>' : '') . '</div></form>';
    }

    private function renderCatalog(array $catalog, int $revision): void
    {
        echo '<h3>Manufacturers</h3><p>Use a stable manufacturer key. Separate aliases with semicolons; edit the list to remove aliases.</p>';
        foreach (array_merge($catalog['manufacturers'], [['id' => '', 'names' => []]]) as $manufacturer) {
            $this->form('manufacturer', $revision);
            $this->field('manufacturer', 'Manufacturer key', $manufacturer['id']);
            $this->field('names', 'Aliases', implode('; ', $manufacturer['names']));
            echo '<div class="col-12"><button type="submit" class="btn btn-primary">Save aliases</button></div></form>';
        }
        echo '<h3>Model rules</h3>';
        foreach ($catalog['rules'] as $index => $rule) {
            $this->form('removeRule', $revision);
            echo '<input type="hidden" name="ruleIndex" value="' . $index . '"><div class="col-12 col-md-9 text-break">' . self::e(implode(' / ', $rule))
                . '</div><div class="col-12 col-md-3"><button type="submit" class="btn btn-default">Remove rule</button></div></form>';
        }
        $this->form('rule', $revision);
        $this->field('manufacturer', 'Manufacturer key');
        $this->field('code', 'Internal type code');
        $this->field('pattern', 'Model identifier');
        echo '<label class="col-12 col-md-6">Source <select class="form-select pe-5 mt-2" name="source"><option>sysproduct</option><option>sysversion</option><option>mbproductname</option></select></label>'
            . '<label class="col-12 col-md-6">Match <select class="form-select pe-5 mt-2" name="mode"><option>exact</option><option>prefix</option><option>suffix</option><option>contains</option></select></label>'
            . '<div class="col-12"><button type="submit" class="btn btn-primary">Add rule</button></div></form>';
    }
}
