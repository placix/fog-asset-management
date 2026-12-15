<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use FOG\Plugins\AssetManagement\Util\Configuration;
use FOG\Plugins\AssetManagement\Util\ModelMatcher;

$example = file_get_contents(__DIR__ . '/../examples/lenovo-thinkpads.json');
$catalog = Configuration::decode($example);
$matcher = new ModelMatcher($catalog);
foreach (['20L9001YSP' => 'T580', '20LAS07R00' => 'T580', '20N4002VGE' => 'T590',
          '20N5S4430H' => 'T590'] as $identifier => $expected) {
    $result = $matcher->match(['sysman' => ' lenovo ', 'sysproduct' => $identifier]);
    verify(($result['internal_type'] ?? null) === $expected, $identifier . ' resolves to ' . $expected);
}
verify($matcher->match(['sysman' => 'Different Vendor', 'sysproduct' => '20L9001YSP'])['status']
    === 'unmatched', 'a copied MTM under a different manufacturer remains unmatched');
verify(Configuration::decode(Configuration::encode($catalog)) === $catalog, 'example export round-trips');
