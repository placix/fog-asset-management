<?php
ob_start();
require __DIR__ . '/page-actions.php';
class AssetQueryStatement extends PDOStatement
{
    private $queries;
    protected function __construct(array &$queries) { $this->queries = &$queries; }
    public function execute(?array $params = null): bool
    {
        $this->queries[] = $this->queryString;
        return parent::execute($params);
    }
}
$queries = [];
$db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [AssetQueryStatement::class, [&$queries]]);
foreach (['assets','transfer'] as $view) {
    $queries = [];
    $_SERVER['REQUEST_METHOD'] = 'GET'; $_GET = ['view'=>$view];
    ob_start(); $page->index(); $html = ob_get_clean();
    foreach (['assetManufacturer','assetType','assetRule'] as $table) {
        $reads = count(array_filter($queries, static function ($sql) use ($table) {
            return strpos($sql, 'SELECT * FROM ' . $table . ' ORDER BY') === 0;
        }));
        verify($reads === ($view === 'assets' ? 1 : 0), $view . ' avoids unneeded catalog reads');
    }
    verify(strpos($html,$view === 'assets' ? 'asset-data-table' : 'Import Configuration') !== false,
        'query reduction preserves the requested workflow');
}
ob_end_clean();
echo "Page catalog query budget passed (three redundant SELECTs removed per Assets/Transfer page).\n";
