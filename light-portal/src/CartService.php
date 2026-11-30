<?php

declare(strict_types=1);

namespace LightPortal;

final class CartService
{
    private const SESSION_KEY = 'light_portal_cart';

    public static function boot(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start([
                'name' => 'light_portal_session',
                'cookie_httponly' => true,
                'cookie_samesite' => 'Lax',
            ]);
        }
    }

    /** @return array<string, array<string, mixed>> */
    public static function items(): array
    {
        self::boot();
        $items = $_SESSION[self::SESSION_KEY] ?? [];

        return is_array($items) ? $items : [];
    }

    /** @param array<string, array<string, mixed>> $items */
    private static function save(array $items): void
    {
        self::boot();
        $_SESSION[self::SESSION_KEY] = $items;
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public static function dispatch(string $action, array $input): array
    {
        return match ($action) {
            'add', 'add_to_cart' => self::add($input),
            'update' => self::update($input),
            'bump' => self::bump($input),
            'remove' => self::remove($input),
            'clear', 'clear_unavailable', 'remove_unavailable' => self::clear(),
            'submit_order' => self::payload('الطلب يُكمَل على نظام المبيعات — لا إرسال من كتالوج المعرض.', false, 'warning'),
            default => self::payload('إجراء غير معروف.', false),
        };
    }

    /** @return array<string, mixed> */
    public static function state(): array
    {
        return self::payload(null, true);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private static function add(array $input): array
    {
        $guid = trim((string) ($input['material_guid'] ?? ''));
        if ($guid === '') {
            return self::payload('المادة غير محددة.', false);
        }
        $qty = max(0.01, (float) ($input['quantity'] ?? 1));
        $items = self::items();
        if (isset($items[$guid])) {
            $items[$guid]['quantity'] = round((float) ($items[$guid]['quantity'] ?? 0) + $qty, 4);
        } else {
            $items[$guid] = self::lineFromInput($input, $qty);
        }
        self::save($items);

        return self::payload('تمت الإضافة إلى السلة.', true);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private static function update(array $input): array
    {
        $guid = trim((string) ($input['material_guid'] ?? ''));
        $qty = (float) ($input['quantity'] ?? 0);
        $items = self::items();
        if ($guid === '' || !isset($items[$guid])) {
            return self::payload('المادة غير موجودة في السلة.', false);
        }
        if ($qty <= 0) {
            unset($items[$guid]);
        } else {
            $items[$guid]['quantity'] = round($qty, 4);
        }
        self::save($items);

        return self::payload(null, true);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private static function bump(array $input): array
    {
        $guid = trim((string) ($input['material_guid'] ?? ''));
        $delta = (float) ($input['delta'] ?? $input['bump'] ?? 0);
        $items = self::items();
        if ($guid === '' || !isset($items[$guid])) {
            return self::payload('المادة غير موجودة في السلة.', false);
        }
        $next = round((float) ($items[$guid]['quantity'] ?? 0) + $delta, 4);
        if ($next <= 0) {
            unset($items[$guid]);
        } else {
            $items[$guid]['quantity'] = $next;
        }
        self::save($items);

        return self::payload(null, true);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private static function remove(array $input): array
    {
        $guid = trim((string) ($input['material_guid'] ?? ''));
        $items = self::items();
        unset($items[$guid]);
        self::save($items);

        return self::payload(null, true);
    }

    /** @return array<string, mixed> */
    private static function clear(): array
    {
        self::save([]);

        return self::payload('تم تفريغ السلة.', true);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function lineFromInput(array $input, float $qty): array
    {
        $packaging = max(1.0, (float) ($input['packaging'] ?? $input['package_factor'] ?? 1));
        $unitSp = (float) ($input['unit_sale_price_sp'] ?? 0);
        $unitUsd = (float) ($input['unit_sale_price_usd'] ?? 0);

        return [
            'material_guid' => trim((string) ($input['material_guid'] ?? '')),
            'material_name_ar' => trim((string) ($input['material_name_ar'] ?? 'مادة')) ?: 'مادة',
            'material_code' => trim((string) ($input['material_code'] ?? '')),
            'primary_unit' => trim((string) ($input['primary_unit'] ?? '')) ?: 'قطعة',
            'package_unit' => trim((string) ($input['package_unit'] ?? '')) ?: 'طرد',
            'packaging' => $packaging,
            'package_factor' => $packaging,
            'pcs_per_box' => (int) round($packaging),
            'quantity' => round($qty, 4),
            'unit_sale_price_sp' => $unitSp,
            'unit_sale_price_usd' => $unitUsd,
            'sale_price_sp' => $unitSp * $packaging,
            'sale_price_usd' => $unitUsd * $packaging,
            'image_url' => trim((string) ($input['image_url'] ?? '')),
            'customer_show_price' => true,
            'display_has_price' => $unitSp > 0 || $unitUsd > 0,
        ];
    }

    /** @return array<string, mixed> */
    private static function payload(?string $message, bool $ok, string $level = 'success'): array
    {
        $itemsMap = self::items();
        $items = array_values($itemsMap);
        $cartQtyByGuid = [];
        $packageCount = 0.0;
        $totalSp = 0.0;
        $totalUsd = 0.0;
        foreach ($itemsMap as $guid => $line) {
            $qty = max(0.0, (float) ($line['quantity'] ?? 0));
            $cartQtyByGuid[(string) $guid] = round($qty, 4);
            $packageCount += $qty;
            $packaging = max(1.0, (float) ($line['packaging'] ?? 1));
            $totalSp += ((float) ($line['unit_sale_price_sp'] ?? 0)) * $packaging * $qty;
            $totalUsd += ((float) ($line['unit_sale_price_usd'] ?? 0)) * $packaging * $qty;
        }
        $totals = ['total_sp' => round($totalSp, 2), 'total_usd' => round($totalUsd, 4)];

        return [
            'ok' => $ok,
            'level' => $ok ? $level : 'error',
            'message' => $message ?? '',
            'cart_count' => count($cartQtyByGuid),
            'cart_package_count' => round($packageCount, 4),
            'items' => $items,
            'unavailable' => [],
            'totals' => $totals,
            'display_totals' => $totals,
            'has_mixed_pricing' => false,
            'priced_items_count' => count($items),
            'unpriced_items_count' => 0,
            'cart_qty_by_guid' => $cartQtyByGuid,
            'max_packages_per_material' => null,
            'max_packages_label' => null,
            'allow_cart' => true,
            'allow_order' => false,
            'show_price' => true,
            'price_policy_allows' => true,
            'price_mode' => PricePreference::current(),
            'stock_notices' => [],
            'price_changes' => [],
            'logged_in' => false,
            'amine_online' => true,
            'amine_notice' => '',
        ];
    }
}
