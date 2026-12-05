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

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'store_guids' => [],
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
        }

        return [
            'store_guids' => $storeGuids,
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

        $storeGuids = [];
        $rawStores = $input['store_guids'] ?? $current['store_guids'];
        if (!is_array($rawStores)) {
            $rawStores = preg_split('/[\s,]+/', (string) $rawStores) ?: [];
        }
        foreach ($rawStores as $guid) {
            $guid = trim((string) $guid);
            if ($guid !== '' && preg_match('/^[0-9a-f-]{8,}$/i', $guid)) {
                $storeGuids[] = $guid;
            }
        }
        $storeGuids = array_values(array_unique($storeGuids));

        $xml = new \SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><lightPortal/>');
        $storesNode = $xml->addChild('storeGuids');
        foreach ($storeGuids as $guid) {
            $storesNode->addChild('guid', $guid);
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
        $all = self::all();
        $list = $all['store_guids'] ?? [];

        return is_array($list) ? array_values(array_map('strval', $list)) : [];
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
