<?php

declare(strict_types=1);

namespace LightPortal;

/**
 * Local XML settings for Light Portal (warehouses + price-checker options).
 * Path: storage/local-settings.xml
 */
final class LocalSettingsStore
{
    private const FILE = 'local-settings.xml';

    public const PRICE_BOTH = 'both';
    public const PRICE_SYP = 'syp';
    public const PRICE_USD = 'usd';

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'store_guids' => [],
            'branches' => [],
            'price_checker' => [
                'enabled' => true,
                'page_title_ar' => 'فاحص الأسعار',
                'display_seconds' => 5,
                'error_display_seconds' => 5,
                'slideshow_enabled' => true,
                'slideshow_count' => 5,
                'slideshow_interval_ms' => 20000,
                'slideshow_show_price' => true,
                'show_product_image' => true,
                'fonts' => PriceCheckerFonts::defaults(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function all(): array
    {
        $defaults = self::defaults();
        $fromConfig = light_config('price_checker', []);
        if (is_array($fromConfig)) {
            $defaults['price_checker'] = array_merge($defaults['price_checker'], $fromConfig);
        }

        $path = self::path();
        if (!is_readable($path)) {
            return $defaults;
        }

        $raw = @file_get_contents($path);
        if (!is_string($raw) || trim($raw) === '') {
            return $defaults;
        }

        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($raw);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($xml === false) {
            return $defaults;
        }

        $storeGuids = [];
        if (isset($xml->storeGuids->guid)) {
            foreach ($xml->storeGuids->guid as $guidNode) {
                $guid = trim((string) $guidNode);
                if ($guid !== '') {
                    $storeGuids[] = $guid;
                }
            }
        }
        $storeGuids = array_values(array_unique($storeGuids));
        $branches = self::readBranches($xml);

        $pc = $defaults['price_checker'];
        if (isset($xml->priceChecker)) {
            $node = $xml->priceChecker;
            $pc['enabled'] = self::xmlBool($node->enabled ?? null, (bool) $pc['enabled']);
            $title = trim((string) ($node->pageTitleAr ?? ''));
            if ($title !== '') {
                $pc['page_title_ar'] = self::clip($title, 200);
            }
            $pc['display_seconds'] = self::xmlInt($node->displaySeconds ?? null, 2, 120, (int) $pc['display_seconds']);
            $pc['error_display_seconds'] = self::xmlInt($node->errorDisplaySeconds ?? null, 2, 60, (int) $pc['error_display_seconds']);
            $pc['slideshow_enabled'] = self::xmlBool($node->slideshowEnabled ?? null, (bool) $pc['slideshow_enabled']);
            $pc['slideshow_count'] = self::xmlInt($node->slideshowCount ?? null, 1, 20, (int) $pc['slideshow_count']);
            $pc['slideshow_interval_ms'] = self::xmlInt($node->slideshowIntervalMs ?? null, 3000, 120000, (int) $pc['slideshow_interval_ms']);
            $pc['slideshow_show_price'] = self::xmlBool($node->slideshowShowPrice ?? null, (bool) $pc['slideshow_show_price']);
            $pc['show_product_image'] = self::xmlBool($node->showProductImage ?? null, (bool) $pc['show_product_image']);
            $pc['fonts'] = PriceCheckerFonts::fromXml($node->fonts ?? null);
        } else {
            $pc['fonts'] = PriceCheckerFonts::defaults();
        }

        if ($branches === []) {
            $branches = [self::legacyBranch($storeGuids)];
        }

        return [
            'store_guids' => $storeGuids,
            'branches' => $branches,
            'price_checker' => $pc,
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    public static function save(array $input): void
    {
        $current = self::all();
        $pcIn = is_array($input['price_checker'] ?? null) ? $input['price_checker'] : [];
        $pc = $current['price_checker'];

        if (array_key_exists('enabled', $pcIn)) {
            $pc['enabled'] = (bool) $pcIn['enabled'];
        }
        if (array_key_exists('page_title_ar', $pcIn)) {
            $title = trim((string) $pcIn['page_title_ar']);
            $pc['page_title_ar'] = $title !== '' ? self::clip($title, 200) : 'فاحص الأسعار';
        }
        foreach (['display_seconds' => [2, 120], 'error_display_seconds' => [2, 60], 'slideshow_count' => [1, 20], 'slideshow_interval_ms' => [3000, 120000]] as $key => [$min, $max]) {
            if (array_key_exists($key, $pcIn) && is_numeric($pcIn[$key])) {
                $value = (int) $pcIn[$key];
                if ($value >= $min && $value <= $max) {
                    $pc[$key] = $value;
                }
            }
        }
        foreach (['slideshow_enabled', 'slideshow_show_price', 'show_product_image'] as $key) {
            if (array_key_exists($key, $pcIn)) {
                $pc[$key] = (bool) $pcIn[$key];
            }
        }
        if (array_key_exists('fonts', $pcIn)) {
            $pc['fonts'] = PriceCheckerFonts::normalize($pcIn['fonts']);
        } elseif (!is_array($pc['fonts'] ?? null)) {
            $pc['fonts'] = PriceCheckerFonts::defaults();
        }

        $branches = self::normalizeBranchesInput($input['branches'] ?? null, $current);
        $storeGuids = [];
        if ($branches !== []) {
            $storeGuids = $branches[0]['store_guids'];
        } else {
            $rawStores = $input['store_guids'] ?? $current['store_guids'];
            $storeGuids = self::normalizeGuidList($rawStores);
            $branches = [self::legacyBranch($storeGuids)];
        }

        $xml = new \SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><lightPortal/>');
        $storesNode = $xml->addChild('storeGuids');
        foreach ($storeGuids as $guid) {
            $storesNode->addChild('guid', $guid);
        }

        $branchesNode = $xml->addChild('branches');
        foreach ($branches as $branch) {
            $branchNode = $branchesNode->addChild('branch');
            $branchNode->addAttribute('id', (string) $branch['id']);
            $branchNode->addChild('name', (string) $branch['name']);
            $branchNode->addChild('priceDisplay', (string) $branch['price_display']);
            $branchStores = $branchNode->addChild('storeGuids');
            foreach ($branch['store_guids'] as $guid) {
                $branchStores->addChild('guid', (string) $guid);
            }
        }

        $pcNode = $xml->addChild('priceChecker');
        $pcNode->addChild('enabled', $pc['enabled'] ? '1' : '0');
        $pcNode->addChild('pageTitleAr', (string) $pc['page_title_ar']);
        $pcNode->addChild('displaySeconds', (string) (int) $pc['display_seconds']);
        $pcNode->addChild('errorDisplaySeconds', (string) (int) $pc['error_display_seconds']);
        $pcNode->addChild('slideshowEnabled', $pc['slideshow_enabled'] ? '1' : '0');
        $pcNode->addChild('slideshowCount', (string) (int) $pc['slideshow_count']);
        $pcNode->addChild('slideshowIntervalMs', (string) (int) $pc['slideshow_interval_ms']);
        $pcNode->addChild('slideshowShowPrice', $pc['slideshow_show_price'] ? '1' : '0');
        $pcNode->addChild('showProductImage', $pc['show_product_image'] ? '1' : '0');
        PriceCheckerFonts::writeXml($pcNode, is_array($pc['fonts'] ?? null) ? $pc['fonts'] : []);

        $path = self::path();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $dom = new \DOMDocument('1.0', 'UTF-8');
        $dom->preserveWhiteSpace = false;
        $dom->formatOutput = true;
        $imported = $dom->importNode(dom_import_simplexml($xml), true);
        $dom->appendChild($imported);
        $written = @file_put_contents($path, $dom->saveXML());
        if ($written === false) {
            throw new \RuntimeException('تعذر حفظ ملف الإعدادات المحلي');
        }
    }

    public static function path(): string
    {
        return light_storage_path(self::FILE);
    }

    /** @return list<string> */
    public static function storeGuids(): array
    {
        $branch = self::defaultBranch();

        return $branch['store_guids'];
    }

    /**
     * @return list<array{id: string, name: string, price_display: string, store_guids: list<string>}>
     */
    public static function branches(): array
    {
        $all = self::all();
        $branches = $all['branches'] ?? [];
        if (!is_array($branches) || $branches === []) {
            $legacy = $all['store_guids'] ?? [];

            return [self::legacyBranch(is_array($legacy) ? $legacy : [])];
        }

        return array_values($branches);
    }

    /**
     * @return array{id: string, name: string, price_display: string, store_guids: list<string>}
     */
    public static function defaultBranch(): array
    {
        $branches = self::branches();
        if ($branches !== []) {
            return $branches[0];
        }

        $all = self::all();
        $legacy = $all['store_guids'] ?? [];

        return self::legacyBranch(is_array($legacy) ? $legacy : []);
    }

    /**
     * @return array{id: string, name: string, price_display: string, store_guids: list<string>}|null
     */
    public static function branchById(string $id): ?array
    {
        $id = strtolower(trim($id));
        if ($id === '') {
            return null;
        }
        foreach (self::branches() as $branch) {
            if (strtolower((string) $branch['id']) === $id) {
                return $branch;
            }
        }

        return null;
    }

    public static function normalizePriceDisplay(mixed $value): string
    {
        $value = strtolower(trim((string) $value));

        return in_array($value, [self::PRICE_SYP, self::PRICE_USD, self::PRICE_BOTH], true)
            ? $value
            : self::PRICE_BOTH;
    }

    /** @return list<array{guid: string, name: string}> */
    public static function listStores(): array
    {
        try {
            $response = AmineClient::get('/api/materials/filter-options', [], 30);
        } catch (\Throwable) {
            return [];
        }
        if (!($response['ok'] ?? false) || !is_array($response['data'] ?? null)) {
            return [];
        }
        $data = $response['data'];
        $stores = is_array($data['stores'] ?? null) ? $data['stores'] : (is_array($data['Stores'] ?? null) ? $data['Stores'] : []);
        $out = [];
        foreach ($stores as $row) {
            if (!is_array($row)) {
                continue;
            }
            $guid = trim((string) ($row['guid'] ?? $row['Guid'] ?? $row['value'] ?? ''));
            if ($guid === '') {
                continue;
            }
            $name = trim((string) ($row['name'] ?? $row['Name'] ?? $row['label'] ?? '')) ?: $guid;
            $out[] = ['guid' => $guid, 'name' => $name];
        }

        return $out;
    }

    /**
     * @return list<array{id: string, name: string, price_display: string, store_guids: list<string>}>
     */
    private static function readBranches(\SimpleXMLElement $xml): array
    {
        if (!isset($xml->branches->branch)) {
            return [];
        }

        $branches = [];
        $seen = [];
        foreach ($xml->branches->branch as $node) {
            $id = self::normalizeBranchId((string) ($node['id'] ?? ''));
            if ($id === '' || isset($seen[$id])) {
                continue;
            }
            $name = trim((string) ($node->name ?? ''));
            $guids = [];
            if (isset($node->storeGuids->guid)) {
                foreach ($node->storeGuids->guid as $guidNode) {
                    $guids[] = (string) $guidNode;
                }
            }
            $seen[$id] = true;
            $branches[] = [
                'id' => $id,
                'name' => $name !== '' ? self::clip($name, 80) : $id,
                'price_display' => self::normalizePriceDisplay((string) ($node->priceDisplay ?? self::PRICE_BOTH)),
                'store_guids' => self::normalizeGuidList($guids),
            ];
        }

        return $branches;
    }

    /**
     * @param array<string, mixed> $current
     * @return list<array{id: string, name: string, price_display: string, store_guids: list<string>}>
     */
    private static function normalizeBranchesInput(mixed $raw, array $current): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $branches = [];
        $seen = [];
        $index = 1;
        foreach ($raw as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (!empty($row['delete'])) {
                continue;
            }
            $id = self::normalizeBranchId((string) ($row['id'] ?? ''));
            if ($id === '' || isset($seen[$id])) {
                $id = 'branch-' . $index;
                while (isset($seen[$id])) {
                    $index++;
                    $id = 'branch-' . $index;
                }
            }
            $name = trim((string) ($row['name'] ?? ''));
            $seen[$id] = true;
            $branches[] = [
                'id' => $id,
                'name' => $name !== '' ? self::clip($name, 80) : ('فرع ' . $index),
                'price_display' => self::normalizePriceDisplay($row['price_display'] ?? self::PRICE_BOTH),
                'store_guids' => self::normalizeGuidList($row['store_guids'] ?? []),
            ];
            $index++;
        }

        if ($branches === []) {
            $existing = is_array($current['branches'] ?? null) ? $current['branches'] : [];
            if ($existing !== []) {
                return array_values($existing);
            }
        }

        return $branches;
    }

    /**
     * @param list<string>|mixed $guids
     * @return array{id: string, name: string, price_display: string, store_guids: list<string>}
     */
    private static function legacyBranch(mixed $guids): array
    {
        return [
            'id' => 'branch-1',
            'name' => 'الفرع الرئيسي',
            'price_display' => self::PRICE_BOTH,
            'store_guids' => self::normalizeGuidList($guids),
        ];
    }

    /** @return list<string> */
    private static function normalizeGuidList(mixed $raw): array
    {
        if (!is_array($raw)) {
            $raw = preg_split('/[\s,]+/', (string) $raw) ?: [];
        }
        $guids = [];
        foreach ($raw as $guid) {
            $guid = trim((string) $guid);
            if ($guid !== '' && preg_match('/^[0-9a-f-]{8,}$/i', $guid)) {
                $guids[] = $guid;
            }
        }

        return array_values(array_unique($guids));
    }

    private static function normalizeBranchId(string $id): string
    {
        $id = strtolower(trim($id));
        if ($id === '' || !preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $id)) {
            return '';
        }

        return $id;
    }

    private static function clip(string $value, int $max): string
    {
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $max);
        }

        return substr($value, 0, $max);
    }

    private static function xmlBool(mixed $node, bool $fallback): bool
    {
        if ($node === null) {
            return $fallback;
        }
        $text = strtolower(trim((string) $node));
        if (in_array($text, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($text, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }

        return $fallback;
    }

    private static function xmlInt(mixed $node, int $min, int $max, int $fallback): int
    {
        if ($node === null || !is_numeric((string) $node)) {
            return $fallback;
        }
        $value = (int) (string) $node;

        return ($value >= $min && $value <= $max) ? $value : $fallback;
    }
}
