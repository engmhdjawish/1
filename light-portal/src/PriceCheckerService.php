<?php

declare(strict_types=1);

namespace LightPortal;

/**
 * LAN price-checker: barcode lookup + slideshow via Amine,
 * scoped by local XML warehouse settings.
 */
final class PriceCheckerService
{
    private const BARCODE_CACHE_TTL = 120;
    private const BARCODE_CACHE_MAX = 400;
    private const SLIDESHOW_CACHE_TTL = 300;

    public const BRANCH_COOKIE = 'light_pc_branch';

    /** @var array<string, array{exp: int, data: array<string, mixed>}> */
    private static array $barcodeMemory = [];

    /** @var array{id: string, name: string, price_display: string, store_guids: list<string>}|null */
    private static ?array $activeBranch = null;

    /**
     * Bind the kiosk to a branch from the query string or the device cookie.
     *
     * @return array{id: string, name: string, price_display: string, store_guids: list<string>}
     */
    public static function bindRequest(bool $remember = true): array
    {
        $requested = trim((string) ($_GET['branch'] ?? $_POST['branch'] ?? ''));
        $fromQuery = $requested !== '';
        if ($requested === '') {
            $requested = trim((string) ($_COOKIE[self::BRANCH_COOKIE] ?? ''));
        }

        $branch = $requested !== '' ? LocalSettingsStore::branchById($requested) : null;
        if ($branch === null) {
            $branch = LocalSettingsStore::defaultBranch();
        }

        self::$activeBranch = $branch;
        if ($remember && ($fromQuery || $requested !== '')) {
            self::rememberBranch((string) $branch['id']);
        }

        return $branch;
    }

    /**
     * @return array{id: string, name: string, price_display: string, store_guids: list<string>}
     */
    public static function activeBranch(): array
    {
        if (self::$activeBranch === null) {
            return self::bindRequest(false);
        }

        return self::$activeBranch;
    }

    public static function needsBranchChoice(): bool
    {
        if (count(LocalSettingsStore::branches()) < 2) {
            return false;
        }
        $requested = trim((string) ($_GET['branch'] ?? ''));
        if ($requested !== '' && LocalSettingsStore::branchById($requested) !== null) {
            return false;
        }
        $cookie = trim((string) ($_COOKIE[self::BRANCH_COOKIE] ?? ''));

        return $cookie === '' || LocalSettingsStore::branchById($cookie) === null;
    }

    /** @return list<string> */
    public static function activeStoreGuids(): array
    {
        return self::activeBranch()['store_guids'];
    }

    /** @return array<string, mixed> */
    public static function config(): array
    {
        $all = LocalSettingsStore::all();
        $pc = is_array($all['price_checker'] ?? null) ? $all['price_checker'] : [];
        $branch = self::activeBranch();

        return [
            'enabled' => array_key_exists('enabled', $pc) ? (bool) $pc['enabled'] : true,
            'page_title_ar' => trim((string) ($pc['page_title_ar'] ?? 'فاحص الأسعار')) ?: 'فاحص الأسعار',
            'display_seconds' => self::clampInt((int) ($pc['display_seconds'] ?? 5), 2, 120, 5),
            'error_display_seconds' => self::clampInt((int) ($pc['error_display_seconds'] ?? 5), 2, 60, 5),
            'slideshow_enabled' => array_key_exists('slideshow_enabled', $pc) ? (bool) $pc['slideshow_enabled'] : true,
            'slideshow_count' => self::clampInt((int) ($pc['slideshow_count'] ?? 5), 1, 20, 5),
            'slideshow_interval_ms' => self::clampInt((int) ($pc['slideshow_interval_ms'] ?? 20000), 3000, 120000, 20000),
            'slideshow_show_price' => array_key_exists('slideshow_show_price', $pc) ? (bool) $pc['slideshow_show_price'] : true,
            'show_product_image' => array_key_exists('show_product_image', $pc) ? (bool) $pc['show_product_image'] : true,
            'fonts' => PriceCheckerFonts::normalize($pc['fonts'] ?? []),
            'store_guids' => $branch['store_guids'],
            'price_display' => $branch['price_display'],
            'branch_id' => $branch['id'],
            'branch_name' => $branch['name'],
        ];
    }

    public static function siteName(): string
    {
        return trim((string) light_config('app_name', 'جاويش — كتالوج المعرض')) ?: 'جاويش';
    }

    /** @return array<string, mixed>|null */
    public static function lookupBarcode(string $barcode): ?array
    {
        $barcode = trim($barcode);
        if ($barcode === '') {
            return null;
        }

        $storesKey = implode(',', self::activeStoreGuids());
        $cacheKey = hash('sha256', 'lp-pc|v4|' . self::activeBranch()['id'] . '|' . strtolower($barcode) . '|' . $storesKey);
        $cached = self::readBarcodeCache($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        $material = self::fetchMaterialByBarcode($barcode);
        if ($material === null) {
            return null;
        }

        $result = self::withBranchQuantity(self::mapLookupMaterial($material));
        self::writeBarcodeCache($cacheKey, $result);

        return $result;
    }

    public static function warmConnection(): void
    {
        AmineClient::get('/api/materials', self::withStoreScope([
            'page' => 1,
            'pageSize' => 1,
            'includeTotalCount' => 'false',
        ]), 12);
    }

    /**
     * @param list<string> $excludeImageGuids
     * @return list<array<string, mixed>>
     */
    public static function slideshowItems(bool $forceRefresh = false, array $excludeImageGuids = []): array
    {
        $config = self::config();
        if (!(bool) $config['slideshow_enabled']) {
            return [];
        }

        $count = (int) $config['slideshow_count'];
        $pool = self::loadSlideshowPool($forceRefresh);
        if ($pool === []) {
            return [];
        }

        $exclude = [];
        foreach ($excludeImageGuids as $guid) {
            $guid = strtolower(trim((string) $guid));
            if ($guid !== '') {
                $exclude[$guid] = true;
            }
        }

        $filtered = [];
        foreach ($pool as $item) {
            $guid = strtolower((string) ($item['imageGuid'] ?? ''));
            if ($guid !== '' && isset($exclude[$guid])) {
                continue;
            }
            $filtered[] = $item;
        }
        if ($filtered === []) {
            $filtered = $pool;
        }

        shuffle($filtered);

        return array_slice($filtered, 0, $count);
    }

    public static function clearCaches(): void
    {
        self::$barcodeMemory = [];
        $barcodeCache = light_storage_path('cache/price-checker-barcodes.json');
        if (is_file($barcodeCache)) {
            @unlink($barcodeCache);
        }
        foreach (glob(light_storage_path('cache/price-checker-slideshow*.json')) ?: [] as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    /**
     * @param array<string, scalar|null> $query
     * @return array<string, scalar|null>
     */
    public static function withStoreScope(array $query): array
    {
        $storeGuids = self::activeStoreGuids();
        if ($storeGuids !== []) {
            $query['storeGuids'] = implode(',', $storeGuids);
        }

        return $query;
    }

    /** @return array<string, mixed>|null */
    private static function fetchMaterialByBarcode(string $barcode): ?array
    {
        // Price lookup must find the material even when the branch warehouses
        // currently hold zero stock. Store scope stays on the quantity only.
        $pageSize = 50;
        for ($page = 1; $page <= 4; $page++) {
            $response = AmineClient::get('/api/materials', [
                'keyword' => $barcode,
                'page' => $page,
                'pageSize' => $pageSize,
                'includeTotalCount' => 'false',
            ], 12);

            if (!($response['ok'] ?? false)) {
                $message = is_array($response['data'] ?? null)
                    ? (string) (($response['data']['message'] ?? $response['data']['title'] ?? $response['error'] ?? '') ?: 'فشل جلب المواد')
                    : (string) ($response['error'] ?? 'فشل جلب المواد');
                throw new \RuntimeException($message);
            }

            $items = is_array($response['data']['items'] ?? null) ? $response['data']['items'] : [];
            $material = self::pickMaterial($items, $barcode);
            if ($material !== null) {
                return $material;
            }
            if (count($items) < $pageSize) {
                return null;
            }
        }

        return null;
    }

    /** @param list<mixed> $items */
    private static function pickMaterial(array $items, string $barcode): ?array
    {
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            foreach ([
                'barcode', 'Barcode', 'barCode', 'BarCode',
                'barcode2', 'Barcode2', 'barCode2', 'BarCode2',
                'barcode3', 'Barcode3', 'barCode3', 'BarCode3',
                'materialCode', 'MaterialCode', 'code', 'Code',
            ] as $field) {
                $value = trim((string) ($item[$field] ?? ''));
                if ($value !== '' && self::codesMatch($value, $barcode)) {
                    return $item;
                }
            }
        }

        return null;
    }

    /**
     * @return list<array{storeGuid: string, storeName: string, quantity: float}>
     */
    public static function storeQuantities(string $materialGuid): array
    {
        $materialGuid = trim($materialGuid);
        if ($materialGuid === '' || !preg_match('/^[0-9a-f-]{36}$/i', $materialGuid)) {
            return [];
        }

        $response = AmineClient::get(
            '/api/materials/' . rawurlencode($materialGuid) . '/store-quantities',
            [],
            20
        );
        if (!($response['ok'] ?? false)) {
            // Fallback: detailedQuantity on single material.
            $detail = AmineClient::get('/api/materials/' . rawurlencode($materialGuid), self::withStoreScope([
                'detailedQuantity' => 'true',
            ]), 20);
            if (!($detail['ok'] ?? false) || !is_array($detail['data'] ?? null)) {
                throw new \RuntimeException((string) ($response['error'] ?? 'تعذر جلب كميات المستودعات'));
            }
            $rows = $detail['data']['storeQuantities']
                ?? $detail['data']['StoreQuantities']
                ?? [];
        } else {
            $rows = is_array($response['data'] ?? null) ? $response['data'] : [];
        }

        $allowed = self::activeStoreGuids();
        $allowedMap = [];
        foreach ($allowed as $guid) {
            $allowedMap[strtolower($guid)] = true;
        }

        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $storeGuid = trim((string) ($row['storeGuid'] ?? $row['StoreGuid'] ?? ''));
            if ($storeGuid === '') {
                continue;
            }
            if ($allowedMap !== [] && !isset($allowedMap[strtolower($storeGuid)])) {
                continue;
            }
            $qty = self::firstFloat($row, ['quantity', 'Quantity'], 0.0);
            $out[] = [
                'storeGuid' => $storeGuid,
                'storeName' => trim((string) ($row['storeName'] ?? $row['StoreName'] ?? '')) ?: $storeGuid,
                'quantity' => $qty,
            ];
        }

        usort($out, static function (array $a, array $b): int {
            return $b['quantity'] <=> $a['quantity'];
        });

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function searchMaterials(string $query, int $limit = 12): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }
        $limit = max(1, min(24, $limit));

        $response = AmineClient::get('/api/materials', [
            'keyword' => $query,
            'page' => 1,
            'pageSize' => $limit,
            'includeTotalCount' => 'false',
        ], 20);

        if (!($response['ok'] ?? false)) {
            throw new \RuntimeException((string) ($response['error'] ?? 'تعذر البحث في المواد'));
        }

        $items = is_array($response['data']['items'] ?? null) ? $response['data']['items'] : [];
        $out = [];
        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            $mapped = self::mapLookupMaterial($row);
            $mapped['barcodeHint'] = trim((string) (
                $row['barcode'] ?? $row['Barcode'] ?? $row['barCode'] ?? $row['BarCode']
                ?? $row['barcode2'] ?? $row['barCode2'] ?? $row['BarCode2']
                ?? $row['materialCode'] ?? $row['MaterialCode'] ?? ''
            ));
            $out[] = $mapped;
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    public static function lookupByGuid(string $materialGuid): ?array
    {
        $materialGuid = trim($materialGuid);
        if ($materialGuid === '' || !preg_match('/^[0-9a-f-]{36}$/i', $materialGuid)) {
            return null;
        }

        $response = AmineClient::get('/api/materials/' . rawurlencode($materialGuid), [], 20);
        if (!($response['ok'] ?? false) || !is_array($response['data'] ?? null)) {
            return null;
        }

        return self::withBranchQuantity(self::mapLookupMaterial($response['data']));
    }

    /**
     * Keep the branch warehouse total on the price screen without hiding the material.
     *
     * @param array<string, mixed> $mapped
     * @return array<string, mixed>
     */
    private static function withBranchQuantity(array $mapped): array
    {
        if (self::activeStoreGuids() === []) {
            return $mapped;
        }

        $guid = trim((string) ($mapped['materialGuid'] ?? ''));
        $quantity = 0.0;
        if ($guid !== '') {
            try {
                foreach (self::storeQuantities($guid) as $row) {
                    $quantity += (float) ($row['quantity'] ?? 0);
                }
            } catch (\Throwable) {
                $quantity = 0.0;
            }
        }

        $mapped['availableQuantity'] = $quantity;
        $mapped['availableQunatity'] = $quantity;

        return $mapped;
    }

    private static function codesMatch(string $stored, string $query): bool
    {
        $stored = trim($stored);
        $query = trim($query);
        if ($stored === '' || $query === '') {
            return false;
        }
        if (strcasecmp($stored, $query) === 0) {
            return true;
        }

        $storedCompact = preg_replace('/\s+/', '', $stored) ?? $stored;
        $queryCompact = preg_replace('/\s+/', '', $query) ?? $query;

        return strcasecmp($storedCompact, $queryCompact) === 0;
    }

    /** @param array<string, mixed> $material @return array<string, mixed> */
    private static function mapLookupMaterial(array $material): array
    {
        $perBox = self::firstPositiveFloat($material, [
            'packageConversionFactor', 'PackageConversionFactor', 'pcsPerBox', 'PcsPerBox',
        ], 1.0);
        $qty = self::firstFloat($material, ['warehouseQuantity', 'WarehouseQuantity'], 0.0);
        $unitSp = self::firstFloat($material, ['unitSalePriceSyp', 'UnitSalePriceSyp'], 0.0);
        $unitUsd = self::firstFloat($material, ['unitSalePriceUsd', 'UnitSalePriceUsd'], 0.0);
        $name = trim((string) ($material['name'] ?? $material['Name'] ?? '')) ?: 'مادة';
        $materialGuid = trim((string) (
            $material['materialGuid'] ?? $material['MaterialGuid'] ?? $material['guid'] ?? $material['Guid'] ?? ''
        ));
        $materialCode = trim((string) ($material['materialCode'] ?? $material['MaterialCode'] ?? $material['code'] ?? $material['Code'] ?? ''));
        $imageGuid = trim((string) (
            $material['productImageGuid']
            ?? $material['ProductImageGuid']
            ?? $material['pictureGuid']
            ?? $material['PictureGuid']
            ?? ''
        ));
        if ($imageGuid === '00000000-0000-0000-0000-000000000000') {
            $imageGuid = '';
        }

        $config = self::config();
        $showImage = (bool) ($config['show_product_image'] ?? true);

        return [
            'materialGuid' => $materialGuid,
            'materialCode' => $materialCode,
            'name' => $name,
            'salePrice_SP' => $unitSp,
            'salePrice_Usd' => $unitUsd,
            'pcsPerBox' => $perBox,
            'availableQuantity' => $qty,
            'availableQunatity' => $qty,
            'hasOffer' => false,
            'imageGuid' => $imageGuid,
            'imageUrl' => ($showImage && $imageGuid !== '')
                ? ('image.php?id=' . rawurlencode($imageGuid) . '&thumb=0')
                : '',
            'showImage' => $showImage,
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function loadSlideshowPool(bool $forceRefresh): array
    {
        $branchId = self::activeBranch()['id'];
        $storesKey = $branchId . '|' . implode(',', self::activeStoreGuids());
        $path = light_storage_path('cache/price-checker-slideshow-' . $branchId . '.json');
        if (!$forceRefresh && is_readable($path)) {
            $raw = file_get_contents($path);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($decoded)
                && isset($decoded['exp'], $decoded['items'], $decoded['stores'])
                && (int) $decoded['exp'] >= time()
                && (string) $decoded['stores'] === $storesKey
                && is_array($decoded['items'])
            ) {
                return $decoded['items'];
            }
        }

        $response = AmineClient::get('/api/materials', self::withStoreScope([
            'page' => 1,
            'pageSize' => 80,
            'hasImage' => 'true',
            'isAvailable' => 'true',
            'sort' => 'number:asc',
            'includeTotalCount' => 'false',
        ]), 25);

        $items = [];
        if (($response['ok'] ?? false) && is_array($response['data']['items'] ?? null)) {
            foreach ($response['data']['items'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $imageGuid = trim((string) (
                    $row['productImageGuid']
                    ?? $row['ProductImageGuid']
                    ?? $row['pictureGuid']
                    ?? ''
                ));
                if ($imageGuid === '' || $imageGuid === '00000000-0000-0000-0000-000000000000') {
                    continue;
                }
                $items[] = [
                    'imageGuid' => $imageGuid,
                    'name' => trim((string) ($row['name'] ?? $row['Name'] ?? '')),
                    'manufacturer' => trim((string) ($row['manufacturer'] ?? $row['Manufacturer'] ?? '')),
                    'image' => 'image.php?id=' . rawurlencode($imageGuid) . '&thumb=1',
                    'priceSp' => self::firstFloat($row, ['unitSalePriceSyp', 'UnitSalePriceSyp'], 0.0),
                    'priceUsd' => self::firstFloat($row, ['unitSalePriceUsd', 'UnitSalePriceUsd'], 0.0),
                    'isOfferPrice' => false,
                ];
            }
        }

        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($path, json_encode([
            'exp' => time() + self::SLIDESHOW_CACHE_TTL,
            'stores' => $storesKey,
            'items' => $items,
        ], JSON_UNESCAPED_UNICODE));

        return $items;
    }

    /** @return array<string, mixed>|null */
    private static function readBarcodeCache(string $cacheKey): ?array
    {
        $now = time();
        if (isset(self::$barcodeMemory[$cacheKey]) && self::$barcodeMemory[$cacheKey]['exp'] >= $now) {
            return self::$barcodeMemory[$cacheKey]['data'];
        }

        $path = light_storage_path('cache/price-checker-barcodes.json');
        if (!is_readable($path)) {
            return null;
        }
        $raw = file_get_contents($path);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded) || !isset($decoded[$cacheKey]) || !is_array($decoded[$cacheKey])) {
            return null;
        }
        $entry = $decoded[$cacheKey];
        if ((int) ($entry['exp'] ?? 0) < $now || !is_array($entry['data'] ?? null)) {
            return null;
        }
        self::$barcodeMemory[$cacheKey] = ['exp' => (int) $entry['exp'], 'data' => $entry['data']];

        return $entry['data'];
    }

    /** @param array<string, mixed> $data */
    private static function writeBarcodeCache(string $cacheKey, array $data): void
    {
        $exp = time() + self::BARCODE_CACHE_TTL;
        self::$barcodeMemory[$cacheKey] = ['exp' => $exp, 'data' => $data];

        $path = light_storage_path('cache/price-checker-barcodes.json');
        $decoded = [];
        if (is_readable($path)) {
            $raw = file_get_contents($path);
            $parsed = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($parsed)) {
                $decoded = $parsed;
            }
        }
        $now = time();
        foreach ($decoded as $key => $entry) {
            if (!is_array($entry) || (int) ($entry['exp'] ?? 0) < $now) {
                unset($decoded[$key]);
            }
        }
        $decoded[$cacheKey] = ['exp' => $exp, 'data' => $data];
        if (count($decoded) > self::BARCODE_CACHE_MAX) {
            $decoded = array_slice($decoded, -self::BARCODE_CACHE_MAX, null, true);
        }
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($path, json_encode($decoded, JSON_UNESCAPED_UNICODE));
    }

    private static function rememberBranch(string $branchId): void
    {
        if (headers_sent()) {
            $_COOKIE[self::BRANCH_COOKIE] = $branchId;

            return;
        }
        setcookie(self::BRANCH_COOKIE, $branchId, [
            'expires' => time() + 86400 * 365,
            'path' => '/',
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[self::BRANCH_COOKIE] = $branchId;
    }

    private static function clampInt(int $value, int $min, int $max, int $fallback): int
    {
        if ($value < $min || $value > $max) {
            return $fallback;
        }

        return $value;
    }

    /** @param array<string, mixed> $row @param list<string> $keys */
    private static function firstFloat(array $row, array $keys, float $default): float
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $row) || $row[$key] === null || $row[$key] === '') {
                continue;
            }
            if (is_numeric($row[$key])) {
                return (float) $row[$key];
            }
        }

        return $default;
    }

    /** @param array<string, mixed> $row @param list<string> $keys */
    private static function firstPositiveFloat(array $row, array $keys, float $default): float
    {
        $value = self::firstFloat($row, $keys, $default);

        return $value > 0 ? $value : $default;
    }
}
