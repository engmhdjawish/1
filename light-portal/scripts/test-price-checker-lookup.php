<?php

declare(strict_types=1);

/**
 * Price-checker lookup matches barcode, extra barcodes, and material code.
 *
 * Usage: php light-portal/scripts/test-price-checker-lookup.php
 */

$root = dirname(__DIR__);
$configPath = $root . '/config.php';
$createdConfig = false;
if (!is_file($configPath)) {
    copy($root . '/config.example.php', $configPath);
    $createdConfig = true;
}

require $root . '/bootstrap.php';

use LightPortal\PriceCheckerService;

$failed = 0;
$assert = static function (bool $ok, string $message) use (&$failed): void {
    if ($ok) {
        echo "OK  {$message}\n";
        return;
    }
    $failed++;
    echo "FAIL  {$message}\n";
};

$pick = new ReflectionMethod(PriceCheckerService::class, 'pickMaterial');
$pick->setAccessible(true);

$items = [
    [
        'name' => 'مادة برقم قريب',
        'materialCode' => '1001',
        'barcode' => '6281000001001',
    ],
    [
        'name' => 'حليب',
        'materialCode' => '100',
        'barcode' => '6281000000100',
        'barcode2' => '200100',
    ],
];

try {
    $byCode = $pick->invoke(null, $items, '100');
    $assert(is_array($byCode) && ($byCode['name'] ?? '') === 'حليب', 'material number matches exactly');

    $byBarcode = $pick->invoke(null, $items, '6281000000100');
    $assert(is_array($byBarcode) && ($byBarcode['materialCode'] ?? '') === '100', 'primary barcode matches');

    $bySecond = $pick->invoke(null, $items, '200100');
    $assert(is_array($bySecond) && ($bySecond['name'] ?? '') === 'حليب', 'second barcode matches');

    $partial = $pick->invoke(null, $items, '10');
    $assert($partial === null, 'partial number does not pick a nearby material');

    $source = (string) file_get_contents($root . '/src/PriceCheckerService.php');
    $assert(str_contains($source, 'Price lookup must find the material even when the branch warehouses'), 'lookup is not limited to in-stock branch warehouses');
    $searchStart = strpos($source, 'function searchMaterials');
    $searchEnd = strpos($source, 'function lookupByGuid');
    $searchBody = ($searchStart !== false && $searchEnd !== false) ? substr($source, $searchStart, $searchEnd - $searchStart) : '';
    $assert($searchBody !== '' && !str_contains($searchBody, 'withStoreScope'), 'name and code search is not limited to in-stock branch warehouses');
    $assert(str_contains($source, 'withBranchQuantity'), 'shown quantity still comes from the branch warehouses');
} finally {
    if ($createdConfig && is_file($configPath)) {
        unlink($configPath);
    }
}

exit($failed === 0 ? 0 : 1);
