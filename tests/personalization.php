<?php
/** Isolated Studio Dock checks with no database or shop configuration. */
require_once __DIR__ . '/../includes/product-personalization.php';

$dock = ['slug' => 'studio-dock-personalized-desk-organizer', 'sku' => 'GGS-SD-PLA-CF-BLK'];
$limit = ggs_product_personalization_limit($dock);
$checks = [
    $limit === 10,
    ggs_product_personalization_limit(['sku' => $dock['sku']]) === 10,
    ggs_product_personalization_limit(['slug' => 'media-dock-organizer']) === 0,
    ggs_product_personalization_name(null, $limit) === null,
    ggs_product_personalization_name(['Ana'], $limit) === null,
    ggs_product_personalization_name('   ', $limit) === null,
    ggs_product_personalization_name('12345678901', $limit) === null,
    ggs_product_personalization_name('Ștefănel12', $limit) === 'Ștefănel12',
    ggs_product_personalization_name('  GoMeZ  ', $limit) === 'GoMeZ',
    ggs_product_personalization_name("Ana\tMaria", $limit) === null,
    ggs_product_personalization_name('Ana', 0) === null,
];
foreach ($checks as $index => $passed) {
    if (!$passed) throw new RuntimeException('Personalization regression: check ' . ($index + 1));
}
echo 'PASS: ' . count($checks) . " product personalization checks.\n";
