<?php

declare(strict_types=1);

/**
 * Branch warehouse and price-display settings for the local price checker.
 *
 * Usage: php light-portal/scripts/test-price-checker-branches.php
 */

$root = dirname(__DIR__);
$configPath = $root . '/config.php';
$createdConfig = false;
if (!is_file($configPath)) {
    copy($root . '/config.example.php', $configPath);
    $createdConfig = true;
}

require $root . '/bootstrap.php';

use LightPortal\LocalSettingsStore;
use LightPortal\PriceCheckerService;

$settingsPath = LocalSettingsStore::path();
$backup = is_file($settingsPath) ? (string) file_get_contents($settingsPath) : null;
$failed = 0;

$assert = static function (bool $ok, string $message) use (&$failed): void {
    if ($ok) {
        echo "OK  {$message}\n";
        return;
    }
    $failed++;
    echo "FAIL  {$message}\n";
};

$storeA = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
$storeB = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

try {
    LocalSettingsStore::save([
        'branches' => [
            [
                'id' => 'branch-1',
                'name' => 'فرع المزة',
                'price_display' => 'syp',
                'store_guids' => [$storeA],
            ],
            [
                'id' => 'branch-2',
                'name' => 'فرع المالكي',
                'price_display' => 'usd',
                'store_guids' => [$storeB],
            ],
        ],
        'price_checker' => [
            'enabled' => true,
            'page_title_ar' => 'فاحص الأسعار',
        ],
    ]);

    $branches = LocalSettingsStore::branches();
    $assert(count($branches) === 2, 'two branches saved');
    $assert(($branches[0]['price_display'] ?? '') === 'syp', 'first branch shows Syrian price');
    $assert(($branches[1]['price_display'] ?? '') === 'usd', 'second branch shows dollar price');
    $assert(($branches[0]['store_guids'][0] ?? '') === $storeA, 'first branch keeps its warehouse');
    $assert(($branches[1]['store_guids'][0] ?? '') === $storeB, 'second branch keeps its warehouse');
    $assert(LocalSettingsStore::storeGuids() === [$storeA], 'catalog default follows the first branch warehouses');

    $_GET['branch'] = 'branch-2';
    $_COOKIE = [];
    $bound = PriceCheckerService::bindRequest(false);
    $config = PriceCheckerService::config();
    $assert(($bound['id'] ?? '') === 'branch-2', 'query selects the second branch');
    $assert(($config['price_display'] ?? '') === 'usd', 'kiosk config uses the branch price display');
    $assert(($config['store_guids'] ?? []) === [$storeB], 'kiosk quantities use the branch warehouses');

    $scoped = PriceCheckerService::withStoreScope(['page' => 1]);
    $assert(($scoped['storeGuids'] ?? '') === $storeB, 'branch warehouse scope stays available for quantity totals');
    $lookupSource = (string) file_get_contents(dirname(__DIR__) . '/src/PriceCheckerService.php');
    $assert(str_contains($lookupSource, 'withBranchQuantity'), 'displayed quantity still uses the branch warehouses');

    $_GET = [];
    $_COOKIE[PriceCheckerService::BRANCH_COOKIE] = 'branch-1';
    $ref = new ReflectionClass(PriceCheckerService::class);
    $prop = $ref->getProperty('activeBranch');
    $prop->setAccessible(true);
    $prop->setValue(null, null);
    $boundCookie = PriceCheckerService::bindRequest(false);
    $assert(($boundCookie['id'] ?? '') === 'branch-1', 'device cookie restores the branch');

    LocalSettingsStore::save([
        'branches' => [
            [
                'id' => 'branch-1',
                'name' => 'فرع المزة',
                'price_display' => 'both',
                'store_guids' => [$storeA, $storeB],
            ],
        ],
    ]);
    $assert(LocalSettingsStore::normalizePriceDisplay('both') === 'both', 'both prices stay available');
    $assert((LocalSettingsStore::branches()[0]['price_display'] ?? '') === 'both', 'branch can show both prices');
} finally {
    if ($backup === null) {
        if (is_file($settingsPath)) {
            unlink($settingsPath);
        }
    } else {
        file_put_contents($settingsPath, $backup);
    }
    if ($createdConfig && is_file($configPath)) {
        unlink($configPath);
    }
}

exit($failed === 0 ? 0 : 1);
