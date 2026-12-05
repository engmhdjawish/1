<?php

declare(strict_types=1);

use LightPortal\CartService;
use LightPortal\PricePreference;

function h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function format_money(?float $amount, bool $show = true): string
{
    if (!$show || $amount === null || $amount <= 0) {
        return '';
    }
    if ($amount >= 1000) {
        return number_format($amount, 0, '.', ',');
    }

    return rtrim(rtrim(number_format($amount, 2, '.', ','), '0'), '.');
}

function format_packaging(float $value): string
{
    return format_packages_display($value);
}

function format_packages_display(float $qty): string
{
    if ($qty <= 0) {
        return '0';
    }
    if (abs($qty - round($qty)) < 0.0001) {
        return number_format(round($qty), 0, '.', ',');
    }

    return rtrim(rtrim(number_format($qty, 2, '.', ','), '0'), '.');
}

/** @param array<string, mixed> $item */
function packages_available_display(array $item): float
{
    return max(0.0, (float) ($item['packagesAvailable'] ?? 0));
}

/**
 * Build store.php query. Empty isAvailable/hasImage are kept so clearing
 * defaults does not resurrect server-side defaults.
 *
 * @param array<string, string|list<string>> $params
 */
function store_url(array $params = []): string
{
    $preserveEmpty = ['isAvailable' => true, 'hasImage' => true];
    $query = [];
    foreach ($params as $key => $value) {
        if (is_array($value)) {
            foreach ($value as $item) {
                $item = trim((string) $item);
                if ($item !== '') {
                    $query[] = rawurlencode((string) $key) . '[]=' . rawurlencode($item);
                }
            }
            continue;
        }
        $value = trim((string) $value);
        if ($value !== '' || isset($preserveEmpty[$key])) {
            $query[] = rawurlencode((string) $key) . '=' . rawurlencode($value);
        }
    }

    return 'store.php' . ($query !== [] ? '?' . implode('&', $query) : '');
}

/** @param array<string, mixed> $item @param array<string, mixed> $displayOptions */
function product_preview_payload(array $item, array $displayOptions, float $cartQty = 0.0): array
{
    $priceMode = (string) ($displayOptions['price_mode'] ?? PricePreference::current());
    $showPrice = (bool) ($displayOptions['show_price'] ?? true);
    $showPriceSyp = $showPrice && in_array($priceMode, ['both', 'syp'], true);
    $showPriceUsd = $showPrice && in_array($priceMode, ['both', 'usd'], true);
    $packaging = max(1.0, (float) ($item['packaging'] ?? 1));
    $thumb = (string) ($item['imageUrl'] ?? '');
    $zoom = $thumb !== '' ? str_replace('thumb=1', 'thumb=0', $thumb) : '';

    return [
        'guid' => (string) ($item['materialGuid'] ?? ''),
        'name' => (string) ($item['name'] ?? ''),
        'code' => (string) ($item['materialCode'] ?? ''),
        'manufacturer' => (string) ($item['manufacturer'] ?? ''),
        'materialType' => (string) ($item['materialType'] ?? ''),
        'sizeRange' => (string) ($item['sizeRange'] ?? ''),
        'unavailable' => empty($item['isAvailable']),
        'unavailableLabel' => 'غير متوفر',
        'thumbUrl' => $thumb,
        'zoomUrl' => $zoom,
        'detailUrl' => '',
        'showPrice' => $showPrice,
        'showPriceSyp' => $showPriceSyp,
        'showPriceUsd' => $showPriceUsd,
        'showQuantity' => (bool) ($displayOptions['show_quantity'] ?? true),
        'packagesAvailable' => (float) ($item['packagesAvailable'] ?? 0),
        'packagesAvailableLabel' => format_packages_display((float) ($item['packagesAvailable'] ?? 0)),
        'packaging' => $packaging,
        'packagingLabel' => format_packaging($packaging) . ' ' . ($item['primaryUnit'] ?? 'قطعة') . ' / ' . ($item['packageUnit'] ?? 'طرد'),
        'primaryUnit' => (string) ($item['primaryUnit'] ?? 'قطعة'),
        'packageUnit' => (string) ($item['packageUnit'] ?? 'طرد'),
        'hasOffer' => false,
        'offerBadge' => '',
        'unitSaleSp' => (float) ($item['unitSalePriceSyp'] ?? 0),
        'unitSaleUsd' => (float) ($item['unitSalePriceUsd'] ?? 0),
        'packageSaleSp' => (float) ($item['packageSalePriceSyp'] ?? 0),
        'packageSaleUsd' => (float) ($item['packageSalePriceUsd'] ?? 0),
        'originalUnitSp' => 0,
        'originalUnitUsd' => 0,
        'originalPackSp' => 0,
        'originalPackUsd' => 0,
        'allowCart' => (bool) ($displayOptions['allow_cart'] ?? true) && !empty($item['isAvailable']),
        'cartQty' => max(0.0, $cartQty),
        'qtyMin' => 1,
        'qtyStep' => 1,
        'defaultQty' => 1,
        'effectiveMax' => null,
        'atLimit' => false,
        'partialPackage' => false,
        'maxPackages' => null,
        'maxLabel' => null,
    ];
}

/** @return array<string, float> */
function cart_qty_map(): array
{
    $map = [];
    foreach (CartService::items() as $guid => $line) {
        $map[(string) $guid] = (float) ($line['quantity'] ?? 0);
    }

    return $map;
}
