<?php

declare(strict_types=1);

/**
 * Per-element font settings for the local price checker.
 *
 * Usage: php light-portal/scripts/test-price-checker-fonts.php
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
use LightPortal\PriceCheckerFonts;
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

try {
    LocalSettingsStore::save([
        'branches' => [
            [
                'id' => 'branch-1',
                'name' => 'فرع المزة',
                'price_display' => 'both',
                'store_guids' => [],
            ],
        ],
        'price_checker' => [
            'enabled' => true,
            'page_title_ar' => 'فاحص الأسعار',
            'fonts' => [
                'product_name' => ['family' => 'Tahoma', 'size' => '42'],
                'syp_unit_price' => ['family' => 'Arial', 'size' => '64'],
                'syp_pack_price' => ['family' => 'Cairo', 'size' => '36'],
                'usd_unit_price' => ['family' => 'Segoe UI', 'size' => '58'],
                'usd_pack_price' => ['family' => 'not-a-font', 'size' => '400'],
                'unknown_part' => ['family' => 'Arial', 'size' => '20'],
            ],
        ],
    ]);

    $fonts = PriceCheckerFonts::normalize(LocalSettingsStore::all()['price_checker']['fonts'] ?? []);
    $assert(($fonts['product_name']['family'] ?? '') === 'Tahoma', 'product name keeps its font');
    $assert(($fonts['product_name']['size'] ?? 0) === 42, 'product name keeps its size');
    $assert(($fonts['syp_unit_price']['size'] ?? 0) === 64, 'Syrian unit price keeps its size');
    $assert(($fonts['syp_pack_price']['family'] ?? '') === 'Cairo', 'Syrian pack price keeps its font');
    $assert(($fonts['usd_unit_price']['family'] ?? '') === 'Segoe UI', 'dollar unit price keeps its font');
    $assert(($fonts['usd_pack_price']['family'] ?? 'x') === '', 'unknown font is rejected');
    $assert(($fonts['usd_pack_price']['size'] ?? -1) === 0, 'out-of-range size falls back to automatic');
    $assert(!isset($fonts['unknown_part']), 'unknown screen part is ignored');
    $assert(($fonts['product_barcode']['family'] ?? 'x') === '' && ($fonts['product_barcode']['size'] ?? -1) === 0, 'untouched parts stay automatic');

    $css = PriceCheckerFonts::css($fonts);
    $assert(str_contains($css, '#product-badge-name{font-family:"Tahoma", Tahoma, sans-serif !important;font-size:42px !important}'), 'name rule is emitted');
    $assert(str_contains($css, '#price-sp-unit{font-family:"Arial", Tahoma, sans-serif !important;font-size:64px !important}'), 'Syrian unit price rule is emitted');
    $assert(str_contains($css, '#price-sp-box{'), 'Syrian pack price rule is emitted');
    $assert(str_contains($css, '#price-usd-unit{'), 'dollar unit price rule is emitted');
    $assert(!str_contains($css, '#price-usd-box{'), 'automatic dollar pack price is not overridden');
    $assert(str_contains($css, '#state-product .pc-product-header{'), 'custom name size lets the header grow');
    $assert(PriceCheckerFonts::stylesheetUrl($fonts) !== '', 'Cairo loads its stylesheet');

    LocalSettingsStore::save([
        'price_checker' => [
            'page_title_ar' => 'فاحص الأسعار',
        ],
    ]);
    $kept = PriceCheckerFonts::normalize(LocalSettingsStore::all()['price_checker']['fonts'] ?? []);
    $assert(($kept['product_name']['size'] ?? 0) === 42, 'saving other settings keeps the font choices');

    $config = PriceCheckerService::config();
    $assert(($config['fonts']['syp_unit_price']['family'] ?? '') === 'Arial', 'kiosk config exposes the font choices');

    $xml = (string) file_get_contents($settingsPath);
    $assert(str_contains($xml, 'key="product_name"'), 'font choices are stored in the local XML file');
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
