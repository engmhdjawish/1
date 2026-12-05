<?php

declare(strict_types=1);

namespace LightPortal;

final class CatalogService
{
    private const FACET_KEYS = [
        'materialTypes',
        'manufacturers',
        'ageCategories',
        'sizeRanges',
        'countryOfOrigins',
    ];

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public static function catalogFromRequest(array $query): array
    {
        $pageSize = max(1, min(48, (int) light_config('page_size', 24)));
        $page = max(1, (int) ($query['page'] ?? 1));
        $search = trim((string) ($query['q'] ?? $query['search'] ?? ''));
        $sort = trim((string) ($query['sort'] ?? 'number:asc'));
        if ($sort === '') {
            $sort = 'number:asc';
        }

        $facets = [];
        foreach (self::FACET_KEYS as $key) {
            $facets[$key] = self::parseList($query[$key] ?? null);
        }

        // الافتراضي: متوفر + يحوي صورة. إرسال قيمة فارغة يعني «الكل».
        if (!array_key_exists('isAvailable', $query)) {
            $isAvailable = true;
        } else {
            $isAvailable = self::parseBool($query['isAvailable'] ?? null);
        }
        if (!array_key_exists('hasImage', $query)) {
            $hasImage = true;
        } else {
            $hasImage = self::parseBool($query['hasImage'] ?? null);
        }

        $storeGuids = LocalSettingsStore::storeGuids();
        $apiQuery = array_filter([
            'page' => $page,
            'pageSize' => $pageSize,
            'search' => $search !== '' ? $search : null,
            'sort' => $sort,
            'materialTypes' => $facets['materialTypes'] !== [] ? implode(',', $facets['materialTypes']) : null,
            'manufacturers' => $facets['manufacturers'] !== [] ? implode(',', $facets['manufacturers']) : null,
            'ageCategories' => $facets['ageCategories'] !== [] ? implode(',', $facets['ageCategories']) : null,
            'sizeRanges' => $facets['sizeRanges'] !== [] ? implode(',', $facets['sizeRanges']) : null,
            'countryOfOrigins' => $facets['countryOfOrigins'] !== [] ? implode(',', $facets['countryOfOrigins']) : null,
            'storeGuids' => $storeGuids !== [] ? implode(',', $storeGuids) : null,
            'isAvailable' => $isAvailable === null ? null : ($isAvailable ? 'true' : 'false'),
            'hasImage' => $hasImage === null ? null : ($hasImage ? 'true' : 'false'),
            'includeResultFilters' => 'true',
        ], static fn ($v) => $v !== null && $v !== '');

        try {
            $materials = AmineClient::get('/api/materials', $apiQuery, 45);
        } catch (\Throwable $e) {
            return self::emptyResult($page, $pageSize, $search, $sort, $facets, $isAvailable, $hasImage, $e->getMessage());
        }

        if (!$materials['ok']) {
            $error = trim((string) ($materials['error'] ?? ''));
            if ($error === '') {
                $error = 'تعذر جلب المواد من الأمين (رمز ' . (int) ($materials['status'] ?? 0) . ')';
            }

            return self::emptyResult($page, $pageSize, $search, $sort, $facets, $isAvailable, $hasImage, $error);
        }

        $data = is_array($materials['data'] ?? null) ? $materials['data'] : [];
        $items = $data['items'] ?? $data['Items'] ?? [];
        if (!is_array($items)) {
            $items = [];
        }

        $products = [];
        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            $products[] = self::normalizeProduct($row);
        }

        // عند عرض الكل: المتوفر أولاً داخل الصفحة الحالية
        if ($isAvailable === null) {
            usort($products, static function (array $a, array $b): int {
                $av = !empty($a['isAvailable']) ? 0 : 1;
                $bv = !empty($b['isAvailable']) ? 0 : 1;

                return $av <=> $bv;
            });
        }

        $totalCount = (int) ($data['totalCount'] ?? $data['TotalCount'] ?? count($products));
        $pageSize = max(1, (int) ($data['pageSize'] ?? $data['PageSize'] ?? $pageSize));
        $page = max(1, (int) ($data['page'] ?? $data['Page'] ?? $page));
        $totalPages = max(1, (int) ceil($totalCount / $pageSize));

        $resultFilters = self::normalizeResultFilters(
            $data['resultFilters'] ?? $data['ResultFilters'] ?? []
        );

        if ($resultFilters === []) {
            $resultFilters = self::fetchResultFilters($apiQuery);
        }

        $filterOptions = self::fetchFilterOptions();

        return [
            'ok' => true,
            'products' => $products,
            'totalCount' => $totalCount,
            'page' => $page,
            'pageSize' => $pageSize,
            'totalPages' => $totalPages,
            'rangeStart' => $totalCount === 0 ? 0 : (($page - 1) * $pageSize + 1),
            'rangeEnd' => min($totalCount, $page * $pageSize),
            'resultFilters' => $resultFilters,
            'filterOptions' => $filterOptions,
            'apiError' => null,
            'filters' => [
                'q' => $search,
                'sort' => $sort,
                'isAvailable' => $isAvailable,
                'hasImage' => $hasImage,
                'materialTypes' => $facets['materialTypes'],
                'manufacturers' => $facets['manufacturers'],
                'ageCategories' => $facets['ageCategories'],
                'sizeRanges' => $facets['sizeRanges'],
                'countryOfOrigins' => $facets['countryOfOrigins'],
            ],
            'mode' => 'catalog_only',
            'display' => [
                'show_price' => true,
                'show_quantity' => true,
                'allow_cart' => true,
                'allow_order' => false,
                'show_images' => true,
            ],
        ];
    }

    /**
     * @param array<string, scalar|null> $materialsQuery
     * @return array<string, list<array{value: string, count: int|null}>>
     */
    private static function fetchResultFilters(array $materialsQuery): array
    {
        $facetQuery = $materialsQuery;
        unset($facetQuery['page'], $facetQuery['pageSize'], $facetQuery['sort'], $facetQuery['includeResultFilters']);
        try {
            $response = AmineClient::get('/api/materials/result-filters', $facetQuery, 45);
        } catch (\Throwable) {
            return [];
        }
        if (!$response['ok'] || !is_array($response['data'] ?? null)) {
            return [];
        }

        return self::normalizeResultFilters($response['data']);
    }

    /** @return array<string, list<string>> */
    private static function fetchFilterOptions(): array
    {
        try {
            $response = AmineClient::get('/api/materials/filter-options', [], 30);
        } catch (\Throwable) {
            return self::emptyFilterOptions();
        }
        if (!$response['ok'] || !is_array($response['data'] ?? null)) {
            return self::emptyFilterOptions();
        }
        $data = $response['data'];
        $out = self::emptyFilterOptions();
        foreach (self::FACET_KEYS as $key) {
            $pascal = ucfirst($key);
            $source = $data[$key] ?? $data[$pascal] ?? [];
            if (!is_array($source)) {
                continue;
            }
            $values = [];
            foreach ($source as $row) {
                $value = trim((string) (is_array($row) ? ($row['value'] ?? $row['Value'] ?? $row['name'] ?? $row['Name'] ?? '') : $row));
                if ($value !== '') {
                    $values[] = $value;
                }
            }
            $out[$key] = array_values(array_unique($values));
        }

        return $out;
    }

    /** @return array<string, list<string>> */
    private static function emptyFilterOptions(): array
    {
        $out = [];
        foreach (self::FACET_KEYS as $key) {
            $out[$key] = [];
        }

        return $out;
    }

    /**
     * @param mixed $raw
     * @return array<string, list<array{value: string, count: int|null}>>
     */
    private static function normalizeResultFilters(mixed $raw): array
    {
        $out = [];
        foreach (self::FACET_KEYS as $key) {
            $out[$key] = [];
        }
        if (!is_array($raw)) {
            return $out;
        }

        foreach (self::FACET_KEYS as $key) {
            $pascal = ucfirst($key);
            $source = $raw[$key] ?? $raw[$pascal] ?? null;
            if (!is_array($source)) {
                continue;
            }
            $seen = [];
            foreach ($source as $row) {
                if (is_array($row)) {
                    $value = trim((string) ($row['value'] ?? $row['Value'] ?? $row['name'] ?? $row['Name'] ?? ''));
                    $count = isset($row['count']) && is_numeric($row['count'])
                        ? (int) $row['count']
                        : (isset($row['Count']) && is_numeric($row['Count']) ? (int) $row['Count'] : null);
                } else {
                    $value = trim((string) $row);
                    $count = null;
                }
                if ($value === '' || isset($seen[$value])) {
                    continue;
                }
                $seen[$value] = true;
                $out[$key][] = ['value' => $value, 'count' => $count];
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $row */
    private static function normalizeProduct(array $row): array
    {
        $guid = trim((string) ($row['materialGuid'] ?? $row['MaterialGuid'] ?? $row['guid'] ?? ''));
        $imageGuid = trim((string) (
            $row['productImageGuid']
            ?? $row['ProductImageGuid']
            ?? $row['pictureGuid']
            ?? $row['PictureGuid']
            ?? ''
        ));
        if ($imageGuid === '00000000-0000-0000-0000-000000000000') {
            $imageGuid = '';
        }

        $packaging = self::firstPositiveFloat($row, [
            'packageConversionFactor', 'PackageConversionFactor', 'packaging', 'pcsPerBox', 'PcsPerBox',
        ], 1.0);
        $qty = self::firstFloat($row, ['warehouseQuantity', 'WarehouseQuantity'], 0.0);
        $unitSp = self::firstFloat($row, ['unitSalePriceSyp', 'UnitSalePriceSyp'], 0.0);
        $unitUsd = self::firstFloat($row, ['unitSalePriceUsd', 'UnitSalePriceUsd'], 0.0);
        $primaryUnit = trim((string) ($row['primaryUnit'] ?? $row['PrimaryUnit'] ?? '')) ?: 'قطعة';
        $packageUnit = trim((string) ($row['packageUnit'] ?? $row['PackageUnit'] ?? '')) ?: 'طرد';
        $packages = $packaging > 0 ? ($qty / $packaging) : $qty;
        $isAvailable = $row['isAvailable'] ?? $row['IsAvailable'] ?? null;
        if ($isAvailable === null) {
            $isAvailable = $qty > 0;
        } else {
            $isAvailable = (bool) $isAvailable;
        }

        return [
            'materialGuid' => $guid,
            'name' => trim((string) ($row['name'] ?? $row['Name'] ?? '')) ?: '-',
            'materialCode' => trim((string) ($row['materialCode'] ?? $row['MaterialCode'] ?? '')),
            'materialType' => trim((string) ($row['materialType'] ?? $row['MaterialType'] ?? '')),
            'manufacturer' => trim((string) ($row['manufacturer'] ?? $row['Manufacturer'] ?? '')),
            'ageCategory' => trim((string) ($row['ageCategory'] ?? $row['AgeCategory'] ?? '')),
            'sizeRange' => trim((string) ($row['sizeRange'] ?? $row['SizeRange'] ?? '')),
            'countryOfOrigin' => trim((string) ($row['countryOfOrigin'] ?? $row['CountryOfOrigin'] ?? '')),
            'primaryUnit' => $primaryUnit,
            'packageUnit' => $packageUnit,
            'packaging' => $packaging,
            'warehouseQuantity' => $qty,
            'packagesAvailable' => $packages,
            'unitSalePriceSyp' => $unitSp,
            'unitSalePriceUsd' => $unitUsd,
            'packageSalePriceSyp' => $unitSp * $packaging,
            'packageSalePriceUsd' => $unitUsd * $packaging,
            'productImageGuid' => $imageGuid,
            'imageUrl' => $imageGuid !== '' ? 'image.php?id=' . rawurlencode($imageGuid) . '&thumb=1' : '',
            'isAvailable' => $isAvailable,
        ];
    }

    /**
     * @param array<string, list<string>> $facets
     * @return array<string, mixed>
     */
    private static function emptyResult(
        int $page,
        int $pageSize,
        string $search,
        string $sort,
        array $facets,
        ?bool $isAvailable,
        ?bool $hasImage,
        string $error
    ): array {
        return [
            'ok' => false,
            'products' => [],
            'totalCount' => 0,
            'page' => $page,
            'pageSize' => $pageSize,
            'totalPages' => 1,
            'rangeStart' => 0,
            'rangeEnd' => 0,
            'resultFilters' => array_fill_keys(self::FACET_KEYS, []),
            'filterOptions' => self::emptyFilterOptions(),
            'apiError' => $error,
            'filters' => [
                'q' => $search,
                'sort' => $sort,
                'isAvailable' => $isAvailable,
                'hasImage' => $hasImage,
                'materialTypes' => $facets['materialTypes'],
                'manufacturers' => $facets['manufacturers'],
                'ageCategories' => $facets['ageCategories'],
                'sizeRanges' => $facets['sizeRanges'],
                'countryOfOrigins' => $facets['countryOfOrigins'],
            ],
            'mode' => 'catalog_only',
            'display' => [
                'show_price' => true,
                'show_quantity' => true,
                'allow_cart' => true,
                'allow_order' => false,
                'show_images' => true,
            ],
        ];
    }

    /** @return list<string> */
    private static function parseList(mixed $value): array
    {
        if (is_array($value)) {
            $parts = $value;
        } elseif (is_string($value) && $value !== '') {
            $parts = preg_split('/\s*,\s*/', $value) ?: [];
        } else {
            return [];
        }
        $out = [];
        foreach ($parts as $part) {
            $part = trim((string) $part);
            if ($part !== '') {
                $out[] = $part;
            }
        }

        return array_values(array_unique($out));
    }

    private static function parseBool(mixed $value): ?bool
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_bool($value)) {
            return $value;
        }
        $text = strtolower(trim((string) $value));
        if (in_array($text, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($text, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }

        return null;
    }

    /** @param list<string> $keys */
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

    /** @param list<string> $keys */
    private static function firstPositiveFloat(array $row, array $keys, float $default): float
    {
        $value = self::firstFloat($row, $keys, 0.0);

        return $value > 0 ? $value : $default;
    }
}
