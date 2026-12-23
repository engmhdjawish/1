<?php

declare(strict_types=1);

/**
 * Price-checker branch price modes and migration wiring.
 *
 * Usage: php portal/scripts/test-price-checker-branches.php
 */

$root = dirname(__DIR__);
require $root . '/src/Services/PriceCheckerBranchService.php';

use Portal\Services\PriceCheckerBranchService;

$failed = 0;
$assert = static function (bool $ok, string $message) use (&$failed): void {
    if ($ok) {
        echo "OK  {$message}\n";
        return;
    }
    $failed++;
    echo "FAIL  {$message}\n";
};

$assert(PriceCheckerBranchService::normalizePriceDisplay('syp') === 'syp', 'Syrian price mode');
$assert(PriceCheckerBranchService::normalizePriceDisplay('USD') === 'usd', 'dollar price mode');
$assert(PriceCheckerBranchService::normalizePriceDisplay('both') === 'both', 'both prices mode');
$assert(PriceCheckerBranchService::normalizePriceDisplay('eur') === 'both', 'unknown mode falls back to both');

$migration = dirname(__DIR__, 2) . '/docs/portal-migrations/033-price-checker-branches.sql';
$sql = is_file($migration) ? (string) file_get_contents($migration) : '';
$assert(str_contains($sql, 'price_checker_branches'), 'migration creates branch table');
$assert(str_contains($sql, "price_display IN ('syp', 'usd', 'both')"), 'migration limits price display choices');

$runner = (string) file_get_contents($root . '/scripts/run-migrations.php');
$assert(str_contains($runner, '033-price-checker-branches.sql'), 'migration runner includes branch table');

$kiosk = (string) file_get_contents($root . '/views/price-checker-kiosk.php');
$assert(str_contains($kiosk, 'priceDisplay'), 'kiosk receives the branch price display');
$assert(str_contains($kiosk, 'price-card-usd'), 'kiosk still has the dollar card');

$js = (string) file_get_contents($root . '/public/assets/price-checker.js');
$assert(str_contains($js, 'SHOW_SYP'), 'kiosk script hides Syrian price when the branch asks');
$assert(str_contains($js, 'SHOW_USD'), 'kiosk script hides dollar price when the branch asks');

$service = (string) file_get_contents($root . '/src/Services/PriceCheckerService.php');
$assert(str_contains($service, 'withBranchQuantity'), 'portal lookup keeps branch warehouse quantity');
$assert(!str_contains($service, "\$query['storeGuids'] = implode(',', \$storeGuids);"), 'portal barcode lookup is not limited to in-stock branch warehouses');

exit($failed === 0 ? 0 : 1);
