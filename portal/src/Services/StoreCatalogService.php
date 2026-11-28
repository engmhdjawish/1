<?php

declare(strict_types=1);

namespace Portal\Services;

use Portal\Auth\CustomerSession;
use Portal\Support\ResponseCache;
use Portal\Support\SessionGate;
use Portal\Support\StorePricePreference;

final class StoreCatalogService
{
    /** @var array{show_price: bool, show_quantity: bool, allow_cart: bool, allow_order: bool, show_images: bool, price_mode: string}|null */
    private static ?array $displayOptionsCache = null;

    /** @var array<string, mixed>|null */
    private static ?array $activePolicyCache = null;

    /** @var array<string, array<string, mixed>|null> */
    private static array $materialLookupCache = [];

    private static bool $activePolicyResolved = false;

    private static function policyFlag(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value === 1;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['1', 't', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'f', 'false', 'no', 'off', ''], true)) {
                return false;
            }
        }

        return (bool) $value;
    }

    /** @return array{show_price: bool, show_quantity: bool, allow_cart: bool, allow_order: bool, show_images: bool, price_mode: string} */
    public static function guestDisplayOptions(): array
    {
        static $guestDisplayCache = null;
        if ($guestDisplayCache !== null) {
            return $guestDisplayCache;
        }

        $policy = StorePolicyService::guestPolicy();
        if ($policy === null) {
            $guestDisplayCache = [
                'show_price' => false,
                'show_quantity' => false,
                'allow_cart' => false,
                'allow_order' => false,
                'show_images' => true,
                'price_mode' => 'none',
            ];

            return $guestDisplayCache;
        }

        $showPrice = self::policyFlag($policy['show_price'] ?? false);
        $guestDisplayCache = \Portal\Support\PortalLite::applyDisplayOptions([
            'show_price' => $showPrice,
            'show_quantity' => self::policyFlag($policy['show_quantity'] ?? false),
            'allow_cart' => self::policyFlag($policy['allow_cart'] ?? false),
            'allow_order' => self::policyFlag($policy['allow_order'] ?? false),
            'show_images' => true,
            'price_mode' => StorePricePreference::priceModeForDisplay($showPrice),
        ]);

        return $guestDisplayCache;
    }

    /** @return array{show_price: bool, show_quantity: bool, allow_cart: bool, allow_order: bool, show_images: bool, price_mode: string} */
    public static function displayOptions(): array
    {
        if (self::$displayOptionsCache !== null) {
            return self::$displayOptionsCache;
        }

        $policy = self::activePolicy();
        $staffViewer = !CustomerSession::check() && \Portal\Auth\WebSession::check();
        if ($policy === null) {
            $showPrice = $staffViewer && \Portal\Auth\WebSession::hasPermission('store.view_prices');
            $showQuantity = $staffViewer && \Portal\Auth\WebSession::hasPermission('store.view_stock');
            self::$displayOptionsCache = [
                'show_price' => $showPrice,
                'show_quantity' => $showQuantity,
                'allow_cart' => false,
                'allow_order' => false,
                'show_images' => true,
                'price_mode' => StorePricePreference::priceModeForDisplay($showPrice),
            ];

            return self::$displayOptionsCache;
        }

        $showPrice = self::policyFlag($policy['show_price'] ?? false);
        $showQuantity = self::policyFlag($policy['show_quantity'] ?? false);
        // Staff visibility is permission-gated, not guest-policy: prices/stock
        // only appear when the employee has store.view_prices / store.view_stock.
        if ($staffViewer) {
            $showPrice = \Portal\Auth\WebSession::hasPermission('store.view_prices');
            $showQuantity = \Portal\Auth\WebSession::hasPermission('store.view_stock');
        }

        self::$displayOptionsCache = \Portal\Support\PortalLite::applyDisplayOptions([
            'show_price' => $showPrice,
            'show_quantity' => $showQuantity,
            'allow_cart' => self::policyFlag($policy['allow_cart'] ?? false),
            'allow_order' => self::policyFlag($policy['allow_order'] ?? false),
            'show_images' => true,
            'price_mode' => StorePricePreference::priceModeForDisplay($showPrice),
        ]);

        return self::$displayOptionsCache;
    }

    /**
     * خيارات عرض صفحة المتجر — لا تسمح لسياق القسم بتجاوز سياسة الوصول للأسعار.
     *
     * @param array<string, mixed>|null $sectionContext
     * @return array{show_price: bool, show_quantity: bool, allow_cart: bool, allow_order: bool, show_images: bool, price_mode: string}
     */
    public static function storePageDisplayOptions(?array $sectionContext = null): array
    {
        $policyDisplay = self::displayOptions();
        if ($sectionContext === null || !is_array($sectionContext['display_options'] ?? null)) {
            return $policyDisplay;
        }

        if (!function_exists('section_catalog_display_options')) {
            require dirname(__DIR__, 2) . '/views/helpers.php';
        }

        $merged = section_catalog_display_options(
            $sectionContext['display_options'],
            $policyDisplay
        );

        if (!(bool) ($policyDisplay['show_price'] ?? false)) {
            $merged['show_price'] = false;
            $merged['price_mode'] = 'none';
        }

        return \Portal\Support\PortalLite::applyDisplayOptions($merged);
    }

    /** هل يُعرض مبدّل العملة في الهيدر (سياسة الوصول أو أقسام رئيسية بأسعار). */
    public static function headerShowsPriceCurrency(?string $pagePath = null): bool
    {
        $display = self::displayOptions();
        if ((bool) ($display['show_price'] ?? false)) {
            return true;
        }

        $pagePath ??= \Portal\Support\PortalUrl::requestPath();
        if (in_array($pagePath, ['/store.php', '/product.php'], true)) {
            return false;
        }

        $isSharePath = $pagePath === '/share.php'
            || $pagePath === '/s.php'
            || str_starts_with((string) $pagePath, '/s/');
        if (!in_array($pagePath, ['/index.php', '/', '/share.php', '/home-next.php', '/home-lab.php'], true) && !$isSharePath) {
            return false;
        }

        if (!function_exists('section_price_display_state')) {
            require dirname(__DIR__, 2) . '/views/helpers.php';
        }

        $sectionDisplays = array_merge(
            HomeSectionService::activeSectionDisplayOptions(),
            SpecialOfferService::activeHomeOfferDisplayOptions()
        );

        foreach ($sectionDisplays as $sectionDisplay) {
            $state = section_price_display_state($sectionDisplay, $display, 'home');
            if ($state['show_any_price']) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed>|null */
    public static function activePolicy(): ?array
    {
        if (self::$activePolicyResolved) {
            return self::$activePolicyCache;
        }

        self::$activePolicyResolved = true;

        if (CustomerSession::check()) {
            $customer = CustomerSession::customer();
            $policyId = trim((string) ($customer['access_policy_id'] ?? ''));
            $parsed = $policyId !== ''
                ? AccessPolicyService::parsedFiltersForPolicyId($policyId)
                : [
                    'rules' => AccessPolicyService::defaultFilterRules(),
                    'store_options' => AccessPolicyService::defaultStoreOptions(),
                ];

            self::$activePolicyCache = [
                'id' => $policyId,
                'show_price' => self::policyFlag($customer['show_price'] ?? false),
                'show_quantity' => self::policyFlag($customer['show_quantity'] ?? false),
                'allow_cart' => self::policyFlag($customer['allow_cart'] ?? false),
                'allow_order' => self::policyFlag($customer['allow_order'] ?? false),
                'name_ar' => 'عميل مسجّل',
                'filter_rules' => $parsed['rules'],
                'store_options' => $parsed['store_options'],
            ];

            return self::$activePolicyCache;
        }

        $guestPolicy = StorePolicyService::guestPolicy();
        if ($guestPolicy === null) {
            self::$activePolicyCache = null;

            return null;
        }

        $policyId = trim((string) ($guestPolicy['id'] ?? ''));
        $parsed = $policyId !== ''
            ? AccessPolicyService::parsedFiltersForPolicyId($policyId)
            : [
                'rules' => AccessPolicyService::defaultFilterRules(),
                'store_options' => AccessPolicyService::defaultStoreOptions(),
            ];
        $guestPolicy['filter_rules'] = $parsed['rules'];
        $guestPolicy['store_options'] = $parsed['store_options'];

        self::$activePolicyCache = $guestPolicy;

        return self::$activePolicyCache;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{show_price: bool, show_quantity: bool, allow_cart: bool, allow_order: bool, show_images: bool, price_mode: string}
     */
    public static function displayOptionsForCartContext(array $input = [], bool $useSessionFallback = true): array
    {
        $display = self::displayOptions();
        if (!function_exists('section_catalog_display_options')) {
            require dirname(__DIR__, 2) . '/views/helpers.php';
        }

        $section = trim((string) ($input['store_section'] ?? ''));
        $offer = trim((string) ($input['store_offer'] ?? ''));
        if ($useSessionFallback && $section === '' && $offer === '') {
            $ctx = $_SESSION['store_cart_context'] ?? null;
            if (is_array($ctx)) {
                $section = trim((string) ($ctx['section'] ?? ''));
                $offer = trim((string) ($ctx['offer'] ?? ''));
            }
        }

        $sectionContext = CatalogSectionResolver::resolve($section, $offer);
        if ($sectionContext === null) {
            return $display;
        }

        $sectionDisplay = is_array($sectionContext['display_options'] ?? null)
            ? $sectionContext['display_options']
            : [];

        return \Portal\Support\PortalLite::applyDisplayOptions(
            section_catalog_display_options($sectionDisplay, $display)
        );
    }

    /**
     * Allowed store GUIDs from the active access policy, optionally merged with a section context.
     *
     * @return list<string>
     */
    public static function resolvedPolicyStoreGuids(?array $sectionContext = null): array
    {
        $policy = self::activePolicy();
        if ($policy === null) {
            return [];
        }

        $policyRules = is_array($policy['filter_rules'] ?? null) ? $policy['filter_rules'] : [];
        if ($sectionContext !== null) {
            $sectionRules = is_array($sectionContext['filter_rules'] ?? null) ? $sectionContext['filter_rules'] : [];
            $policyRules = self::mergeFilterRuleSets($policyRules, $sectionRules);
        }

        return self::parseList($policyRules['store_guids'] ?? []);
    }

    /** @param array<string, mixed> $overlayRules @return array<string, mixed> */
    public static function mergePolicyFilterRules(array $overlayRules): array
    {
        $policy = self::activePolicy();
        if ($policy === null) {
            return $overlayRules;
        }

        $policyRules = is_array($policy['filter_rules'] ?? null) ? $policy['filter_rules'] : [];

        return self::mergeFilterRuleSets($policyRules, $overlayRules);
    }

    /**
     * Trial-store signal for materials the live catalog hides.
     * Explicit isAvailable=false, or a present warehouse quantity that is not positive.
     * Missing quantity alone is not treated as unavailable.
     *
     * @param array<string, mixed> $product
     */
    public static function materialIsUnavailable(array $product): bool
    {
        $flag = $product['isAvailable'] ?? $product['IsAvailable'] ?? null;
        if (is_string($flag)) {
            $normalized = strtolower(trim($flag));
            if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
                return true;
            }
            if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                $flag = true;
            }
        }
        if ($flag === false || $flag === 0) {
            return true;
        }

        $hasQty = array_key_exists('warehouseQuantity', $product) || array_key_exists('WarehouseQuantity', $product);
        if (!$hasQty) {
            return false;
        }
        $qty = $product['warehouseQuantity'] ?? $product['WarehouseQuantity'] ?? null;
        if ($qty === null || $qty === '' || (is_string($qty) && !is_numeric($qty))) {
            return false;
        }

        return (float) $qty <= 0;
    }

    /**
     * Remove unavailable materials from one catalog page.
     * Called by the trial store only; catalogFromRequest is unchanged.
     *
     * @param array<string, mixed> $catalog
     * @return array{catalog: array<string, mixed>, stripped: list<array<string, mixed>>}
     */
    public static function separateUnavailableProducts(array $catalog): array
    {
        $products = is_array($catalog['products'] ?? null) ? $catalog['products'] : [];
        $kept = [];
        $stripped = [];
        foreach ($products as $product) {
            if (!is_array($product)) {
                continue;
            }
            if (self::materialIsUnavailable($product)) {
                $stripped[] = $product;
                continue;
            }
            $kept[] = $product;
        }
        $catalog['products'] = $kept;
        if ($stripped !== []) {
            $catalog['totalCount'] = max(0, (int) ($catalog['totalCount'] ?? 0) - count($stripped));
        }

        return ['catalog' => $catalog, 'stripped' => $stripped];
    }

    /**
     * Keep a mixed trial-store page in its existing order.
     * Null availability keeps every row. True drops coming-soon rows. False keeps only those.
     *
     * @param list<array<string, mixed>> $products
     * @return list<array<string, mixed>>
     */
    public static function scopeLabGridProducts(array $products, ?bool $isAvailable): array
    {
        $kept = [];
        foreach ($products as $product) {
            if (!is_array($product)) {
                continue;
            }
            $unavailable = self::materialIsUnavailable($product);
            if ($isAvailable === true && $unavailable) {
                continue;
            }
            if ($isAvailable === false && !$unavailable) {
                continue;
            }
            $kept[] = $product;
        }

        return $kept;
    }

    /**
     * Stable split for one trial-store list that is already in the live sort.
     * Available rows stay in that order. Unavailable rows follow, in that same order.
     *
     * @param list<array<string, mixed>> $products
     * @return list<array<string, mixed>>
     */
    public static function orderUnavailableLast(array $products): array
    {
        $available = [];
        $unavailable = [];
        foreach ($products as $product) {
            if (!is_array($product)) {
                continue;
            }
            if (self::materialIsUnavailable($product)) {
                $unavailable[] = $product;
                continue;
            }
            $available[] = $product;
        }

        return array_merge($available, $unavailable);
    }

    /**
     * Window inside a result set whose available rows occupy the front.
     *
     * @return array{availableOffset: int, availableLimit: int, unavailableOffset: int, unavailableLimit: int, total: int}
     */
    public static function labAvailabilityWindow(int $offset, int $limit, int $availableTotal, int $unavailableTotal): array
    {
        $offset = max(0, $offset);
        $limit = max(0, $limit);
        $availableTotal = max(0, $availableTotal);
        $unavailableTotal = max(0, $unavailableTotal);
        $total = $availableTotal + $unavailableTotal;
        $end = min($total, $offset + $limit);
        if ($offset >= $end) {
            return [
                'availableOffset' => 0,
                'availableLimit' => 0,
                'unavailableOffset' => 0,
                'unavailableLimit' => 0,
                'total' => $total,
            ];
        }

        $availableOffset = min($offset, $availableTotal);
        $availableEnd = min($end, $availableTotal);
        $unavailableOffset = max(0, $offset - $availableTotal);
        $unavailableEnd = max(0, $end - $availableTotal);

        return [
            'availableOffset' => $availableOffset,
            'availableLimit' => max(0, $availableEnd - $availableOffset),
            'unavailableOffset' => $unavailableOffset,
            'unavailableLimit' => max(0, $unavailableEnd - $unavailableOffset),
            'total' => $total,
        ];
    }

    /**
     * Catalog for /store.php, including search.
     * Available materials keep the base catalog order; coming-soon materials follow in that same sort.
     * Share-link visitors still use catalogFromRequest directly.
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public static function labCatalogFromRequest(array $query): array
    {
        unset($query['soon'], $query['storeGuids'], $query['minWarehouseQuantity'], $query['maxWarehouseQuantity']);
        self::$labMixedCatalog = true;
        self::$labSeasonOnly = trim((string) ($query['season'] ?? '')) === '1';
        try {
            return self::catalogFromRequest($query);
        } finally {
            self::$labMixedCatalog = false;
            self::$labSeasonOnly = false;
        }
    }

    /**
     * Unavailable materials for /store.php.
     * Same policy, section, and request filters as the live store, with availability inverted
     * and without the sellable minimum quantity that hides zero-stock rows.
     *
     * @param array<string, mixed> $query
     * @return array{products: list<array<string, mixed>>, totalCount: int, page: int, pageSize: int, totalPages: int, apiError: string|null}
     */
    public static function comingSoonFromRequest(array $query, int $pageSize = 12): array
    {
        $pageSize = max(1, min(24, $pageSize));
        $page = max(1, (int) ($query['soon'] ?? 1));
        try {
            return self::comingSoonFromRequestUnsafe($query, $page, $pageSize);
        } catch (\Throwable $exception) {
            error_log('comingSoonFromRequest: ' . $exception->getMessage());

            return self::emptyComingSoonResult($page, $pageSize, AmineAvailabilityService::userMessage());
        }
    }

    /** @param array<string, mixed> $query */
    public static function catalogFromRequest(array $query): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $pageSize = 24;
        $sectionContext = CatalogSectionResolver::resolve(
            trim((string) ($query['section'] ?? '')),
            trim((string) ($query['offer'] ?? ''))
        );

        if ($sectionContext !== null) {
            $policy = self::activePolicy();
            if ($policy === null) {
                return self::emptyCatalogResult($page, $pageSize, 'لم تُضبط سياسة عرض المتجر بعد.');
            }

            $storeOptions = is_array($policy['store_options'] ?? null)
                ? $policy['store_options']
                : AccessPolicyService::defaultStoreOptions();
            $visibleClientFilters = AccessPolicyService::resolvedVisibleClientFilters($storeOptions);
            $sectionRules = is_array($sectionContext['filter_rules'] ?? null) ? $sectionContext['filter_rules'] : [];
            $policyRules = is_array($policy['filter_rules'] ?? null) ? $policy['filter_rules'] : [];
            $lockedClientFilters = array_values(array_unique(array_merge(
                self::lockedPolicyClientFilters($policyRules),
                self::lockedSectionClientFilters($sectionRules)
            )));
            $isClientFilterVisible = static function (string $code) use ($visibleClientFilters, $lockedClientFilters): bool {
                if (in_array($code, $lockedClientFilters, true)) {
                    return false;
                }

                return in_array($code, $visibleClientFilters, true);
            };
            $requestFilters = self::parseRequestFilters($query, $storeOptions, $isClientFilterVisible);

            if ((string) ($sectionContext['selection_mode'] ?? '') === 'manual') {
                $catalog = self::catalogFromManualSection($sectionContext, $page, $pageSize, $requestFilters, $lockedClientFilters);

                return self::attachPolicyCatalogMeta($catalog, $storeOptions, $visibleClientFilters);
            }

            $catalog = self::catalogFromFilterSection($sectionContext, $page, $pageSize, $requestFilters, $lockedClientFilters);

            return self::attachPolicyCatalogMeta($catalog, $storeOptions, $visibleClientFilters);
        }

        $policy = self::activePolicy();
        if ($policy === null) {
            return self::emptyCatalogResult($page, $pageSize, 'لم تُضبط سياسة عرض المتجر بعد.');
        }

        $storeOptions = is_array($policy['store_options'] ?? null)
            ? $policy['store_options']
            : AccessPolicyService::defaultStoreOptions();
        $visibleClientFilters = AccessPolicyService::resolvedVisibleClientFilters($storeOptions);
        $allowClientFilters = $visibleClientFilters !== [];
        $isClientFilterVisible = static fn (string $code): bool => in_array($code, $visibleClientFilters, true);
        $requestFilters = self::parseRequestFilters($query, $storeOptions, $isClientFilterVisible);
        $policyRules = is_array($policy['filter_rules'] ?? null) ? $policy['filter_rules'] : [];
        $seasonGuids = self::$labMixedCatalog ? StoreSeasonService::priorityGroupGuids() : [];
        $seasonOnly = self::$labSeasonOnly && $seasonGuids !== [];
        if ($seasonOnly) {
            $picked = array_values(array_intersect($requestFilters['groupGuids'], $seasonGuids));
            $requestFilters['groupGuids'] = $picked !== [] ? $picked : $seasonGuids;
        }

        $cachedCatalog = self::readCatalogCache($query, $policy);
        if ($cachedCatalog !== null) {
            $cachedCatalog = self::applyPolicyScopeToCachedCatalog($cachedCatalog, $policy, $sectionContext);

            return self::attachClientFiltersPayload($cachedCatalog, $query);
        }

        $search = $requestFilters['search'];
        $sort = $requestFilters['sort'];
        $materialTypes = $requestFilters['materialTypes'];
        $manufacturers = $requestFilters['manufacturers'];
        $ageCategories = $requestFilters['ageCategories'];
        $sizeRanges = $requestFilters['sizeRanges'];
        $countryOfOrigins = $requestFilters['countryOfOrigins'];
        $groupGuids = $requestFilters['groupGuids'];
        $storeGuids = $requestFilters['storeGuids'];
        $isAvailable = $requestFilters['isAvailable'];
        $hasImage = $requestFilters['hasImage'];

        $contextOfferSlug = self::contextOfferSlug($sectionContext);

        $products = [];
        $totalCount = 0;
        $resultFilters = [];
        $apiError = null;

        $mergedFilters = self::mergeCatalogFilters($policyRules, $requestFilters);
        if ($mergedFilters['has_conflict']) {
            return self::emptyCatalogResult(
                $page,
                $pageSize,
                'لا توجد مواد مطابقة لسياسة الوصول والفلاتر المحددة.',
                $storeOptions,
                $requestFilters,
                $sectionContext,
                self::lockedClientFilters($policyRules)
            );
        }

        $forcedPolicyStoreGuids = self::parseList($policyRules['store_guids'] ?? []);
        if ($forcedPolicyStoreGuids !== []) {
            $mergedFilters['storeGuids'] = $forcedPolicyStoreGuids;
            if (!self::labSkipsSellableStock($requestFilters['isAvailable'] ?? null) && ($mergedFilters['isAvailable'] ?? null) !== false) {
                $mergedFilters['isAvailable'] = true;
            }
        }

        $search = $mergedFilters['search'];
        $materialTypes = $mergedFilters['materialTypes'];
        $manufacturers = $mergedFilters['manufacturers'];
        $ageCategories = $mergedFilters['ageCategories'];
        $sizeRanges = $mergedFilters['sizeRanges'];
        $countryOfOrigins = $mergedFilters['countryOfOrigins'];
        $groupGuids = $mergedFilters['groupGuids'];
        $storeGuids = $mergedFilters['storeGuids'];
        $isAvailable = $mergedFilters['isAvailable'];
        $hasImage = $mergedFilters['hasImage'];
        $lockedClientFilters = self::lockedClientFilters($policyRules);
        $sellableMode = self::shouldApplySellableStockFilter();
        $sellableFilter = self::shouldFilterSellableStock();
        $labOpenStock = self::labSkipsSellableStock($requestFilters['isAvailable'] ?? null);
        if (!$labOpenStock && ($sellableMode || $sellableFilter) && $mergedFilters['minWarehouseQuantity'] === null) {
            $mergedFilters['minWarehouseQuantity'] = self::sellableMinWarehouseQuantity();
        }
        $liveMinWarehouseQuantity = $mergedFilters['minWarehouseQuantity'];
        if ($labOpenStock && $liveMinWarehouseQuantity === null && ($sellableMode || $sellableFilter)) {
            $liveMinWarehouseQuantity = self::sellableMinWarehouseQuantity();
        }
        $mergedFilters = self::applyLabStockWindow($mergedFilters, $requestFilters['isAvailable'] ?? null);
        $isAvailable = $mergedFilters['isAvailable'];

        $debugInlineFilters = trim((string) ($query['facetFilters'] ?? '')) === '1';
        $deferClientFilters = $allowClientFilters && !$debugInlineFilters;
        $includeResultFilters = $allowClientFilters && $debugInlineFilters;
        $seasonSplit = self::$labMixedCatalog && !$seasonOnly && !array_key_exists('sort', $query)
            ? self::labSeasonSplit($groupGuids, $seasonGuids)
            : null;

        try {
            if ($seasonSplit !== null) {
                $bothSides = self::labOrdersUnavailableLast($requestFilters['isAvailable'] ?? null);
                $segments = [];
                foreach ($bothSides ? [true, false] : [$isAvailable] as $available) {
                    foreach ([$seasonSplit['in'], $seasonSplit['out']] as $segmentGroups) {
                        $withFilters = $includeResultFilters && $segments === [];
                        $minQuantity = $bothSides
                            ? ($available ? $liveMinWarehouseQuantity : null)
                            : $mergedFilters['minWarehouseQuantity'];
                        $segments[] = static fn (int $apiPage, int $apiPageSize): array => self::fetchMaterialsExtended(
                            $apiPage,
                            $apiPageSize,
                            $search,
                            $sort,
                            $materialTypes,
                            $manufacturers,
                            $ageCategories,
                            $sizeRanges,
                            $countryOfOrigins,
                            $segmentGroups,
                            $storeGuids,
                            $available,
                            $hasImage,
                            false,
                            $withFilters && $apiPage === 1,
                            $minQuantity,
                            $mergedFilters['maxWarehouseQuantity'],
                            $mergedFilters['minUnitSalePriceSyp'],
                            $mergedFilters['maxUnitSalePriceSyp'],
                            $mergedFilters['minUnitSalePriceUsd'],
                            $mergedFilters['maxUnitSalePriceUsd'],
                            $mergedFilters['minUnitPurchasePriceUsd'],
                            $mergedFilters['maxUnitPurchasePriceUsd']
                        );
                    }
                }
                $stitched = self::fetchLabSegmentedPage($page, $pageSize, $segments, $contextOfferSlug);
                $products = $stitched['products'];
                if ($sellableFilter && !$labOpenStock) {
                    $products = StockReservationService::filterSellableProducts($products);
                }
                $totalCount = $stitched['totalCount'];
                $resultFilters = self::scopeResultFiltersForPolicy($stitched['resultFilters'], $policyRules);
                $apiError = $stitched['apiError'];
            } elseif ($sellableMode && !$labOpenStock) {
                $paged = self::fetchMaterialsWithSellablePaging(
                    $page,
                    $pageSize,
                    static function (int $apiPage, int $apiPageSize) use (
                        $search,
                        $sort,
                        $materialTypes,
                        $manufacturers,
                        $ageCategories,
                        $sizeRanges,
                        $countryOfOrigins,
                        $groupGuids,
                        $storeGuids,
                        $isAvailable,
                        $hasImage,
                        $mergedFilters,
                        $includeResultFilters
                    ): array {
                        return self::fetchMaterialsExtended(
                            $apiPage,
                            $apiPageSize,
                            $search,
                            $sort,
                            $materialTypes,
                            $manufacturers,
                            $ageCategories,
                            $sizeRanges,
                            $countryOfOrigins,
                            $groupGuids,
                            $storeGuids,
                            $isAvailable,
                            $hasImage,
                            false,
                            $includeResultFilters && $apiPage === 1,
                            $mergedFilters['minWarehouseQuantity'],
                            $mergedFilters['maxWarehouseQuantity'],
                            $mergedFilters['minUnitSalePriceSyp'],
                            $mergedFilters['maxUnitSalePriceSyp'],
                            $mergedFilters['minUnitSalePriceUsd'],
                            $mergedFilters['maxUnitSalePriceUsd'],
                            $mergedFilters['minUnitPurchasePriceUsd'],
                            $mergedFilters['maxUnitPurchasePriceUsd']
                        );
                    },
                    $contextOfferSlug
                );
                $products = $paged['products'];
                $totalCount = $paged['totalCount'];
                $resultFilters = $paged['resultFilters'];
                $apiError = $paged['apiError'];
            } elseif (self::labOrdersUnavailableLast($requestFilters['isAvailable'] ?? null)) {
                $stitched = self::fetchLabUnavailableLastPage(
                    $page,
                    $pageSize,
                    static function (int $apiPage, int $apiPageSize, bool $available) use (
                        $search,
                        $sort,
                        $materialTypes,
                        $manufacturers,
                        $ageCategories,
                        $sizeRanges,
                        $countryOfOrigins,
                        $groupGuids,
                        $storeGuids,
                        $hasImage,
                        $mergedFilters,
                        $includeResultFilters,
                        $liveMinWarehouseQuantity
                    ): array {
                        return self::fetchMaterialsExtended(
                            $apiPage,
                            $apiPageSize,
                            $search,
                            $sort,
                            $materialTypes,
                            $manufacturers,
                            $ageCategories,
                            $sizeRanges,
                            $countryOfOrigins,
                            $groupGuids,
                            $storeGuids,
                            $available,
                            $hasImage,
                            false,
                            $includeResultFilters && $available && $apiPage === 1,
                            $available ? $liveMinWarehouseQuantity : null,
                            $mergedFilters['maxWarehouseQuantity'],
                            $mergedFilters['minUnitSalePriceSyp'],
                            $mergedFilters['maxUnitSalePriceSyp'],
                            $mergedFilters['minUnitSalePriceUsd'],
                            $mergedFilters['maxUnitSalePriceUsd'],
                            $mergedFilters['minUnitPurchasePriceUsd'],
                            $mergedFilters['maxUnitPurchasePriceUsd']
                        );
                    },
                    $contextOfferSlug
                );
                $products = $stitched['products'];
                $totalCount = $stitched['totalCount'];
                $resultFilters = self::scopeResultFiltersForPolicy($stitched['resultFilters'], $policyRules);
                $apiError = $stitched['apiError'];
            } else {
                $materials = self::fetchMaterialsExtended(
                    $page,
                    $pageSize,
                    $search,
                    $sort,
                    $materialTypes,
                    $manufacturers,
                    $ageCategories,
                    $sizeRanges,
                    $countryOfOrigins,
                    $groupGuids,
                    $storeGuids,
                    $isAvailable,
                    $hasImage,
                    false,
                    $includeResultFilters,
                    $mergedFilters['minWarehouseQuantity'],
                    $mergedFilters['maxWarehouseQuantity'],
                    $mergedFilters['minUnitSalePriceSyp'],
                    $mergedFilters['maxUnitSalePriceSyp'],
                    $mergedFilters['minUnitSalePriceUsd'],
                    $mergedFilters['maxUnitSalePriceUsd'],
                    $mergedFilters['minUnitPurchasePriceUsd'],
                    $mergedFilters['maxUnitPurchasePriceUsd']
                );
                if ($materials['ok']) {
                    $data = is_array($materials['data'] ?? null) ? $materials['data'] : [];
                    $rawItems = $data['items'] ?? $data['Items'] ?? [];
                    $products = self::withOfferPricing(
                        is_array($rawItems) ? $rawItems : [],
                        $contextOfferSlug
                    );
                    if ($sellableFilter && !$labOpenStock) {
                        $products = StockReservationService::filterSellableProducts($products);
                    }
                    $totalCount = max(0, (int) ($data['totalCount'] ?? $data['TotalCount'] ?? 0));
                    $page = max(1, (int) ($data['page'] ?? $page));
                    $pageSize = max(1, (int) ($data['pageSize'] ?? $pageSize));
                    $resultFilters = self::extractResultFiltersFromApiData($data);
                    $resultFilters = self::scopeResultFiltersForPolicy($resultFilters, $policyRules);
                } else {
                    $apiError = self::extractApiError($materials);
                }
            }
            if ($sellableMode && $apiError === null) {
                $resultFilters = self::scopeResultFiltersForPolicy($resultFilters, $policyRules);
            }
        } catch (\Throwable $exception) {
            $apiError = $exception->getMessage();
        }

        $beforeScopeCount = count($products);
        $products = self::scopeCatalogProductsForPolicy($products, $policyRules, $isAvailable, $sectionContext, $storeGuids);
        if ($apiError === null && $beforeScopeCount > count($products)) {
            $removed = $beforeScopeCount - count($products);
            $totalCount = max(0, $totalCount - $removed);
            if ($products === []) {
                $totalCount = 0;
            }
        }

        $filterOptions = ['stores' => [], 'groups' => []];
        if ($allowClientFilters && !$deferClientFilters) {
            $filterOptions = self::getCachedFilterOptions();
            $independentFilters = self::fetchScopedResultFilters(
                $query,
                $sectionContext,
                $policyRules,
                $policyRules,
                $requestFilters
            );
            if (!self::resultFiltersAreEmpty($independentFilters)) {
                $resultFilters = self::mergeDisplayResultFilters(
                    $filterOptions,
                    $independentFilters,
                    $requestFilters,
                    self::shouldIncludeZeroCountFilterOptions($mergedFilters['isAvailable'] ?? null)
                );
            } elseif (
                self::resultFiltersAreEmpty($resultFilters)
                && !self::filterRulesHaveImplicitConstraints($policyRules)
            ) {
                $resultFilters = self::scopeResultFiltersForPolicy(
                    self::buildResultFiltersFromFilterOptions($filterOptions),
                    $policyRules
                );
            } elseif (!self::resultFiltersAreEmpty($resultFilters)) {
                $resultFilters = self::mergeDisplayResultFilters(
                    $filterOptions,
                    $resultFilters,
                    $requestFilters,
                    self::shouldIncludeZeroCountFilterOptions($mergedFilters['isAvailable'] ?? null)
                );
            }
        }
        if ($storeGuids !== [] || self::parseList($policyRules['store_guids'] ?? []) !== []) {
            $forcedStoreGuids = self::parseList($policyRules['store_guids'] ?? []);
            if ($forcedStoreGuids !== []) {
                $forcedStoreMap = array_flip(array_map('strtolower', $forcedStoreGuids));
                $filterOptions['stores'] = array_values(array_filter(
                    $filterOptions['stores'],
                    static fn (array $store): bool => isset($forcedStoreMap[strtolower((string) ($store['guid'] ?? ''))])
                ));
            }
        }

        $totalPages = max(1, (int) ceil($totalCount / max(1, $pageSize)));
        if ($page > $totalPages) {
            $page = $totalPages;
        }

        $displayFilters = self::buildFiltersState(
            $search,
            $sort,
            $materialTypes,
            $manufacturers,
            $ageCategories,
            $sizeRanges,
            $countryOfOrigins,
            $groupGuids,
            $storeGuids,
            $isAvailable,
            $hasImage,
            $sectionContext,
            $requestFilters
        );
        if ($seasonOnly) {
            $displayFilters['season'] = '1';
        }

        $catalogResult = [
            'products' => $products,
            'totalCount' => $totalCount,
            'page' => $page,
            'pageSize' => $pageSize,
            'totalPages' => $totalPages,
            'rangeStart' => $totalCount === 0 ? 0 : (($page - 1) * $pageSize + 1),
            'rangeEnd' => min($totalCount, $page * $pageSize),
            'resultFilters' => $resultFilters,
            'filterOptions' => $filterOptions,
            'apiError' => $apiError,
            'section_context' => $sectionContext,
            'locked_client_filters' => $lockedClientFilters,
            'store_options' => $storeOptions,
            'allow_client_filters' => $allowClientFilters,
            'filters_deferred' => $deferClientFilters,
            'filters_scoped' => $deferClientFilters,
            'filters' => $displayFilters,
            'policy_store_guids' => self::parseList($policyRules['store_guids'] ?? []),
            'policy_store_guids_applied' => $storeGuids,
        ];

        if (($apiError === null || $apiError === '') && !self::shouldRejectCachedCatalog($catalogResult)) {
            self::writeCatalogCache($query, $policy, $catalogResult);
        }

        if ($apiError !== null && $apiError !== '') {
            $stale = self::readStaleCatalogCache($query, $policy);
            if ($stale !== null) {
                $stale = self::applyPolicyScopeToCachedCatalog($stale, $policy, $sectionContext);
                $stale['apiError'] = AmineAvailabilityService::userMessage();
                $stale['catalog_stale'] = true;

                return self::attachClientFiltersPayload($stale, $query);
            }
            $catalogResult['apiError'] = AmineAvailabilityService::userMessage();
        }

        return self::attachClientFiltersPayload($catalogResult, $query);
    }

    /** @param array<string, mixed> $catalog @param array<string, mixed> $query @return array<string, mixed> */
    private static function attachClientFiltersPayload(array $catalog, array $query): array
    {
        if (!(bool) ($catalog['allow_client_filters'] ?? false) || !(bool) ($catalog['filters_deferred'] ?? false)) {
            return $catalog;
        }

        try {
            $catalog['client_filters_payload'] = self::getClientFiltersPayload($query);
        } catch (\Throwable) {
            $catalog['client_filters_payload'] = null;
        }

        return $catalog;
    }

    /** @param array<string, mixed> $sectionContext */
    private static function catalogFromManualSection(
        array $sectionContext,
        int $page,
        int $pageSize,
        array $requestFilters,
        array $lockedClientFilters = []
    ): array {
        if (self::activePolicy() === null) {
            return self::emptyCatalogResult($page, $pageSize, 'لم تُضبط سياسة عرض المتجر بعد.');
        }

        $guids = is_array($sectionContext['material_guids'] ?? null) ? $sectionContext['material_guids'] : [];
        $guids = array_values(array_unique(array_filter(array_map('strval', $guids), static fn (string $g): bool => trim($g) !== '')));

        $search = trim((string) ($requestFilters['search'] ?? ''));
        $sort = self::normalizeSort((string) ($requestFilters['sort'] ?? 'number:asc'));
        $materialTypes = self::parseList($requestFilters['materialTypes'] ?? []);
        $manufacturers = self::parseList($requestFilters['manufacturers'] ?? []);
        $ageCategories = self::parseList($requestFilters['ageCategories'] ?? []);
        $sizeRanges = self::parseList($requestFilters['sizeRanges'] ?? []);
        $countryOfOrigins = self::parseList($requestFilters['countryOfOrigins'] ?? []);
        $groupGuids = self::parseList($requestFilters['groupGuids'] ?? []);
        $hasImage = array_key_exists('hasImage', $requestFilters) ? $requestFilters['hasImage'] : null;
        $requestedAvailability = array_key_exists('isAvailable', $requestFilters) ? $requestFilters['isAvailable'] : null;

        $materialsByGuid = MaterialBatchService::fetchByGuids(
            $guids,
            25,
            self::resolvedPolicyStoreGuids($sectionContext)
        );
        $products = [];
        foreach ($guids as $guid) {
            $material = $materialsByGuid[$guid] ?? null;
            if (is_array($material)) {
                $products[] = $material;
            }
        }

        $policy = self::activePolicy();
        $policyRules = is_array($policy['filter_rules'] ?? null) ? $policy['filter_rules'] : [];
        if (self::labSkipsSellableStock(is_bool($requestedAvailability) ? $requestedAvailability : null)) {
            $products = self::mergeLabUnavailableProducts(
                $products,
                $guids,
                self::resolvedPolicyStoreGuids($sectionContext)
            );
        } else {
            $products = self::applySellableStockFilter($products);
        }
        $products = self::scopeCatalogProductsForPolicy(
            $products,
            $policyRules,
            self::$labMixedCatalog ? (is_bool($requestedAvailability) ? $requestedAvailability : null) : true,
            $sectionContext,
            []
        );

        // Facet options for this offer/section must come from its product set, not the full catalog.
        $filterOptions = self::buildFilterOptionsFromProducts($products);
        $resultFilters = self::buildResultFiltersFromProducts($products);

        $facetRules = [
            'keyword' => $search,
            'material_types' => $materialTypes,
            'age_categories' => $ageCategories,
            'manufacturers' => $manufacturers,
            'size_ranges' => $sizeRanges,
            'country_origins' => $countryOfOrigins,
            'group_guids' => $groupGuids,
            'is_available' => null,
            'has_image' => is_bool($hasImage) ? $hasImage : null,
        ];
        if ($facetRules['keyword'] !== ''
            || $materialTypes !== []
            || $ageCategories !== []
            || $manufacturers !== []
            || $sizeRanges !== []
            || $countryOfOrigins !== []
            || $groupGuids !== []
            || is_bool($hasImage)
        ) {
            $products = array_values(array_filter(
                $products,
                static fn (array $product): bool => SpecialOfferService::materialMatchesRules($product, $facetRules)
            ));
        }

        $products = self::sortProducts($products, $sort);
        if (self::$labMixedCatalog) {
            $products = self::orderUnavailableLast($products);
        }
        $totalCount = count($products);
        $totalPages = max(1, (int) ceil($totalCount / max(1, $pageSize)));
        $page = min(max(1, $page), $totalPages);
        $offset = ($page - 1) * $pageSize;
        // Price only the visible page — manual offers can be hundreds of GUIDs.
        $pageProducts = array_slice($products, $offset, $pageSize);
        $contextOfferSlug = self::contextOfferSlug($sectionContext);

        return [
            'products' => self::withOfferPricing($pageProducts, $contextOfferSlug),
            'totalCount' => $totalCount,
            'page' => $page,
            'pageSize' => $pageSize,
            'totalPages' => $totalPages,
            'rangeStart' => $totalCount === 0 ? 0 : ($offset + 1),
            'rangeEnd' => min($totalCount, $page * $pageSize),
            'resultFilters' => $resultFilters,
            'filterOptions' => $filterOptions,
            'apiError' => null,
            'section_context' => $sectionContext,
            'section_filter_summary' => [['label' => 'العرض', 'value' => 'منتجات محددة يدوياً']],
            'locked_client_filters' => $lockedClientFilters,
            'filters' => self::buildFiltersState(
                $search,
                $sort,
                $materialTypes,
                $manufacturers,
                $ageCategories,
                $sizeRanges,
                $countryOfOrigins,
                $groupGuids,
                [],
                is_bool($requestedAvailability) ? $requestedAvailability : null,
                is_bool($hasImage) ? $hasImage : null,
                $sectionContext,
                $requestFilters
            ),
        ];
    }

    /**
     * @param list<array<string, mixed>> $products
     * @return array{stores: list<array<string, mixed>>, groups: list<array<string, mixed>>, materialTypes: list<string>, manufacturers: list<string>, ageCategories: list<string>, sizeRanges: list<string>, countryOfOrigins: list<string>}
     */
    private static function buildFilterOptionsFromProducts(array $products): array
    {
        $collect = static function (string ...$keys) use ($products): array {
            $seen = [];
            $values = [];
            foreach ($products as $product) {
                if (!is_array($product)) {
                    continue;
                }
                $text = '';
                foreach ($keys as $key) {
                    $text = trim((string) ($product[$key] ?? ''));
                    if ($text !== '') {
                        break;
                    }
                }
                if ($text === '') {
                    continue;
                }
                $norm = function_exists('mb_strtolower') ? mb_strtolower($text) : strtolower($text);
                if (isset($seen[$norm])) {
                    continue;
                }
                $seen[$norm] = true;
                $values[] = $text;
            }
            natcasesort($values);

            return array_values($values);
        };

        $groups = [];
        $groupSeen = [];
        foreach ($products as $product) {
            if (!is_array($product)) {
                continue;
            }
            $guid = trim((string) ($product['groupGuid'] ?? $product['GroupGuid'] ?? ''));
            if ($guid === '' || isset($groupSeen[strtolower($guid)])) {
                continue;
            }
            $groupSeen[strtolower($guid)] = true;
            $groups[] = [
                'guid' => $guid,
                'code' => trim((string) ($product['groupCode'] ?? $product['GroupCode'] ?? '')),
                'name' => trim((string) ($product['groupName'] ?? $product['GroupName'] ?? '')),
            ];
        }

        return [
            'stores' => [],
            'groups' => $groups,
            'materialTypes' => $collect('materialType', 'MaterialType'),
            'manufacturers' => $collect('manufacturer', 'Manufacturer'),
            'ageCategories' => $collect('ageCategory', 'AgeCategory'),
            'sizeRanges' => $collect('sizeRange', 'SizeRange'),
            'countryOfOrigins' => $collect('countryOfOrigin', 'CountryOfOrigin'),
        ];
    }

    /**
     * @param list<array<string, mixed>> $products
     * @return array<string, list<array<string, mixed>>>
     */
    private static function buildResultFiltersFromProducts(array $products): array
    {
        $countFacet = static function (string ...$keys) use ($products): array {
            $counts = [];
            $labels = [];
            foreach ($products as $product) {
                if (!is_array($product)) {
                    continue;
                }
                $text = '';
                foreach ($keys as $key) {
                    $text = trim((string) ($product[$key] ?? ''));
                    if ($text !== '') {
                        break;
                    }
                }
                if ($text === '') {
                    continue;
                }
                $norm = function_exists('mb_strtolower') ? mb_strtolower($text) : strtolower($text);
                $labels[$norm] = $labels[$norm] ?? $text;
                $counts[$norm] = ($counts[$norm] ?? 0) + 1;
            }
            $items = [];
            foreach ($counts as $norm => $count) {
                $items[] = ['value' => $labels[$norm], 'count' => $count];
            }
            usort($items, static fn (array $a, array $b): int => strnatcasecmp((string) $a['value'], (string) $b['value']));

            return $items;
        };

        $groups = [];
        $groupCounts = [];
        $groupMeta = [];
        foreach ($products as $product) {
            if (!is_array($product)) {
                continue;
            }
            $guid = trim((string) ($product['groupGuid'] ?? $product['GroupGuid'] ?? ''));
            if ($guid === '') {
                continue;
            }
            $key = strtolower($guid);
            $groupCounts[$key] = ($groupCounts[$key] ?? 0) + 1;
            $groupMeta[$key] ??= [
                'guid' => $guid,
                'code' => trim((string) ($product['groupCode'] ?? $product['GroupCode'] ?? '')),
                'name' => trim((string) ($product['groupName'] ?? $product['GroupName'] ?? '')),
            ];
        }
        foreach ($groupMeta as $key => $meta) {
            $groups[] = array_merge($meta, ['count' => $groupCounts[$key]]);
        }

        return [
            'materialTypes' => $countFacet('materialType', 'MaterialType'),
            'ageCategories' => $countFacet('ageCategory', 'AgeCategory'),
            'manufacturers' => $countFacet('manufacturer', 'Manufacturer'),
            'sizeRanges' => $countFacet('sizeRange', 'SizeRange'),
            'countryOfOrigins' => $countFacet('countryOfOrigin', 'CountryOfOrigin'),
            'groups' => $groups,
        ];
    }

    /** @param array<string, mixed> $sectionContext @param array<string, mixed> $requestFilters @param list<string> $lockedClientFilters */
    private static function catalogFromFilterSection(
        array $sectionContext,
        int $page,
        int $pageSize,
        array $requestFilters,
        array $lockedClientFilters = []
    ): array {
        if (self::activePolicy() === null) {
            return self::emptyCatalogResult($page, $pageSize, 'لم تُضبط سياسة عرض المتجر بعد.');
        }

        $sectionRules = is_array($sectionContext['filter_rules'] ?? null) ? $sectionContext['filter_rules'] : [];
        $policy = self::activePolicy();
        $policyRules = is_array($policy['filter_rules'] ?? null) ? $policy['filter_rules'] : [];
        $baseRules = self::mergeFilterRuleSets($policyRules, $sectionRules);
        if (trim((string) ($baseRules['keyword'] ?? '')) === '__conflict__') {
            return self::emptyCatalogResult($page, $pageSize, 'لا توجد مواد مطابقة لسياسة الوصول وفلاتر القسم.');
        }

        $merged = self::mergeCatalogFilters($baseRules, $requestFilters);
        if ($merged['has_conflict']) {
            return self::emptyCatalogResult($page, $pageSize, 'لا توجد مواد مطابقة لسياسة الوصول والفلاتر المحددة.');
        }

        $forcedStoreGuids = self::parseList($baseRules['store_guids'] ?? []);
        if ($forcedStoreGuids !== []) {
            $merged['storeGuids'] = $forcedStoreGuids;
            if (!self::labSkipsSellableStock($requestFilters['isAvailable'] ?? null) && ($merged['isAvailable'] ?? null) !== false) {
                $merged['isAvailable'] = true;
            }
        }
        $liveMinWarehouseQuantity = $merged['minWarehouseQuantity'] ?? null;
        if ($liveMinWarehouseQuantity === null && (self::shouldApplySellableStockFilter() || self::shouldFilterSellableStock())) {
            $liveMinWarehouseQuantity = self::sellableMinWarehouseQuantity();
        }
        $merged = self::applyLabStockWindow($merged, $requestFilters['isAvailable'] ?? null);

        $rules = self::catalogFiltersToPolicyRules($merged);
        $sort = self::normalizeSort((string) ($requestFilters['sort'] ?? 'number:asc'));
        $contextOfferSlug = self::contextOfferSlug($sectionContext);
        $apiQuery = CatalogSectionResolver::apiQueryFromRules($rules, $page, $pageSize, $sort);
        $apiQuery['includeResultFilters'] = 'true';

        $products = [];
        $totalCount = 0;
        $resultFilters = [];
        $apiError = null;
        $isAvailable = $merged['isAvailable'] ?? null;
        $sellableMode = self::shouldApplySellableStockFilter();
        $sellableFilter = self::shouldFilterSellableStock();
        $labOpenStock = self::labSkipsSellableStock($requestFilters['isAvailable'] ?? null);

        try {
            if ($sellableFilter && !$labOpenStock && !isset($apiQuery['minWarehouseQuantity'])) {
                $apiQuery['minWarehouseQuantity'] = self::sellableMinWarehouseQuantity();
            }
            if ($sellableMode && !$labOpenStock) {
                if (!isset($apiQuery['minWarehouseQuantity']) || $apiQuery['minWarehouseQuantity'] === null) {
                    $apiQuery['minWarehouseQuantity'] = self::sellableMinWarehouseQuantity();
                }
                $paged = self::fetchMaterialsWithSellablePaging(
                    $page,
                    $pageSize,
                    static function (int $apiPage, int $apiPageSize) use ($apiQuery): array {
                        $query = $apiQuery;
                        $query['page'] = $apiPage;
                        $query['pageSize'] = $apiPageSize;
                        $query['includeResultFilters'] = $apiPage === 1 ? 'true' : 'false';

                        return self::requestMaterialsQuery($query);
                    },
                    $contextOfferSlug
                );
                $products = $paged['products'];
                $totalCount = $paged['totalCount'];
                $resultFilters = $paged['resultFilters'];
                $apiError = $paged['apiError'];
            } elseif (self::labOrdersUnavailableLast($requestFilters['isAvailable'] ?? null)) {
                $stitched = self::fetchLabUnavailableLastPage(
                    $page,
                    $pageSize,
                    static function (int $apiPage, int $apiPageSize, bool $available) use ($apiQuery, $liveMinWarehouseQuantity): array {
                        $query = $apiQuery;
                        $query['page'] = $apiPage;
                        $query['pageSize'] = $apiPageSize;
                        $query['isAvailable'] = $available ? 'true' : 'false';
                        if ($available) {
                            if (!array_key_exists('minWarehouseQuantity', $query) && $liveMinWarehouseQuantity !== null) {
                                $query['minWarehouseQuantity'] = $liveMinWarehouseQuantity;
                            }
                        } else {
                            unset($query['minWarehouseQuantity']);
                        }
                        if ($apiPage !== 1) {
                            $query['includeResultFilters'] = 'false';
                        }

                        return self::requestMaterialsQuery($query);
                    },
                    $contextOfferSlug
                );
                $products = $stitched['products'];
                $totalCount = $stitched['totalCount'];
                $resultFilters = $stitched['resultFilters'];
                $apiError = $stitched['apiError'];
            } else {
                $materials = self::requestMaterialsQuery($apiQuery);
                if ($materials['ok']) {
                    $data = is_array($materials['data'] ?? null) ? $materials['data'] : [];
                    $rawItems = $data['items'] ?? $data['Items'] ?? [];
                    $products = self::withOfferPricing(
                        is_array($rawItems) ? $rawItems : [],
                        $contextOfferSlug
                    );
                    if ($sellableFilter && !$labOpenStock) {
                        $products = StockReservationService::filterSellableProducts($products);
                    }
                    $totalCount = max(0, (int) ($data['totalCount'] ?? $data['TotalCount'] ?? 0));
                    $page = max(1, (int) ($data['page'] ?? $page));
                    $pageSize = max(1, (int) ($data['pageSize'] ?? $pageSize));
                    $resultFilters = self::extractResultFiltersFromApiData($data);
                } else {
                    $apiError = self::extractApiError($materials);
                }
            }
        } catch (\Throwable $exception) {
            $apiError = $exception->getMessage();
        }

        $beforeScopeCount = count($products);
        $products = self::scopeCatalogProductsForPolicy(
            $products,
            $policyRules,
            $isAvailable,
            $sectionContext,
            self::parseList($merged['storeGuids'] ?? [])
        );
        if ($apiError === null && $beforeScopeCount > count($products)) {
            $removed = $beforeScopeCount - count($products);
            $totalCount = max(0, $totalCount - $removed);
            if ($products === []) {
                $totalCount = 0;
            }
        }

        $filterOptions = self::getCachedFilterOptions();
        $forcedStoreGuids = self::parseList($baseRules['store_guids'] ?? []);
        if ($forcedStoreGuids !== []) {
            $forcedStoreMap = array_flip(array_map('strtolower', $forcedStoreGuids));
            $filterOptions['stores'] = array_values(array_filter(
                $filterOptions['stores'],
                static fn (array $store): bool => isset($forcedStoreMap[strtolower((string) ($store['guid'] ?? ''))])
            ));
        }

        if ($apiError === null) {
            $independentFilters = self::fetchScopedResultFilters(
                [],
                $sectionContext,
                $baseRules,
                $policyRules,
                $requestFilters
            );
            $includeZeroCount = self::shouldIncludeZeroCountFilterOptions($merged['isAvailable'] ?? null);
            if (!self::resultFiltersAreEmpty($independentFilters)) {
                $resultFilters = self::mergeDisplayResultFilters(
                    $filterOptions,
                    $independentFilters,
                    $requestFilters,
                    $includeZeroCount
                );
            } else {
                $resultFilters = self::scopeResultFiltersForPolicy($resultFilters, $baseRules);
                $fallbackResultFilters = self::scopeResultFiltersForPolicy(
                    self::buildResultFiltersFromFilterOptions($filterOptions),
                    $baseRules
                );
                $hasImplicitConstraints = self::filterRulesHaveImplicitConstraints($baseRules);
                if (self::resultFiltersAreEmpty($resultFilters) && !$hasImplicitConstraints) {
                    $resultFilters = $fallbackResultFilters;
                } elseif (!$hasImplicitConstraints) {
                    $resultFilters = self::mergeDisplayResultFilters(
                        $filterOptions,
                        $resultFilters,
                        $requestFilters,
                        $includeZeroCount
                    );
                }
            }
        }

        $totalPages = max(1, (int) ceil($totalCount / max(1, $pageSize)));
        if ($page > $totalPages) {
            $page = $totalPages;
        }

        return [
            'products' => $products,
            'totalCount' => $totalCount,
            'page' => $page,
            'pageSize' => $pageSize,
            'totalPages' => $totalPages,
            'rangeStart' => $totalCount === 0 ? 0 : (($page - 1) * $pageSize + 1),
            'rangeEnd' => min($totalCount, $page * $pageSize),
            'resultFilters' => $resultFilters,
            'filterOptions' => $filterOptions,
            'apiError' => $apiError,
            'section_context' => $sectionContext,
            'section_filter_summary' => CatalogSectionResolver::filterSummaryLabels($rules),
            'locked_client_filters' => $lockedClientFilters,
            'filters' => self::buildFiltersState(
                $merged['search'],
                $sort,
                $merged['materialTypes'],
                $merged['manufacturers'],
                $merged['ageCategories'],
                $merged['sizeRanges'],
                $merged['countryOfOrigins'],
                $merged['groupGuids'],
                $merged['storeGuids'],
                $merged['isAvailable'],
                $merged['hasImage'],
                $sectionContext,
                $requestFilters
            ),
        ];
    }

    /**
     * @param array<string, string|int> $apiQuery
     * @return array<string, mixed>
     */
    private static function requestMaterialsQuery(array $apiQuery): array
    {
        $materials = ApiClient::get('/api/materials', $apiQuery);
        if ($materials['ok'] || (int) ($materials['status'] ?? 0) !== 400) {
            return $materials;
        }

        $retryQuery = $apiQuery;
        $retryQuery['sort'] = 'number:asc';

        return ApiClient::get('/api/materials', $retryQuery);
    }

    /**
     * @param array<string, mixed> $sectionContext
     * @param array<string, mixed> $requestFilters
     */
    private static function buildFiltersState(
        string $search,
        string $sort,
        array $materialTypes,
        array $manufacturers,
        array $ageCategories,
        array $sizeRanges,
        array $countryOfOrigins,
        array $groupGuids,
        array $storeGuids,
        ?bool $isAvailable,
        ?bool $hasImage,
        ?array $sectionContext,
        array $requestFilters = []
    ): array {
        $state = [
            'q' => $search,
            'sort' => $sort,
            'materialTypes' => $materialTypes,
            'manufacturers' => $manufacturers,
            'ageCategories' => $ageCategories,
            'sizeRanges' => $sizeRanges,
            'countryOfOrigins' => $countryOfOrigins,
            'groupGuids' => $groupGuids,
            'storeGuids' => $storeGuids,
            'isAvailable' => $isAvailable,
            'hasImage' => $hasImage,
            'minWarehouseQuantity' => $requestFilters['minWarehouseQuantity'] ?? null,
            'maxWarehouseQuantity' => $requestFilters['maxWarehouseQuantity'] ?? null,
            'minUnitSalePriceSyp' => $requestFilters['minUnitSalePriceSyp'] ?? null,
            'maxUnitSalePriceSyp' => $requestFilters['maxUnitSalePriceSyp'] ?? null,
            'minUnitSalePriceUsd' => $requestFilters['minUnitSalePriceUsd'] ?? null,
            'maxUnitSalePriceUsd' => $requestFilters['maxUnitSalePriceUsd'] ?? null,
            'minUnitPurchasePriceUsd' => $requestFilters['minUnitPurchasePriceUsd'] ?? null,
            'maxUnitPurchasePriceUsd' => $requestFilters['maxUnitPurchasePriceUsd'] ?? null,
            'groupBy' => (string) ($requestFilters['groupBy'] ?? 'none'),
        ];

        if ($sectionContext !== null) {
            $state = array_merge(CatalogSectionResolver::storeLinkParams($sectionContext), $state);
        }

        return $state;
    }

    public static function findMaterial(string $guid, ?string $offerSlug = null): ?array
    {
        $guid = trim($guid);
        if ($guid === '') {
            return null;
        }

        $cacheKey = strtolower($guid) . '|' . strtolower(trim((string) $offerSlug));
        if (array_key_exists($cacheKey, self::$materialLookupCache)) {
            return self::$materialLookupCache[$cacheKey];
        }

        // The materials API is the slow part of add-to-cart. Drop the session
        // lock so currency and delete are not stuck behind this lookup.
        $material = SessionGate::withoutLock(
            static fn (): ?array => self::findMaterialWhileUnlocked($guid, $offerSlug)
        );
        self::$materialLookupCache[$cacheKey] = $material;

        return $material;
    }

    /**
     * Fills the findMaterial() cache for many cart lines with one batched lookup.
     * Anything the batch cannot resolve is left for findMaterial() to fetch on its own.
     *
     * @param list<string> $guids
     */
    public static function prefetchMaterials(array $guids): void
    {
        $missing = [];
        foreach ($guids as $guid) {
            $guid = trim((string) $guid);
            if ($guid !== '' && !array_key_exists(strtolower($guid) . '|', self::$materialLookupCache)) {
                $missing[strtolower($guid)] = $guid;
            }
        }
        if (count($missing) < 2) {
            return;
        }

        $found = SessionGate::withoutLock(static function () use ($missing): array {
            try {
                return self::lookupMaterialsWhileUnlocked(array_values($missing));
            } catch (\Throwable) {
                return [];
            }
        });
        if ($found === []) {
            return;
        }
        $priced = self::withOfferPricing(array_values($found));
        foreach ($priced as $product) {
            $key = strtolower(StockReservationService::materialGuid($product));
            if ($key !== '' && isset($missing[$key])) {
                self::$materialLookupCache[$key . '|'] = $product;
            }
        }
    }

    /**
     * @param list<string> $guids
     * @return array<string, array<string, mixed>> keyed by lowercase GUID
     */
    private static function lookupMaterialsWhileUnlocked(array $guids): array
    {
        $policyStoreGuids = self::resolvedPolicyStoreGuids(null);
        $found = [];
        $collect = static function (array $items, bool $onlyUnavailable) use (&$found): void {
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $key = strtolower(StockReservationService::materialGuid($item));
                if ($key === '' || isset($found[$key]) || ($onlyUnavailable && !self::materialIsUnavailable($item))) {
                    continue;
                }
                $found[$key] = $item;
            }
        };

        if ($policyStoreGuids === []) {
            $requests = [];
            foreach ($guids as $guid) {
                $requests[] = ['key' => strtolower($guid), 'path' => '/api/materials/' . rawurlencode($guid)];
            }
            foreach (ApiClient::getMany($requests, 20) as $key => $response) {
                if (($response['ok'] ?? false) && is_array($response['data'] ?? null)) {
                    $found[(string) $key] = $response['data'];
                }
            }

            return $found;
        }

        foreach (['true', 'false'] as $availability) {
            $pending = array_values(array_filter($guids, static fn (string $g): bool => !isset($found[strtolower($g)])));
            if ($pending === []) {
                break;
            }
            $response = ApiClient::get('/api/materials', [
                'materialGuids' => implode(',', $pending),
                'storeGuids' => implode(',', $policyStoreGuids),
                'isAvailable' => $availability,
                'page' => 1,
                'pageSize' => count($pending),
                'includeTotalCount' => 'false',
            ]);
            if (!($response['ok'] ?? false)) {
                break;
            }
            $collect(is_array($response['data']['items'] ?? null) ? $response['data']['items'] : [], $availability === 'false');
        }

        return $found;
    }

    private static function findMaterialWhileUnlocked(string $guid, ?string $offerSlug = null): ?array
    {
        $guid = trim($guid);
        if ($guid === '') {
            return null;
        }

        $sectionContext = null;
        if ($offerSlug !== null && trim($offerSlug) !== '') {
            $sectionContext = CatalogSectionResolver::resolve('', trim($offerSlug));
        }
        $policyStoreGuids = self::resolvedPolicyStoreGuids($sectionContext);

        try {
            if ($policyStoreGuids !== []) {
                $response = ApiClient::get('/api/materials', [
                    'materialGuids' => $guid,
                    'storeGuids' => implode(',', $policyStoreGuids),
                    'isAvailable' => 'true',
                    'page' => 1,
                    'pageSize' => 1,
                    'includeTotalCount' => 'false',
                ]);
                if (!($response['ok'] ?? false)) {
                    return null;
                }
                $items = is_array($response['data']['items'] ?? null) ? $response['data']['items'] : [];
                $data = is_array($items[0] ?? null) ? $items[0] : null;
                if ($data === null) {
                    $fallback = ApiClient::get('/api/materials', [
                        'materialGuids' => $guid,
                        'storeGuids' => implode(',', $policyStoreGuids),
                        'isAvailable' => 'false',
                        'page' => 1,
                        'pageSize' => 1,
                        'includeTotalCount' => 'false',
                    ]);
                    $fallbackItems = ($fallback['ok'] ?? false) && is_array($fallback['data']['items'] ?? null)
                        ? $fallback['data']['items']
                        : [];
                    $candidate = is_array($fallbackItems[0] ?? null) ? $fallbackItems[0] : null;
                    if ($candidate !== null && self::materialIsUnavailable($candidate)) {
                        $data = $candidate;
                    }
                }
                if ($data === null) {
                    return null;
                }

                return self::withOfferPricing([$data], $offerSlug)[0] ?? $data;
            }

            $result = ApiClient::get('/api/materials/' . rawurlencode($guid));
            if (!$result['ok']) {
                return null;
            }

            $data = $result['data'] ?? null;
            if (!is_array($data)) {
                return null;
            }

            return self::withOfferPricing([$data], $offerSlug)[0] ?? $data;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param list<array<string, mixed>> $products @return list<array<string, mixed>> */
    public static function withOfferPricing(array $products, ?string $offerSlug = null): array
    {
        $contextOffer = null;
        if ($offerSlug !== null && trim($offerSlug) !== '') {
            $contextOffer = SpecialOfferService::activeOfferBySlug($offerSlug);
        }

        return SpecialOfferService::applyPricingOverlays($products, $contextOffer);
    }

    /** @param list<array<string, mixed>> $products @return list<array<string, mixed>> */
    public static function applySellableStockFilter(array $products): array
    {
        $display = self::displayOptions();
        if (!($display['allow_cart'] ?? false)) {
            return $products;
        }

        return StockReservationService::filterSellableProducts($products);
    }

    /**
     * Keep only materials with positive stock in the policy's allowed warehouses.
     *
     * Relies on the API scoped warehouseQuantity (sum in storeGuids). This catches
     * the common leak where an inventory row exists in an allowed store at qty=0
     * while real stock sits only in excluded warehouses — without a second API call.
     *
     * @param list<array<string, mixed>> $products
     * @param list<string> $storeGuids
     * @return list<array<string, mixed>>
     */
    public static function filterProductsForStoreGuids(array $products, array $storeGuids, ?bool $isAvailable = null): array
    {
        if ($storeGuids === [] || $products === []) {
            return $products;
        }

        if (self::$labMixedCatalog) {
            return self::scopeLabGridProducts($products, $isAvailable);
        }

        $requireAvailable = $isAvailable !== false;

        return array_values(array_filter($products, static function (array $product) use ($requireAvailable): bool {
            $qty = (float) ($product['warehouseQuantity'] ?? $product['WarehouseQuantity'] ?? 0);

            return $requireAvailable ? $qty > 0 : $qty <= 0;
        }));
    }

    /**
     * @param list<array<string, mixed>> $products
     * @return list<array<string, mixed>>
     */
    private static function scopeCatalogProductsForPolicy(
        array $products,
        array $policyRules,
        ?bool $isAvailable,
        ?array $sectionContext,
        array $mergedStoreGuids
    ): array {
        $storeGuids = self::resolvedPolicyStoreGuids($sectionContext);
        if ($storeGuids === []) {
            $storeGuids = self::parseList($policyRules['store_guids'] ?? []);
        }
        if ($storeGuids === [] && $mergedStoreGuids !== []) {
            $storeGuids = $mergedStoreGuids;
        }

        return self::filterProductsForStoreGuids($products, $storeGuids, $isAvailable);
    }

    /** @param array<string, mixed> $catalog @param array<string, mixed> $policy */
    private static function applyPolicyScopeToCachedCatalog(array $catalog, array $policy, ?array $sectionContext): array
    {
        $policyRules = is_array($policy['filter_rules'] ?? null) ? $policy['filter_rules'] : [];
        $filters = is_array($catalog['filters'] ?? null) ? $catalog['filters'] : [];
        $isAvailable = array_key_exists('isAvailable', $filters) ? $filters['isAvailable'] : null;
        $storeGuids = self::parseList($filters['storeGuids'] ?? []);
        $products = is_array($catalog['products'] ?? null) ? $catalog['products'] : [];
        $beforeCount = count($products);
        $scoped = self::scopeCatalogProductsForPolicy($products, $policyRules, $isAvailable, $sectionContext, $storeGuids);
        $catalog['products'] = $scoped;
        if ($beforeCount > count($scoped)) {
            $removed = $beforeCount - count($scoped);
            $catalog['totalCount'] = max(0, (int) ($catalog['totalCount'] ?? 0) - $removed);
        }

        return $catalog;
    }

    /** @param array<string, mixed>|null $sectionContext */
    private static function contextOfferSlug(?array $sectionContext): ?string
    {
        if ($sectionContext === null || empty($sectionContext['is_offer_section'])) {
            return null;
        }

        $slug = trim((string) ($sectionContext['slug'] ?? ''));

        return $slug !== '' ? $slug : null;
    }

    /** @param array<string, mixed> $catalog @param array<string, mixed> $storeOptions @param list<string> $visibleClientFilters @return array<string, mixed> */
    private static function attachPolicyCatalogMeta(array $catalog, array $storeOptions, array $visibleClientFilters): array
    {
        $catalog['store_options'] = $storeOptions;
        $catalog['allow_client_filters'] = $visibleClientFilters !== [];

        return $catalog;
    }

    /**
     * @param array<string, mixed> $query
     * @return array{products: list<array<string, mixed>>, totalCount: int, page: int, pageSize: int, totalPages: int, apiError: string|null}
     */
    private static function comingSoonFromRequestUnsafe(array $query, int $page, int $pageSize): array
    {
        $browseQuery = $query;
        unset($browseQuery['page'], $browseQuery['isAvailable']);
        $resolved = self::resolveLabBrowse($browseQuery);
        if (!($resolved['ok'] ?? false)) {
            return self::emptyComingSoonResult($page, $pageSize, (string) ($resolved['error'] ?? ''));
        }

        $cacheKey = self::comingSoonCacheKey($browseQuery, $pageSize);
        if ($cacheKey !== null) {
            $cached = ResponseCache::get($cacheKey);
            if (is_array($cached) && isset($cached['products']) && is_array($cached['products'])) {
                return $cached;
            }
        }

        /** @var array<string, mixed> $merged */
        $merged = $resolved['merged'];
        // The live catalog forces available stock. The trial section asks for the complement.
        $merged['isAvailable'] = false;
        $merged['minWarehouseQuantity'] = null;

        /** @var array<string, mixed> $policyRules */
        $policyRules = $resolved['policyRules'];
        /** @var array<string, mixed>|null $section */
        $section = $resolved['section'];
        $sort = (string) ($resolved['sort'] ?? 'number:asc');
        $storeGuids = self::parseList($merged['storeGuids'] ?? []);
        $offerSlug = self::contextOfferSlug($section);

        if ($section !== null && (string) ($section['selection_mode'] ?? '') === 'manual') {
            $result = self::comingSoonFromManualSection($section, $merged, $page, $pageSize, $sort, $storeGuids, $offerSlug);
        } else {
            $result = self::comingSoonFromApi($merged, $page, $pageSize, $sort, $storeGuids, $offerSlug);
        }

        if ($cacheKey !== null && ($result['apiError'] ?? null) === null) {
            ResponseCache::set($cacheKey, $result, 120);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $query
     * @return array{ok: bool, error: string|null, section: array<string, mixed>|null, policyRules: array<string, mixed>, merged: array<string, mixed>, sort: string}
     */
    private static function resolveLabBrowse(array $query): array
    {
        $failed = static function (string $error): array {
            return [
                'ok' => false,
                'error' => $error,
                'section' => null,
                'policyRules' => [],
                'merged' => [],
                'sort' => 'number:asc',
            ];
        };

        $section = CatalogSectionResolver::resolve(
            trim((string) ($query['section'] ?? '')),
            trim((string) ($query['offer'] ?? ''))
        );
        $policy = self::activePolicy();
        if ($policy === null) {
            return $failed('لم تُضبط سياسة عرض المتجر بعد.');
        }

        $storeOptions = is_array($policy['store_options'] ?? null)
            ? $policy['store_options']
            : AccessPolicyService::defaultStoreOptions();
        $visibleClientFilters = AccessPolicyService::resolvedVisibleClientFilters($storeOptions);
        $policyRules = is_array($policy['filter_rules'] ?? null) ? $policy['filter_rules'] : [];
        $lockedClientFilters = self::lockedClientFilters($policyRules);
        if ($section !== null) {
            $sectionRules = is_array($section['filter_rules'] ?? null) ? $section['filter_rules'] : [];
            $lockedClientFilters = array_values(array_unique(array_merge(
                $lockedClientFilters,
                self::lockedSectionClientFilters($sectionRules)
            )));
        }
        $isClientFilterVisible = static function (string $code) use ($visibleClientFilters, $lockedClientFilters): bool {
            if (in_array($code, $lockedClientFilters, true)) {
                return false;
            }

            return in_array($code, $visibleClientFilters, true);
        };
        $requestFilters = self::parseRequestFilters($query, $storeOptions, $isClientFilterVisible);
        $baseRules = $policyRules;
        if ($section !== null && (string) ($section['selection_mode'] ?? '') !== 'manual') {
            $sectionRules = is_array($section['filter_rules'] ?? null) ? $section['filter_rules'] : [];
            $baseRules = self::mergeFilterRuleSets($policyRules, $sectionRules);
            if (trim((string) ($baseRules['keyword'] ?? '')) === '__conflict__') {
                return $failed('لا توجد مواد مطابقة لسياسة الوصول وفلاتر القسم.');
            }
        }

        $merged = self::mergeCatalogFilters($baseRules, $requestFilters);
        if (!empty($merged['has_conflict'])) {
            return $failed('لا توجد مواد مطابقة لسياسة الوصول والفلاتر المحددة.');
        }

        $forcedStoreGuids = self::parseList($baseRules['store_guids'] ?? []);
        if ($forcedStoreGuids !== []) {
            $merged['storeGuids'] = $forcedStoreGuids;
        }

        return [
            'ok' => true,
            'error' => null,
            'section' => $section,
            'policyRules' => $policyRules,
            'merged' => $merged,
            'sort' => self::normalizeSort((string) ($requestFilters['sort'] ?? 'number:asc')),
        ];
    }

    /**
     * @param array<string, mixed> $merged
     * @param list<string> $storeGuids
     * @return array{products: list<array<string, mixed>>, totalCount: int, page: int, pageSize: int, totalPages: int, apiError: string|null}
     */
    private static function comingSoonFromApi(
        array $merged,
        int $page,
        int $pageSize,
        string $sort,
        array $storeGuids,
        ?string $offerSlug
    ): array {
        $materials = self::fetchMaterialsExtended(
            $page,
            $pageSize,
            (string) ($merged['search'] ?? ''),
            $sort,
            self::parseList($merged['materialTypes'] ?? []),
            self::parseList($merged['manufacturers'] ?? []),
            self::parseList($merged['ageCategories'] ?? []),
            self::parseList($merged['sizeRanges'] ?? []),
            self::parseList($merged['countryOfOrigins'] ?? []),
            self::parseList($merged['groupGuids'] ?? []),
            $storeGuids,
            false,
            $merged['hasImage'] ?? null,
            false,
            false,
            null,
            self::nullableFloat($merged['maxWarehouseQuantity'] ?? null),
            self::nullableFloat($merged['minUnitSalePriceSyp'] ?? null),
            self::nullableFloat($merged['maxUnitSalePriceSyp'] ?? null),
            self::nullableFloat($merged['minUnitSalePriceUsd'] ?? null),
            self::nullableFloat($merged['maxUnitSalePriceUsd'] ?? null),
            self::nullableFloat($merged['minUnitPurchasePriceUsd'] ?? null),
            self::nullableFloat($merged['maxUnitPurchasePriceUsd'] ?? null)
        );
        if (!($materials['ok'] ?? false)) {
            error_log('store-lab coming soon: ' . self::extractApiError($materials));

            return self::emptyComingSoonResult($page, $pageSize, AmineAvailabilityService::userMessage());
        }

        $data = is_array($materials['data'] ?? null) ? $materials['data'] : [];
        $rawItems = $data['items'] ?? $data['Items'] ?? [];
        $products = self::withOfferPricing(is_array($rawItems) ? $rawItems : [], $offerSlug);
        $before = count($products);
        $products = array_values(array_filter(
            $products,
            static fn ($product): bool => is_array($product) && self::materialIsUnavailable($product)
        ));
        $totalCount = max(0, (int) ($data['totalCount'] ?? $data['TotalCount'] ?? 0));
        $removed = $before - count($products);
        if ($removed > 0) {
            $totalCount = max(count($products), $totalCount - $removed);
        }
        $page = max(1, (int) ($data['page'] ?? $page));
        $pageSize = max(1, (int) ($data['pageSize'] ?? $pageSize));
        $totalPages = max(1, (int) ceil($totalCount / $pageSize));

        return [
            'products' => $products,
            'totalCount' => $totalCount,
            'page' => min($page, $totalPages),
            'pageSize' => $pageSize,
            'totalPages' => $totalPages,
            'apiError' => null,
        ];
    }

    /**
     * @param array<string, mixed> $section
     * @param array<string, mixed> $merged
     * @param list<string> $storeGuids
     * @return array{products: list<array<string, mixed>>, totalCount: int, page: int, pageSize: int, totalPages: int, apiError: string|null}
     */
    private static function comingSoonFromManualSection(
        array $section,
        array $merged,
        int $page,
        int $pageSize,
        string $sort,
        array $storeGuids,
        ?string $offerSlug
    ): array {
        $guids = is_array($section['material_guids'] ?? null) ? $section['material_guids'] : [];
        $guids = array_values(array_unique(array_filter(
            array_map(static fn ($guid): string => trim((string) $guid), $guids),
            static fn (string $guid): bool => $guid !== ''
        )));
        $products = self::fetchUnavailableMaterialsByGuids($guids, $storeGuids);
        $facetRules = [
            'keyword' => trim((string) ($merged['search'] ?? '')),
            'material_types' => self::parseList($merged['materialTypes'] ?? []),
            'age_categories' => self::parseList($merged['ageCategories'] ?? []),
            'manufacturers' => self::parseList($merged['manufacturers'] ?? []),
            'size_ranges' => self::parseList($merged['sizeRanges'] ?? []),
            'country_origins' => self::parseList($merged['countryOfOrigins'] ?? []),
            'group_guids' => self::parseList($merged['groupGuids'] ?? []),
            'is_available' => null,
            'has_image' => array_key_exists('hasImage', $merged) ? $merged['hasImage'] : null,
        ];
        if ($facetRules['keyword'] !== ''
            || $facetRules['material_types'] !== []
            || $facetRules['age_categories'] !== []
            || $facetRules['manufacturers'] !== []
            || $facetRules['size_ranges'] !== []
            || $facetRules['country_origins'] !== []
            || $facetRules['group_guids'] !== []
            || is_bool($facetRules['has_image'])
        ) {
            $products = array_values(array_filter(
                $products,
                static fn (array $product): bool => SpecialOfferService::materialMatchesRules($product, $facetRules)
            ));
        }
        $products = self::sortProducts($products, $sort);
        $totalCount = count($products);
        $totalPages = max(1, (int) ceil($totalCount / max(1, $pageSize)));
        $page = min(max(1, $page), $totalPages);
        $offset = ($page - 1) * $pageSize;
        $pageProducts = array_slice($products, $offset, $pageSize);

        return [
            'products' => self::withOfferPricing($pageProducts, $offerSlug),
            'totalCount' => $totalCount,
            'page' => $page,
            'pageSize' => $pageSize,
            'totalPages' => $totalPages,
            'apiError' => null,
        ];
    }

    /**
     * @param list<string> $guids
     * @param list<string> $storeGuids
     * @return list<array<string, mixed>>
     */
    private static function fetchUnavailableMaterialsByGuids(array $guids, array $storeGuids): array
    {
        $found = [];
        foreach (array_chunk($guids, 40) as $chunk) {
            if ($chunk === []) {
                continue;
            }
            $apiQuery = [
                'materialGuids' => implode(',', $chunk),
                'page' => 1,
                'pageSize' => count($chunk),
                'includeTotalCount' => 'false',
                'isAvailable' => 'false',
            ];
            if ($storeGuids !== []) {
                $apiQuery['storeGuids'] = implode(',', $storeGuids);
            }
            $response = ApiClient::get('/api/materials', $apiQuery, 15);
            if (!($response['ok'] ?? false)) {
                continue;
            }
            $items = $response['data']['items'] ?? $response['data']['Items'] ?? [];
            if (!is_array($items)) {
                continue;
            }
            foreach ($items as $item) {
                if (!is_array($item) || !self::materialIsUnavailable($item)) {
                    continue;
                }
                $found[] = $item;
            }
        }

        return $found;
    }

    /** @param array<string, mixed> $query */
    private static function comingSoonCacheKey(array $query, int $pageSize): ?string
    {
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
            return null;
        }
        $policy = self::activePolicy();
        if ($policy === null) {
            return null;
        }
        $reader = CustomerSession::check()
            ? 'customer:' . trim((string) (CustomerSession::customer()['id'] ?? ''))
            : 'guest:' . trim((string) ($policy['id'] ?? 'none'));
        $payload = json_encode([
            'reader' => $reader,
            'rules' => $policy['filter_rules'] ?? [],
            'query' => $query,
            'pageSize' => $pageSize,
        ], JSON_UNESCAPED_UNICODE);
        if (!is_string($payload) || $payload === '') {
            return null;
        }

        return 'store_lab_soon_v1:' . hash('sha256', $payload);
    }

    /** @return array{products: list<array<string, mixed>>, totalCount: int, page: int, pageSize: int, totalPages: int, apiError: string|null} */
    private static function emptyComingSoonResult(int $page, int $pageSize, string $error): array
    {
        return [
            'products' => [],
            'totalCount' => 0,
            'page' => max(1, $page),
            'pageSize' => max(1, $pageSize),
            'totalPages' => 1,
            'apiError' => $error !== '' ? $error : null,
        ];
    }

    /** @return array{products: list<array<string, mixed>>, totalCount: int, page: int, pageSize: int, totalPages: int, rangeStart: int, rangeEnd: int, resultFilters: array<string, mixed>, apiError: string|null, filters: array<string, mixed>, store_options?: array<string, mixed>, allow_client_filters?: bool} */
    private static function emptyCatalogResult(
        int $page,
        int $pageSize,
        string $error,
        ?array $storeOptions = null,
        array $requestFilters = [],
        ?array $sectionContext = null,
        array $lockedClientFilters = []
    ): array {
        return [
            'products' => [],
            'totalCount' => 0,
            'page' => $page,
            'pageSize' => $pageSize,
            'totalPages' => 1,
            'rangeStart' => 0,
            'rangeEnd' => 0,
            'resultFilters' => [],
            'filterOptions' => ['stores' => [], 'groups' => []],
            'apiError' => $error,
            'section_context' => $sectionContext,
            'locked_client_filters' => $lockedClientFilters,
            'store_options' => $storeOptions ?? AccessPolicyService::defaultStoreOptions(),
            'allow_client_filters' => $storeOptions !== null
                && AccessPolicyService::resolvedVisibleClientFilters($storeOptions) !== [],
            'filters' => [
                'q' => (string) ($requestFilters['search'] ?? ''),
                'sort' => (string) ($requestFilters['sort'] ?? 'number:asc'),
                'materialTypes' => self::parseList($requestFilters['materialTypes'] ?? []),
                'manufacturers' => self::parseList($requestFilters['manufacturers'] ?? []),
                'ageCategories' => self::parseList($requestFilters['ageCategories'] ?? []),
                'sizeRanges' => self::parseList($requestFilters['sizeRanges'] ?? []),
                'countryOfOrigins' => self::parseList($requestFilters['countryOfOrigins'] ?? []),
                'groupGuids' => self::parseList($requestFilters['groupGuids'] ?? []),
                'storeGuids' => self::parseList($requestFilters['storeGuids'] ?? []),
                'isAvailable' => $requestFilters['isAvailable'] ?? null,
                'hasImage' => $requestFilters['hasImage'] ?? null,
                'groupBy' => (string) ($requestFilters['groupBy'] ?? 'none'),
            ],
        ];
    }

    /** @param list<string> $materialTypes @param list<string> $manufacturers */
    private static function fetchMaterialsExtended(
        int $page,
        int $pageSize,
        string $search,
        string $sort,
        array $materialTypes,
        array $manufacturers,
        array $ageCategories,
        array $sizeRanges,
        array $countryOfOrigins,
        array $groupGuids,
        array $storeGuids,
        ?bool $isAvailable,
        ?bool $hasImage,
        bool $preserveFiltersOnRetry = false,
        bool $includeResultFilters = true,
        ?float $minWarehouseQuantity = null,
        ?float $maxWarehouseQuantity = null,
        ?float $minUnitSalePriceSyp = null,
        ?float $maxUnitSalePriceSyp = null,
        ?float $minUnitSalePriceUsd = null,
        ?float $maxUnitSalePriceUsd = null,
        ?float $minUnitPurchasePriceUsd = null,
        ?float $maxUnitPurchasePriceUsd = null
    ): array {
        $primaryQuery = self::buildExtendedApiQuery(
            $page,
            $pageSize,
            $search,
            $sort,
            $materialTypes,
            $manufacturers,
            $ageCategories,
            $sizeRanges,
            $countryOfOrigins,
            $groupGuids,
            $storeGuids,
            $isAvailable,
            $hasImage,
            $includeResultFilters,
            $minWarehouseQuantity,
            $maxWarehouseQuantity,
            $minUnitSalePriceSyp,
            $maxUnitSalePriceSyp,
            $minUnitSalePriceUsd,
            $maxUnitSalePriceUsd,
            $minUnitPurchasePriceUsd,
            $maxUnitPurchasePriceUsd
        );
        $materials = ApiClient::get('/api/materials', $primaryQuery, 15);
        if ($materials['ok'] || (int) ($materials['status'] ?? 0) !== 400) {
            return $materials;
        }

        $hasPolicyConstraints = $storeGuids !== []
            || $groupGuids !== []
            || $materialTypes !== []
            || $manufacturers !== []
            || $ageCategories !== []
            || $sizeRanges !== []
            || $countryOfOrigins !== []
            || $isAvailable !== null
            || $hasImage !== null
            || $minWarehouseQuantity !== null
            || $maxWarehouseQuantity !== null
            || $minUnitSalePriceSyp !== null
            || $maxUnitSalePriceSyp !== null
            || $minUnitSalePriceUsd !== null
            || $maxUnitSalePriceUsd !== null
            || $minUnitPurchasePriceUsd !== null
            || $maxUnitPurchasePriceUsd !== null;

        if (!$preserveFiltersOnRetry && !$hasPolicyConstraints) {
            $fallbackQuery = self::buildExtendedApiQuery(
                $page,
                $pageSize,
                $search,
                'number:asc',
                [],
                [],
                [],
                [],
                [],
                [],
                [],
                null,
                null,
                $includeResultFilters,
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                null
            );
            $retry = ApiClient::get('/api/materials', $fallbackQuery, 15);
            if ($retry['ok']) {
                return $retry;
            }
        }

        $retryQuery = self::buildExtendedApiQuery(
            $page,
            $pageSize,
            $search,
            'number:asc',
            $materialTypes,
            $manufacturers,
            $ageCategories,
            $sizeRanges,
            $countryOfOrigins,
            $groupGuids,
            $storeGuids,
            $isAvailable,
            $hasImage,
            $includeResultFilters,
            $minWarehouseQuantity,
            $maxWarehouseQuantity,
            $minUnitSalePriceSyp,
            $maxUnitSalePriceSyp,
            $minUnitSalePriceUsd,
            $maxUnitSalePriceUsd,
            $minUnitPurchasePriceUsd,
            $maxUnitPurchasePriceUsd
        );
        $retry = ApiClient::get('/api/materials', $retryQuery, 15);
        if ($retry['ok']) {
            return $retry;
        }

        return $materials;
    }

    /** @param list<string> $materialTypes @param list<string> $manufacturers */
    private static function buildExtendedApiQuery(
        int $page,
        int $pageSize,
        string $search,
        string $sort,
        array $materialTypes,
        array $manufacturers,
        array $ageCategories,
        array $sizeRanges,
        array $countryOfOrigins,
        array $groupGuids,
        array $storeGuids,
        ?bool $isAvailable,
        ?bool $hasImage,
        bool $includeResultFilters,
        ?float $minWarehouseQuantity = null,
        ?float $maxWarehouseQuantity = null,
        ?float $minUnitSalePriceSyp = null,
        ?float $maxUnitSalePriceSyp = null,
        ?float $minUnitSalePriceUsd = null,
        ?float $maxUnitSalePriceUsd = null,
        ?float $minUnitPurchasePriceUsd = null,
        ?float $maxUnitPurchasePriceUsd = null
    ): array {
        return array_filter([
            'page' => $page,
            'pageSize' => $pageSize,
            'search' => $search !== '' ? $search : null,
            'sort' => $sort,
            'materialTypes' => $materialTypes !== [] ? implode(',', $materialTypes) : null,
            'manufacturers' => $manufacturers !== [] ? implode(',', $manufacturers) : null,
            'ageCategories' => $ageCategories !== [] ? implode(',', $ageCategories) : null,
            'sizeRanges' => $sizeRanges !== [] ? implode(',', $sizeRanges) : null,
            'countryOfOrigins' => $countryOfOrigins !== [] ? implode(',', $countryOfOrigins) : null,
            'groupGuids' => $groupGuids !== [] ? implode(',', $groupGuids) : null,
            'storeGuids' => $storeGuids !== [] ? implode(',', $storeGuids) : null,
            'isAvailable' => $isAvailable === null ? null : ($isAvailable ? 'true' : 'false'),
            'hasImage' => $hasImage === null ? null : ($hasImage ? 'true' : 'false'),
            'minWarehouseQuantity' => $minWarehouseQuantity,
            'maxWarehouseQuantity' => $maxWarehouseQuantity,
            'minUnitSalePriceSyp' => $minUnitSalePriceSyp,
            'maxUnitSalePriceSyp' => $maxUnitSalePriceSyp,
            'minUnitSalePriceUsd' => $minUnitSalePriceUsd,
            'maxUnitSalePriceUsd' => $maxUnitSalePriceUsd,
            'minUnitPurchasePriceUsd' => $minUnitPurchasePriceUsd,
            'maxUnitPurchasePriceUsd' => $maxUnitPurchasePriceUsd,
            'includeResultFilters' => $includeResultFilters ? 'true' : null,
        ], static fn ($value) => $value !== null && $value !== '');
    }

    /** @param array<string, mixed> $mergedFilters @return array<string, scalar|null> */
    private static function buildResultFiltersApiQuery(array $mergedFilters): array
    {
        return array_filter([
            'search' => trim((string) ($mergedFilters['search'] ?? '')) !== '' ? $mergedFilters['search'] : null,
            'materialTypes' => ($mergedFilters['materialTypes'] ?? []) !== [] ? implode(',', $mergedFilters['materialTypes']) : null,
            'manufacturers' => ($mergedFilters['manufacturers'] ?? []) !== [] ? implode(',', $mergedFilters['manufacturers']) : null,
            'ageCategories' => ($mergedFilters['ageCategories'] ?? []) !== [] ? implode(',', $mergedFilters['ageCategories']) : null,
            'sizeRanges' => ($mergedFilters['sizeRanges'] ?? []) !== [] ? implode(',', $mergedFilters['sizeRanges']) : null,
            'countryOfOrigins' => ($mergedFilters['countryOfOrigins'] ?? []) !== [] ? implode(',', $mergedFilters['countryOfOrigins']) : null,
            'groupGuids' => ($mergedFilters['groupGuids'] ?? []) !== [] ? implode(',', $mergedFilters['groupGuids']) : null,
            'storeGuids' => ($mergedFilters['storeGuids'] ?? []) !== [] ? implode(',', $mergedFilters['storeGuids']) : null,
            'isAvailable' => ($mergedFilters['isAvailable'] ?? null) === null ? null : ($mergedFilters['isAvailable'] ? 'true' : 'false'),
            'hasImage' => ($mergedFilters['hasImage'] ?? null) === null ? null : ($mergedFilters['hasImage'] ? 'true' : 'false'),
            'minWarehouseQuantity' => $mergedFilters['minWarehouseQuantity'] ?? null,
            'maxWarehouseQuantity' => $mergedFilters['maxWarehouseQuantity'] ?? null,
            'minUnitSalePriceSyp' => $mergedFilters['minUnitSalePriceSyp'] ?? null,
            'maxUnitSalePriceSyp' => $mergedFilters['maxUnitSalePriceSyp'] ?? null,
            'minUnitSalePriceUsd' => $mergedFilters['minUnitSalePriceUsd'] ?? null,
            'maxUnitSalePriceUsd' => $mergedFilters['maxUnitSalePriceUsd'] ?? null,
            'minUnitPurchasePriceUsd' => $mergedFilters['minUnitPurchasePriceUsd'] ?? null,
            'maxUnitPurchasePriceUsd' => $mergedFilters['maxUnitPurchasePriceUsd'] ?? null,
        ], static fn ($value) => $value !== null && $value !== '');
    }

    /** Facet lists follow availability unless the client explicitly chose "unavailable". */
    private static function shouldIncludeZeroCountFilterOptions(?bool $isAvailable): bool
    {
        return $isAvailable === false;
    }

    /**
     * Client selections that must not narrow displayed facet options.
     *
     * @return array<string, mixed>
     */
    private static function emptyClientFilterOverlay(array $requestFilters): array
    {
        return [
            'search' => '',
            'materialTypes' => [],
            'manufacturers' => [],
            'ageCategories' => [],
            'sizeRanges' => [],
            'countryOfOrigins' => [],
            'groupGuids' => [],
            'storeGuids' => [],
            'isAvailable' => $requestFilters['isAvailable'] ?? null,
            'hasImage' => null,
            'minWarehouseQuantity' => null,
            'maxWarehouseQuantity' => null,
            'minUnitSalePriceSyp' => null,
            'maxUnitSalePriceSyp' => null,
            'minUnitSalePriceUsd' => null,
            'maxUnitSalePriceUsd' => null,
            'minUnitPurchasePriceUsd' => null,
            'maxUnitPurchasePriceUsd' => null,
        ];
    }

    /**
     * Build facet-query filters from policy/section rules only.
     * User search and facet selections affect products, not the filter sidebar.
     *
     * @param array<string, mixed> $baseRules
     * @param array<string, mixed> $requestFilters
     * @return array<string, mixed>
     */
    private static function buildIndependentDisplayFacetFilters(array $baseRules, array $requestFilters): array
    {
        $independentFilters = self::mergeCatalogFilters($baseRules, self::emptyClientFilterOverlay($requestFilters));

        return self::mergedFiltersForDisplayFacets($independentFilters);
    }

    /**
     * @param array<string, mixed> $mergedFilters
     * @return array<string, mixed>
     */
    private static function mergedFiltersForDisplayFacets(array $mergedFilters): array
    {
        if (($mergedFilters['isAvailable'] ?? null) === false) {
            return $mergedFilters;
        }

        $displayFilters = $mergedFilters;
        $displayFilters['isAvailable'] = true;

        return $displayFilters;
    }

    /** @param array<string, mixed> $facet */
    private static function facetHasPositiveCount(array $facet): bool
    {
        $count = $facet['count'] ?? null;

        return $count === null || (int) $count > 0;
    }

    /** @param array<string, scalar|null> $apiQuery @return array<string, mixed> */
    private static function requestResultFiltersFromApi(array $apiQuery): array
    {
        ksort($apiQuery);
        $cacheKey = 'store_result_filters_api_v2:' . hash('sha256', json_encode($apiQuery, JSON_UNESCAPED_UNICODE));
        $cached = ResponseCache::get($cacheKey);
        if (is_array($cached) && $cached !== []) {
            self::$lastFiltersPayloadSource = 'portal-api-cache';

            return $cached;
        }

        $response = ApiClient::get('/api/materials/result-filters', $apiQuery, 45);
        if ($response['ok']) {
            $data = is_array($response['data'] ?? null) ? $response['data'] : [];
            $resultFilters = self::extractResultFiltersFromApiData($data);
            if ($resultFilters !== []) {
                ResponseCache::set($cacheKey, $resultFilters, 900);
            }
            self::$lastFiltersPayloadSource = 'api-result-filters';

            return $resultFilters;
        }

        if ((int) ($response['status'] ?? 0) !== 404) {
            self::$lastFiltersPayloadSource = 'api-error';

            return [];
        }

        $fallbackQuery = $apiQuery;
        $fallbackQuery['page'] = 1;
        $fallbackQuery['pageSize'] = 1;
        $fallbackQuery['includeResultFilters'] = 'true';
        $fallbackQuery['includeTotalCount'] = 'false';
        $materials = ApiClient::get('/api/materials', $fallbackQuery, 45);
        if (!$materials['ok']) {
            self::$lastFiltersPayloadSource = 'api-fallback-error';

            return [];
        }
        $data = is_array($materials['data'] ?? null) ? $materials['data'] : [];
        $resultFilters = self::extractResultFiltersFromApiData($data);
        if ($resultFilters !== []) {
            ResponseCache::set($cacheKey, $resultFilters, 900);
        }
        self::$lastFiltersPayloadSource = 'api-fallback-legacy';

        return $resultFilters;
    }

    /** @return list<string> */
    private static function parseList(mixed $raw): array
    {
        $values = is_array($raw) ? $raw : explode(',', (string) $raw);
        $result = [];
        foreach ($values as $value) {
            $item = trim((string) $value);
            if ($item !== '') {
                $result[] = $item;
            }
        }

        return array_values(array_unique($result));
    }

    private static function parseNullableBool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        $value = trim(strtolower((string) $value));

        return match ($value) {
            '1', 'true', 'yes', 'on' => true,
            '0', 'false', 'no', 'off' => false,
            default => null,
        };
    }

    private static function normalizeSort(mixed $sort): string
    {
        $sort = trim(is_array($sort) ? '' : (string) $sort);
        if ($sort === '') {
            return 'number:asc';
        }

        $allowedFixed = [
            'number:asc',
            'number:desc',
            'name:asc',
            'name:desc',
            '-unitSalePriceSyp',
            'unitSalePriceSyp:desc',
            '-unitSalePriceUsd',
            'unitSalePriceUsd:desc',
        ];
        if (in_array($sort, $allowedFixed, true)) {
            return $sort;
        }

        $field = $sort;
        $dir = 'asc';
        if (str_starts_with($sort, '-')) {
            $field = substr($sort, 1);
            $dir = 'desc';
        } elseif (str_contains($sort, ':')) {
            [$field, $dirPart] = explode(':', $sort, 2);
            $dir = strtolower(trim($dirPart)) === 'desc' ? 'desc' : 'asc';
        }
        $field = trim($field);
        if ($field === '' || !in_array($field, AccessPolicyService::ALLOWED_CLIENT_SORT_FIELDS, true)) {
            return 'number:asc';
        }

        if ($dir === 'desc' && in_array($field, ['unitSalePriceSyp', 'unitSalePriceUsd'], true)) {
            return '-' . $field;
        }

        return $field . ':' . $dir;
    }

    /** @return array<string, list<array{value: string, count: int|null}>> */
    private static function loadStaticResultFilters(): array
    {
        try {
            return self::buildResultFiltersFromFilterOptions(self::getCachedFilterOptions());
        } catch (\Throwable) {
            return [];
        }
    }

    /** @param array<string, mixed> $response */
    private static function extractApiError(array $response): string
    {
        $status = (int) ($response['status'] ?? 0);
        $data = $response['data'] ?? null;
        if (is_array($data)) {
            $messages = [];
            foreach (['message', 'title', 'detail'] as $field) {
                if (!empty($data[$field]) && is_string($data[$field])) {
                    $messages[] = trim($data[$field]);
                }
            }
            if (isset($data['errors']) && is_array($data['errors'])) {
                foreach ($data['errors'] as $field => $fieldErrors) {
                    if (!is_array($fieldErrors)) {
                        continue;
                    }
                    foreach ($fieldErrors as $fieldError) {
                        $errorText = trim((string) $fieldError);
                        if ($errorText !== '') {
                            $messages[] = $field . ': ' . $errorText;
                        }
                    }
                }
            }
            $messages = array_values(array_unique(array_filter($messages, static fn ($value) => trim((string) $value) !== '')));
            if ($messages !== []) {
                return 'تعذر جلب المواد من API (رمز ' . $status . '): ' . implode(' | ', $messages);
            }
        }

        return 'تعذر جلب المواد من API (رمز ' . $status . ')';
    }

    /**
     * @param array<string, mixed> $policyRules
     * @param array<string, mixed> $overlayRules
     * @return array<string, mixed>
     */
    private static function mergeFilterRuleSets(array $policyRules, array $overlayRules): array
    {
        $hasConflict = false;
        $merged = AccessPolicyService::defaultFilterRules();

        $policyKeyword = trim((string) ($policyRules['keyword'] ?? ''));
        $overlayKeyword = trim((string) ($overlayRules['keyword'] ?? ''));
        if ($policyKeyword !== '' && $overlayKeyword !== '') {
            $merged['keyword'] = trim($policyKeyword . ' ' . $overlayKeyword);
        } elseif ($overlayKeyword !== '') {
            $merged['keyword'] = $overlayKeyword;
        } else {
            $merged['keyword'] = $policyKeyword;
        }

        foreach ([
            'material_types',
            'age_categories',
            'manufacturers',
            'size_ranges',
            'country_origins',
            'store_guids',
            'group_guids',
        ] as $key) {
            $merged[$key] = self::mergeConstrainedValues(
                self::parseList($policyRules[$key] ?? []),
                self::parseList($overlayRules[$key] ?? []),
                $hasConflict
            );
        }

        $merged['is_available'] = self::mergeNullableBool(
            array_key_exists('is_available', $policyRules) ? $policyRules['is_available'] : null,
            array_key_exists('is_available', $overlayRules) ? $overlayRules['is_available'] : null,
            $hasConflict
        );
        $merged['has_image'] = self::mergeNullableBool(
            array_key_exists('has_image', $policyRules) ? $policyRules['has_image'] : null,
            array_key_exists('has_image', $overlayRules) ? $overlayRules['has_image'] : null,
            $hasConflict
        );

        foreach ([
            'min_warehouse_quantity',
            'min_unit_sale_price_syp',
            'min_unit_sale_price_usd',
            'min_unit_purchase_price_usd',
        ] as $key) {
            $merged[$key] = self::mergeMinFloat(
                self::nullableFloat($policyRules[$key] ?? null),
                self::nullableFloat($overlayRules[$key] ?? null)
            );
        }
        foreach ([
            'max_warehouse_quantity',
            'max_unit_sale_price_syp',
            'max_unit_sale_price_usd',
            'max_unit_purchase_price_usd',
        ] as $key) {
            $merged[$key] = self::mergeMaxFloat(
                self::nullableFloat($policyRules[$key] ?? null),
                self::nullableFloat($overlayRules[$key] ?? null)
            );
        }

        self::validateNumericRanges($merged, $hasConflict);

        if ($hasConflict) {
            $merged['keyword'] = '__conflict__';
        }

        return $merged;
    }

    /**
     * @param array<string, mixed> $policyRules
     * @param array<string, mixed> $userFilters
     * @return array{
     *   has_conflict: bool,
     *   search: string,
     *   materialTypes: list<string>,
     *   manufacturers: list<string>,
     *   ageCategories: list<string>,
     *   sizeRanges: list<string>,
     *   countryOfOrigins: list<string>,
     *   groupGuids: list<string>,
     *   storeGuids: list<string>,
     *   isAvailable: bool|null,
     *   hasImage: bool|null,
     *   minWarehouseQuantity: float|null,
     *   maxWarehouseQuantity: float|null,
     *   minUnitSalePriceSyp: float|null,
     *   maxUnitSalePriceSyp: float|null,
     *   minUnitSalePriceUsd: float|null,
     *   maxUnitSalePriceUsd: float|null,
     *   minUnitPurchasePriceUsd: float|null,
     *   maxUnitPurchasePriceUsd: float|null
     * }
     */
    private static function mergeCatalogFilters(array $policyRules, array $userFilters): array
    {
        $overlayRules = AccessPolicyService::defaultFilterRules();
        $overlayRules['keyword'] = trim((string) ($userFilters['search'] ?? ''));
        $overlayRules['material_types'] = $userFilters['materialTypes'] ?? [];
        $overlayRules['manufacturers'] = $userFilters['manufacturers'] ?? [];
        $overlayRules['age_categories'] = $userFilters['ageCategories'] ?? [];
        $overlayRules['size_ranges'] = $userFilters['sizeRanges'] ?? [];
        $overlayRules['country_origins'] = $userFilters['countryOfOrigins'] ?? [];
        $overlayRules['group_guids'] = $userFilters['groupGuids'] ?? [];
        $overlayRules['store_guids'] = $userFilters['storeGuids'] ?? [];
        $overlayRules['is_available'] = $userFilters['isAvailable'] ?? null;
        $overlayRules['has_image'] = $userFilters['hasImage'] ?? null;
        $overlayRules['min_warehouse_quantity'] = $userFilters['minWarehouseQuantity'] ?? null;
        $overlayRules['max_warehouse_quantity'] = $userFilters['maxWarehouseQuantity'] ?? null;
        $overlayRules['min_unit_sale_price_syp'] = $userFilters['minUnitSalePriceSyp'] ?? null;
        $overlayRules['max_unit_sale_price_syp'] = $userFilters['maxUnitSalePriceSyp'] ?? null;
        $overlayRules['min_unit_sale_price_usd'] = $userFilters['minUnitSalePriceUsd'] ?? null;
        $overlayRules['max_unit_sale_price_usd'] = $userFilters['maxUnitSalePriceUsd'] ?? null;
        $overlayRules['min_unit_purchase_price_usd'] = $userFilters['minUnitPurchasePriceUsd'] ?? null;
        $overlayRules['max_unit_purchase_price_usd'] = $userFilters['maxUnitPurchasePriceUsd'] ?? null;

        $merged = self::mergeFilterRuleSets($policyRules, $overlayRules);
        $hasConflict = trim((string) ($merged['keyword'] ?? '')) === '__conflict__';

        return [
            'has_conflict' => $hasConflict,
            'search' => $hasConflict ? '' : trim((string) ($merged['keyword'] ?? '')),
            'materialTypes' => self::parseList($merged['material_types'] ?? []),
            'manufacturers' => self::parseList($merged['manufacturers'] ?? []),
            'ageCategories' => self::parseList($merged['age_categories'] ?? []),
            'sizeRanges' => self::parseList($merged['size_ranges'] ?? []),
            'countryOfOrigins' => self::parseList($merged['country_origins'] ?? []),
            'groupGuids' => self::parseList($merged['group_guids'] ?? []),
            'storeGuids' => self::parseList($merged['store_guids'] ?? []),
            'isAvailable' => array_key_exists('is_available', $merged) ? $merged['is_available'] : null,
            'hasImage' => array_key_exists('has_image', $merged) ? $merged['has_image'] : null,
            'minWarehouseQuantity' => self::nullableFloat($merged['min_warehouse_quantity'] ?? null),
            'maxWarehouseQuantity' => self::nullableFloat($merged['max_warehouse_quantity'] ?? null),
            'minUnitSalePriceSyp' => self::nullableFloat($merged['min_unit_sale_price_syp'] ?? null),
            'maxUnitSalePriceSyp' => self::nullableFloat($merged['max_unit_sale_price_syp'] ?? null),
            'minUnitSalePriceUsd' => self::nullableFloat($merged['min_unit_sale_price_usd'] ?? null),
            'maxUnitSalePriceUsd' => self::nullableFloat($merged['max_unit_sale_price_usd'] ?? null),
            'minUnitPurchasePriceUsd' => self::nullableFloat($merged['min_unit_purchase_price_usd'] ?? null),
            'maxUnitPurchasePriceUsd' => self::nullableFloat($merged['max_unit_purchase_price_usd'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $storeOptions
     * @param callable(string): bool $isClientFilterVisible
     * @return array<string, mixed>
     */
    private static function parseRequestFilters(array $query, array $storeOptions, callable $isClientFilterVisible): array
    {
        $defaultSort = (string) ($storeOptions['default_sort'] ?? 'number:asc');
        $defaultGroupBy = (string) ($storeOptions['default_group_by'] ?? 'none');
        $allowSorting = (bool) ($storeOptions['allow_sorting'] ?? true);

        return [
            'search' => $isClientFilterVisible('search') ? trim((string) ($query['q'] ?? $query['search'] ?? '')) : '',
            'sort' => ($isClientFilterVisible('sort') && $allowSorting)
                ? self::normalizeSort($query['sort'] ?? $defaultSort)
                : self::normalizeSort($defaultSort),
            'materialTypes' => $isClientFilterVisible('materialTypes') ? self::parseList($query['materialTypes'] ?? []) : [],
            'manufacturers' => $isClientFilterVisible('manufacturers') ? self::parseList($query['manufacturers'] ?? []) : [],
            'ageCategories' => $isClientFilterVisible('ageCategories') ? self::parseList($query['ageCategories'] ?? []) : [],
            'sizeRanges' => $isClientFilterVisible('sizeRanges') ? self::parseList($query['sizeRanges'] ?? []) : [],
            'countryOfOrigins' => $isClientFilterVisible('countryOfOrigins') ? self::parseList($query['countryOfOrigins'] ?? []) : [],
            'groupGuids' => $isClientFilterVisible('groups') ? self::parseList($query['groupGuids'] ?? []) : [],
            'storeGuids' => $isClientFilterVisible('stores') ? self::parseList($query['storeGuids'] ?? []) : [],
            'isAvailable' => $isClientFilterVisible('availability') ? self::parseNullableBool($query['isAvailable'] ?? null) : null,
            'hasImage' => self::parseNullableBool($query['hasImage'] ?? null),
            'minWarehouseQuantity' => $isClientFilterVisible('warehouseRange') ? self::parseNullableFloat($query['minWarehouseQuantity'] ?? null) : null,
            'maxWarehouseQuantity' => $isClientFilterVisible('warehouseRange') ? self::parseNullableFloat($query['maxWarehouseQuantity'] ?? null) : null,
            'minUnitSalePriceSyp' => $isClientFilterVisible('priceSaleSyp') ? self::parseNullableFloat($query['minUnitSalePriceSyp'] ?? null) : null,
            'maxUnitSalePriceSyp' => $isClientFilterVisible('priceSaleSyp') ? self::parseNullableFloat($query['maxUnitSalePriceSyp'] ?? null) : null,
            'minUnitSalePriceUsd' => $isClientFilterVisible('priceSaleUsd') ? self::parseNullableFloat($query['minUnitSalePriceUsd'] ?? null) : null,
            'maxUnitSalePriceUsd' => $isClientFilterVisible('priceSaleUsd') ? self::parseNullableFloat($query['maxUnitSalePriceUsd'] ?? null) : null,
            'minUnitPurchasePriceUsd' => $isClientFilterVisible('pricePurchaseUsd') ? self::parseNullableFloat($query['minUnitPurchasePriceUsd'] ?? null) : null,
            'maxUnitPurchasePriceUsd' => $isClientFilterVisible('pricePurchaseUsd') ? self::parseNullableFloat($query['maxUnitPurchasePriceUsd'] ?? null) : null,
            'groupBy' => $isClientFilterVisible('groupBy')
                ? self::normalizeGroupBy($query['groupBy'] ?? $defaultGroupBy)
                : 'none',
        ];
    }

    private static function normalizeGroupBy(mixed $value): string
    {
        $value = trim((string) $value);

        return in_array($value, ['none', 'ageCategory', 'sizeRange', 'materialType', 'manufacturer', 'countryOfOrigin', 'group'], true)
            ? $value
            : 'none';
    }

    /** @param array<string, mixed> $resultFilters @param array<string, mixed> $policyRules @return array<string, mixed> */
    private static function scopeResultFiltersForPolicy(array $resultFilters, array $policyRules): array
    {
        $scopeStringFacets = static function (array $facets, array $forced): array {
            $facets = array_values(array_filter($facets, static fn (mixed $facet): bool => is_array($facet)));
            $withResults = array_values(array_filter($facets, static function (array $facet): bool {
                $count = $facet['count'] ?? null;

                return $count === null || (int) $count > 0;
            }));
            if ($forced === []) {
                return $withResults;
            }
            $allowed = [];
            foreach ($forced as $value) {
                $allowed[strtolower((string) $value)] = true;
            }

            return array_values(array_filter($withResults, static function (array $facet) use ($allowed): bool {
                return isset($allowed[strtolower((string) ($facet['value'] ?? ''))]);
            }));
        };

        $scopeGroupFacets = static function (array $facets, array $forcedGuids): array {
            $facets = array_values(array_filter($facets, static fn (mixed $facet): bool => is_array($facet)));
            $withResults = array_values(array_filter($facets, static function (array $facet): bool {
                $count = $facet['count'] ?? null;

                return $count === null || (int) $count > 0;
            }));
            if ($forcedGuids === []) {
                return $withResults;
            }
            $allowed = array_flip(array_map('strtolower', $forcedGuids));

            return array_values(array_filter($withResults, static function (array $facet) use ($allowed): bool {
                $guid = strtolower((string) ($facet['guid'] ?? ''));

                return $guid !== '' && isset($allowed[$guid]);
            }));
        };

        $resultFilters['materialTypes'] = $scopeStringFacets(
            is_array($resultFilters['materialTypes'] ?? null) ? $resultFilters['materialTypes'] : [],
            self::parseList($policyRules['material_types'] ?? [])
        );
        $resultFilters['ageCategories'] = $scopeStringFacets(
            is_array($resultFilters['ageCategories'] ?? null) ? $resultFilters['ageCategories'] : [],
            self::parseList($policyRules['age_categories'] ?? [])
        );
        $resultFilters['manufacturers'] = $scopeStringFacets(
            is_array($resultFilters['manufacturers'] ?? null) ? $resultFilters['manufacturers'] : [],
            self::parseList($policyRules['manufacturers'] ?? [])
        );
        $resultFilters['sizeRanges'] = $scopeStringFacets(
            is_array($resultFilters['sizeRanges'] ?? null) ? $resultFilters['sizeRanges'] : [],
            self::parseList($policyRules['size_ranges'] ?? [])
        );
        $resultFilters['countryOfOrigins'] = $scopeStringFacets(
            is_array($resultFilters['countryOfOrigins'] ?? null) ? $resultFilters['countryOfOrigins'] : [],
            self::parseList($policyRules['country_origins'] ?? [])
        );
        $resultFilters['groups'] = $scopeGroupFacets(
            is_array($resultFilters['groups'] ?? null) ? $resultFilters['groups'] : [],
            self::parseList($policyRules['group_guids'] ?? [])
        );

        return $resultFilters;
    }

    /** @return array{stores: list<array<string, mixed>>, groups: list<array<string, mixed>>, materialTypes?: list<string>, manufacturers?: list<string>, ageCategories?: list<string>, sizeRanges?: list<string>, countryOfOrigins?: list<string>} */
    private static function loadFilterOptions(): array
    {
        try {
            $response = ApiClient::get('/api/materials/filter-options');
            if (!$response['ok'] || !is_array($response['data'] ?? null)) {
                return ['stores' => [], 'groups' => []];
            }
            $data = $response['data'];
            $stores = is_array($data['stores'] ?? null) ? $data['stores'] : (is_array($data['Stores'] ?? null) ? $data['Stores'] : []);
            $groups = is_array($data['groups'] ?? null) ? $data['groups'] : (is_array($data['Groups'] ?? null) ? $data['Groups'] : []);
            $normalizeGuidRows = static function (array $rows): array {
                $items = [];
                foreach ($rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $guid = trim((string) ($row['guid'] ?? $row['Guid'] ?? ''));
                    if ($guid === '') {
                        continue;
                    }
                    $items[] = [
                        'guid' => $guid,
                        'name' => trim((string) ($row['name'] ?? $row['Name'] ?? '')),
                        'code' => trim((string) ($row['code'] ?? $row['Code'] ?? '')),
                    ];
                }

                return $items;
            };
            $normalizeStringList = static function (mixed $values): array {
                if (!is_array($values)) {
                    return [];
                }
                $items = [];
                foreach ($values as $value) {
                    $item = trim((string) $value);
                    if ($item !== '') {
                        $items[] = $item;
                    }
                }

                return array_values(array_unique($items));
            };

            return [
                'stores' => $normalizeGuidRows($stores),
                'groups' => $normalizeGuidRows($groups),
                'materialTypes' => $normalizeStringList($data['materialTypes'] ?? $data['MaterialTypes'] ?? []),
                'manufacturers' => $normalizeStringList($data['manufacturers'] ?? $data['Manufacturers'] ?? []),
                'ageCategories' => $normalizeStringList($data['ageCategories'] ?? $data['AgeCategories'] ?? []),
                'sizeRanges' => $normalizeStringList($data['sizeRanges'] ?? $data['SizeRanges'] ?? []),
                'countryOfOrigins' => $normalizeStringList($data['countryOfOrigins'] ?? $data['CountryOfOrigins'] ?? []),
            ];
        } catch (\Throwable) {
            return ['stores' => [], 'groups' => []];
        }
    }

    private static function parseNullableFloat(mixed $value): ?float
    {
        if (is_array($value)) {
            return null;
        }
        $text = trim((string) $value);

        return $text !== '' && is_numeric($text) ? (float) $text : null;
    }

    /** @param list<string> $forced @param list<string> $selected */
    private static function mergeConstrainedValues(array $forced, array $selected, bool &$hasConflict): array
    {
        if ($forced === []) {
            return $selected;
        }
        if ($selected === []) {
            return $forced;
        }

        $forcedMap = [];
        foreach ($forced as $value) {
            $forcedMap[strtolower($value)] = $value;
        }
        $intersection = [];
        foreach ($selected as $value) {
            $key = strtolower($value);
            if (isset($forcedMap[$key])) {
                $intersection[] = $forcedMap[$key];
            }
        }
        $intersection = array_values(array_unique($intersection));
        if ($intersection === []) {
            $hasConflict = true;
        }

        return $intersection;
    }

    private static function mergeNullableBool(?bool $forced, ?bool $selected, bool &$hasConflict): ?bool
    {
        if ($forced === null) {
            return $selected;
        }
        if ($selected === null) {
            return $forced;
        }
        if ($forced !== $selected) {
            $hasConflict = true;
        }

        return $forced;
    }

    private static function mergeMinFloat(?float $forced, ?float $selected): ?float
    {
        if ($forced === null) {
            return $selected;
        }
        if ($selected === null) {
            return $forced;
        }

        return max($forced, $selected);
    }

    private static function mergeMaxFloat(?float $forced, ?float $selected): ?float
    {
        if ($forced === null) {
            return $selected;
        }
        if ($selected === null) {
            return $forced;
        }

        return min($forced, $selected);
    }

    /** @param array<string, mixed> $rules */
    private static function validateNumericRanges(array $rules, bool &$hasConflict): void
    {
        $pairs = [
            ['min_warehouse_quantity', 'max_warehouse_quantity'],
            ['min_unit_sale_price_syp', 'max_unit_sale_price_syp'],
            ['min_unit_sale_price_usd', 'max_unit_sale_price_usd'],
            ['min_unit_purchase_price_usd', 'max_unit_purchase_price_usd'],
        ];
        foreach ($pairs as [$minKey, $maxKey]) {
            $min = self::nullableFloat($rules[$minKey] ?? null);
            $max = self::nullableFloat($rules[$maxKey] ?? null);
            if ($min !== null && $max !== null && $min > $max) {
                $hasConflict = true;
            }
        }
    }

    private static function nullableFloat(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_numeric((string) $value) ? (float) $value : null;
    }

    /**
     * @param array<string, mixed> $merged
     * @return array<string, mixed>
     */
    private static function catalogFiltersToPolicyRules(array $merged): array
    {
        return [
            'keyword' => (string) ($merged['search'] ?? ''),
            'material_types' => $merged['materialTypes'] ?? [],
            'manufacturers' => $merged['manufacturers'] ?? [],
            'age_categories' => $merged['ageCategories'] ?? [],
            'size_ranges' => $merged['sizeRanges'] ?? [],
            'country_origins' => $merged['countryOfOrigins'] ?? [],
            'group_guids' => $merged['groupGuids'] ?? [],
            'store_guids' => $merged['storeGuids'] ?? [],
            'is_available' => $merged['isAvailable'] ?? null,
            'has_image' => $merged['hasImage'] ?? null,
            'min_warehouse_quantity' => $merged['minWarehouseQuantity'] ?? null,
            'max_warehouse_quantity' => $merged['maxWarehouseQuantity'] ?? null,
            'min_unit_sale_price_syp' => $merged['minUnitSalePriceSyp'] ?? null,
            'max_unit_sale_price_syp' => $merged['maxUnitSalePriceSyp'] ?? null,
            'min_unit_sale_price_usd' => $merged['minUnitSalePriceUsd'] ?? null,
            'max_unit_sale_price_usd' => $merged['maxUnitSalePriceUsd'] ?? null,
            'min_unit_purchase_price_usd' => $merged['minUnitPurchasePriceUsd'] ?? null,
            'max_unit_purchase_price_usd' => $merged['maxUnitPurchasePriceUsd'] ?? null,
        ];
    }

    /** @param list<array<string, mixed>> $products @return list<array<string, mixed>> */
    private static function sortProducts(array $products, string $sort): array
    {
        $normalized = self::normalizeSort($sort);
        $field = $normalized;
        $dir = 'asc';
        if (str_starts_with($normalized, '-')) {
            $field = substr($normalized, 1);
            $dir = 'desc';
        } elseif (str_contains($normalized, ':')) {
            [$field, $dirPart] = explode(':', $normalized, 2);
            $dir = strtolower(trim($dirPart)) === 'desc' ? 'desc' : 'asc';
        }

        $fieldMap = [
            'number' => ['materialCode', 'code'],
            'materialType' => ['materialType'],
            'manufacturer' => ['manufacturer'],
            'ageCategory' => ['ageCategory'],
            'sizeRange' => ['sizeRange'],
            'countryOfOrigin' => ['countryOfOrigin'],
            'name' => ['name'],
            'unitSalePriceSyp' => ['unitSalePriceSyp'],
            'unitSalePriceUsd' => ['unitSalePriceUsd'],
        ];
        $keys = $fieldMap[$field] ?? ['materialCode', 'code'];

        usort($products, static function (array $a, array $b) use ($keys, $dir): int {
            $va = null;
            $vb = null;
            foreach ($keys as $key) {
                if ($va === null && array_key_exists($key, $a)) {
                    $va = $a[$key];
                }
                if ($vb === null && array_key_exists($key, $b)) {
                    $vb = $b[$key];
                }
            }
            $va = $va ?? '';
            $vb = $vb ?? '';
            if (is_numeric($va) && is_numeric($vb)) {
                $cmp = (float) $va <=> (float) $vb;
            } else {
                $cmp = strnatcasecmp((string) $va, (string) $vb);
            }

            return $dir === 'desc' ? -$cmp : $cmp;
        });

        return $products;
    }

    /** @param array<string, mixed> $policyRules @return list<string> */
    private static function lockedClientFilters(array $policyRules): array
    {
        return self::lockedPolicyClientFilters($policyRules);
    }

    /** @param array<string, mixed> $policyRules @return list<string> */
    private static function lockedPolicyClientFilters(array $policyRules): array
    {
        $locked = [];
        if (trim((string) ($policyRules['keyword'] ?? '')) !== '') {
            $locked[] = 'search';
        }
        if (array_key_exists('is_available', $policyRules) && $policyRules['is_available'] !== null) {
            $locked[] = 'availability';
        }
        if (self::parseList($policyRules['material_types'] ?? []) !== []) {
            $locked[] = 'materialTypes';
        }
        if (self::parseList($policyRules['age_categories'] ?? []) !== []) {
            $locked[] = 'ageCategories';
        }
        if (self::parseList($policyRules['manufacturers'] ?? []) !== []) {
            $locked[] = 'manufacturers';
        }
        if (self::parseList($policyRules['size_ranges'] ?? []) !== []) {
            $locked[] = 'sizeRanges';
        }
        if (self::parseList($policyRules['country_origins'] ?? []) !== []) {
            $locked[] = 'countryOfOrigins';
        }
        if (self::parseList($policyRules['store_guids'] ?? []) !== []) {
            $locked[] = 'stores';
        }
        if (self::parseList($policyRules['group_guids'] ?? []) !== []) {
            $locked[] = 'groups';
        }
        foreach ([
            'min_warehouse_quantity' => 'warehouseRange',
            'max_warehouse_quantity' => 'warehouseRange',
            'min_unit_sale_price_syp' => 'priceSaleSyp',
            'max_unit_sale_price_syp' => 'priceSaleSyp',
            'min_unit_sale_price_usd' => 'priceSaleUsd',
            'max_unit_sale_price_usd' => 'priceSaleUsd',
            'min_unit_purchase_price_usd' => 'pricePurchaseUsd',
            'max_unit_purchase_price_usd' => 'pricePurchaseUsd',
        ] as $ruleKey => $filterCode) {
            $value = $policyRules[$ruleKey] ?? null;
            if ($value !== null && $value !== '') {
                $locked[] = $filterCode;
            }
        }

        return array_values(array_unique($locked));
    }

    /** @param array<string, mixed> $sectionRules @return list<string> */
    private static function lockedSectionClientFilters(array $sectionRules): array
    {
        $locked = [];
        if (trim((string) ($sectionRules['keyword'] ?? '')) !== '') {
            $locked[] = 'search';
        }
        if (array_key_exists('is_available', $sectionRules) && $sectionRules['is_available'] !== null) {
            $locked[] = 'availability';
        }
        if (self::parseList($sectionRules['material_types'] ?? []) !== []) {
            $locked[] = 'materialTypes';
        }
        if (self::parseList($sectionRules['age_categories'] ?? []) !== []) {
            $locked[] = 'ageCategories';
        }
        if (self::parseList($sectionRules['manufacturers'] ?? []) !== []) {
            $locked[] = 'manufacturers';
        }
        if (self::parseList($sectionRules['size_ranges'] ?? []) !== []) {
            $locked[] = 'sizeRanges';
        }
        if (self::parseList($sectionRules['country_origins'] ?? []) !== []) {
            $locked[] = 'countryOfOrigins';
        }
        if (self::parseList($sectionRules['store_guids'] ?? []) !== []) {
            $locked[] = 'stores';
        }
        if (self::parseList($sectionRules['group_guids'] ?? []) !== []) {
            $locked[] = 'groups';
        }
        foreach ([
            'min_warehouse_quantity' => 'warehouseRange',
            'max_warehouse_quantity' => 'warehouseRange',
            'min_unit_sale_price_syp' => 'priceSaleSyp',
            'max_unit_sale_price_syp' => 'priceSaleSyp',
            'min_unit_sale_price_usd' => 'priceSaleUsd',
            'max_unit_sale_price_usd' => 'priceSaleUsd',
            'min_unit_purchase_price_usd' => 'pricePurchaseUsd',
            'max_unit_purchase_price_usd' => 'pricePurchaseUsd',
        ] as $ruleKey => $filterCode) {
            $value = $sectionRules[$ruleKey] ?? null;
            if ($value !== null && $value !== '') {
                $locked[] = $filterCode;
            }
        }

        return array_values(array_unique($locked));
    }

    private static bool $labMixedCatalog = false;

    private static bool $labSeasonOnly = false;

    /**
     * Trial pages include zero-stock rows unless the customer chose "متوفر".
     */
    private static function labSkipsSellableStock(?bool $requestedAvailability): bool
    {
        return self::$labMixedCatalog && $requestedAvailability !== true;
    }

    /** Mixed trial pages put coming-soon rows after the live available order. Explicit availability filters stay single-sided. */
    private static function labOrdersUnavailableLast(?bool $requestedAvailability): bool
    {
        return self::$labMixedCatalog && $requestedAvailability === null;
    }

    /**
     * Splits the requested groups into in-season and other groups. Without a group filter, "other" is every known group outside the season.
     *
     * @param list<string> $groupGuids
     * @param list<string> $seasonGuids
     * @return array{in: list<string>, out: list<string>}|null
     */
    public static function labSeasonSplit(array $groupGuids, array $seasonGuids, ?array $knownGroups = null): ?array
    {
        if ($seasonGuids === []) {
            return null;
        }
        $seasonMap = array_flip(array_map('strtolower', $seasonGuids));
        if ($groupGuids === []) {
            $known = $knownGroups ?? (self::getCachedFilterOptions()['groups'] ?? []);
            foreach (is_array($known) ? $known : [] as $group) {
                $guid = trim((string) (is_array($group) ? ($group['guid'] ?? '') : $group));
                if ($guid !== '') {
                    $groupGuids[] = $guid;
                }
            }
            if ($groupGuids === []) {
                return null;
            }
            $in = $seasonGuids;
        } else {
            $in = array_values(array_filter($groupGuids, static fn (string $g): bool => isset($seasonMap[strtolower($g)])));
        }
        $out = array_values(array_unique(array_filter($groupGuids, static fn (string $g): bool => !isset($seasonMap[strtolower($g)]))));
        if ($in === [] || $out === []) {
            return null;
        }

        return ['in' => array_values(array_unique($in)), 'out' => $out];
    }

    /**
     * One page across several API queries read back to back, each in its own order.
     *
     * @param list<callable(int, int): array<string, mixed>> $segments
     * @return array{products: list<array<string, mixed>>, totalCount: int, resultFilters: array<string, mixed>, apiError: string|null}
     */
    public static function fetchLabSegmentedPage(int $page, int $pageSize, array $segments, ?string $offerSlug): array
    {
        $pageSize = max(1, $pageSize);
        $offset = (max(1, $page) - 1) * $pageSize;
        $cursor = 0;
        $products = [];
        $resultFilters = [];
        foreach ($segments as $fetch) {
            $slice = self::readAvailabilitySlice(
                static fn (int $apiPage, int $apiPageSize, bool $available): array => $fetch($apiPage, $apiPageSize),
                true,
                max(0, $offset - $cursor),
                $pageSize - count($products),
                $pageSize,
                $offerSlug
            );
            if ($slice['apiError'] !== null) {
                return ['products' => [], 'totalCount' => 0, 'resultFilters' => [], 'apiError' => $slice['apiError']];
            }
            $products = array_merge($products, $slice['products']);
            $cursor += $slice['totalCount'];
            if ($resultFilters === []) {
                $resultFilters = $slice['resultFilters'];
            }
        }

        return [
            'products' => self::dedupeLabMaterials($products),
            'totalCount' => $cursor,
            'resultFilters' => $resultFilters,
            'apiError' => null,
        ];
    }

    /**
     * Number of materials in the given groups, for the dashboard. Null when the API is unreachable.
     *
     * @param list<string> $groupGuids
     */
    public static function countMaterialsInGroups(array $groupGuids, ?bool $isAvailable = true): ?int
    {
        if ($groupGuids === []) {
            return 0;
        }
        try {
            $response = self::fetchMaterialsExtended(1, 1, '', 'number:asc', [], [], [], [], [], $groupGuids, [], $isAvailable, null, false, false, null, null, null, null, null, null, null, null);
        } catch (\Throwable) {
            return null;
        }
        if (!($response['ok'] ?? false)) {
            return null;
        }
        $data = is_array($response['data'] ?? null) ? $response['data'] : [];

        return max(0, (int) ($data['totalCount'] ?? $data['TotalCount'] ?? 0));
    }

    /**
     * @param callable(int, int, bool): array<string, mixed> $fetchPage
     * @return array{products: list<array<string, mixed>>, totalCount: int, resultFilters: array<string, mixed>, apiError: string|null}
     */
    private static function fetchLabUnavailableLastPage(
        int $page,
        int $pageSize,
        callable $fetchPage,
        ?string $offerSlug
    ): array {
        $page = max(1, $page);
        $pageSize = max(1, $pageSize);
        $offset = ($page - 1) * $pageSize;
        $empty = static fn (?string $error): array => [
            'products' => [],
            'totalCount' => 0,
            'resultFilters' => [],
            'apiError' => $error,
        ];

        $available = self::readAvailabilitySlice($fetchPage, true, 0, $offset === 0 ? $pageSize : 0, $pageSize, $offerSlug);
        if ($available['apiError'] !== null) {
            return $empty($available['apiError']);
        }

        $availableTotal = $available['totalCount'];
        $window = self::labAvailabilityWindow($offset, $pageSize, $availableTotal, $offset + $pageSize);
        $availableProducts = $offset === 0
            ? array_slice($available['products'], 0, $window['availableLimit'])
            : [];
        if ($offset > 0 && $window['availableLimit'] > 0) {
            $availablePage = self::readAvailabilitySlice(
                $fetchPage,
                true,
                $window['availableOffset'],
                $window['availableLimit'],
                $pageSize,
                $offerSlug
            );
            if ($availablePage['apiError'] !== null) {
                return $empty($availablePage['apiError']);
            }
            $availableProducts = $availablePage['products'];
            if ($available['resultFilters'] === [] && $availablePage['resultFilters'] !== []) {
                $available['resultFilters'] = $availablePage['resultFilters'];
            }
        }

        $unavailable = self::readAvailabilitySlice(
            $fetchPage,
            false,
            $window['unavailableOffset'],
            $window['unavailableLimit'],
            $pageSize,
            $offerSlug
        );
        if ($unavailable['apiError'] !== null) {
            return $empty($unavailable['apiError']);
        }

        $products = self::dedupeLabMaterials(array_merge($availableProducts, $unavailable['products']));
        if ($availableProducts !== [] && ($offset + $pageSize) >= $availableTotal) {
            $products = self::orderUnavailableLast($products);
        }

        $resultFilters = $available['resultFilters'] !== [] ? $available['resultFilters'] : $unavailable['resultFilters'];

        return [
            'products' => $products,
            'totalCount' => $availableTotal + $unavailable['totalCount'],
            'resultFilters' => $resultFilters,
            'apiError' => null,
        ];
    }

    /**
     * @param callable(int, int, bool): array<string, mixed> $fetchPage
     * @return array{products: list<array<string, mixed>>, totalCount: int, resultFilters: array<string, mixed>, apiError: string|null}
     */
    private static function readAvailabilitySlice(
        callable $fetchPage,
        bool $available,
        int $offset,
        int $limit,
        int $pageSize,
        ?string $offerSlug
    ): array {
        $pageSize = max(1, $pageSize);
        $offset = max(0, $offset);
        $limit = max(0, $limit);
        $failed = static fn (array $response): array => [
            'products' => [],
            'totalCount' => 0,
            'resultFilters' => [],
            'apiError' => self::extractApiError($response),
        ];

        if ($limit === 0) {
            $response = $fetchPage(1, 1, $available);
            if (!($response['ok'] ?? false)) {
                return $failed($response);
            }
            $data = is_array($response['data'] ?? null) ? $response['data'] : [];

            return [
                'products' => [],
                'totalCount' => max(0, (int) ($data['totalCount'] ?? $data['TotalCount'] ?? 0)),
                'resultFilters' => self::extractResultFiltersFromApiData($data),
                'apiError' => null,
            ];
        }

        $startPage = intdiv($offset, $pageSize) + 1;
        $endPage = intdiv($offset + $limit - 1, $pageSize) + 1;
        $combined = [];
        $totalCount = 0;
        $resultFilters = [];
        for ($apiPage = $startPage; $apiPage <= $endPage; $apiPage++) {
            $response = $fetchPage($apiPage, $pageSize, $available);
            if (!($response['ok'] ?? false)) {
                return $failed($response);
            }
            $data = is_array($response['data'] ?? null) ? $response['data'] : [];
            if ($apiPage === $startPage) {
                $totalCount = max(0, (int) ($data['totalCount'] ?? $data['TotalCount'] ?? 0));
                $resultFilters = self::extractResultFiltersFromApiData($data);
            }
            $rawItems = $data['items'] ?? $data['Items'] ?? [];
            $rawCount = is_array($rawItems) ? count($rawItems) : 0;
            foreach (self::withOfferPricing(is_array($rawItems) ? $rawItems : [], $offerSlug) as $item) {
                if (is_array($item)) {
                    $combined[] = $item;
                }
            }
            if ($totalCount > 0 && ($apiPage * $pageSize) >= $totalCount) {
                break;
            }
            if ($rawCount < $pageSize) {
                break;
            }
        }

        $skip = $offset - (($startPage - 1) * $pageSize);

        return [
            'products' => array_slice($combined, max(0, $skip), $limit),
            'totalCount' => $totalCount,
            'resultFilters' => $resultFilters,
            'apiError' => null,
        ];
    }

    /**
     * @param list<array<string, mixed>> $products
     * @return list<array<string, mixed>>
     */
    private static function dedupeLabMaterials(array $products): array
    {
        $seen = [];
        $kept = [];
        foreach ($products as $product) {
            if (!is_array($product)) {
                continue;
            }
            $guid = strtolower(trim((string) ($product['materialGuid'] ?? $product['MaterialGuid'] ?? $product['guid'] ?? $product['Guid'] ?? '')));
            if ($guid !== '' && isset($seen[$guid])) {
                continue;
            }
            if ($guid !== '') {
                $seen[$guid] = true;
            }
            $kept[] = $product;
        }

        return $kept;
    }

    /**
     * @param array<string, mixed> $merged
     * @return array<string, mixed>
     */
    private static function applyLabStockWindow(array $merged, ?bool $requestedAvailability): array
    {
        if (!self::labSkipsSellableStock($requestedAvailability)) {
            return $merged;
        }
        $merged['isAvailable'] = $requestedAvailability;
        $merged['minWarehouseQuantity'] = null;

        return $merged;
    }

    /**
     * @param list<array<string, mixed>> $products
     * @param list<string> $guids
     * @param list<string> $storeGuids
     * @return list<array<string, mixed>>
     */
    private static function mergeLabUnavailableProducts(array $products, array $guids, array $storeGuids): array
    {
        $extra = self::fetchUnavailableMaterialsByGuids($guids, $storeGuids);
        if ($extra === []) {
            return $products;
        }
        $seen = [];
        foreach ($products as $product) {
            if (!is_array($product)) {
                continue;
            }
            $guid = strtolower(trim((string) ($product['materialGuid'] ?? $product['MaterialGuid'] ?? $product['guid'] ?? $product['Guid'] ?? '')));
            if ($guid !== '') {
                $seen[$guid] = true;
            }
        }
        foreach ($extra as $product) {
            $guid = strtolower(trim((string) ($product['materialGuid'] ?? $product['MaterialGuid'] ?? $product['guid'] ?? $product['Guid'] ?? '')));
            if ($guid !== '' && isset($seen[$guid])) {
                continue;
            }
            $products[] = $product;
        }

        return $products;
    }

    private static function shouldApplySellableStockFilter(): bool
    {
        return false;
    }

    /** Lightweight sellable filter on a single API page (no multi-page scan). */
    private static function shouldFilterSellableStock(): bool
    {
        return (bool) (self::displayOptions()['allow_cart'] ?? false);
    }

    private static function sellableMinWarehouseQuantity(): float
    {
        return 0.0001;
    }

    /**
     * Paginate sellable products after stock-reservation filtering.
     * API page numbers do not match store page numbers once zero-stock items are removed.
     *
     * @param callable(int, int): array<string, mixed> $fetchPage
     * @return array{
     *   products: list<array<string, mixed>>,
     *   totalCount: int,
     *   resultFilters: array<string, mixed>,
     *   apiError: string|null
     * }
     */
    private static function fetchMaterialsWithSellablePaging(
        int $page,
        int $pageSize,
        callable $fetchPage,
        ?string $contextOfferSlug
    ): array {
        $page = max(1, $page);
        $pageSize = max(1, $pageSize);
        $targetStart = ($page - 1) * $pageSize;
        $targetEnd = $targetStart + $pageSize;
        $collected = [];
        $sellableSeen = 0;
        $apiPage = 1;
        $apiPageSize = min(120, max($pageSize * 2, 48));
        $apiTotalCount = 0;
        $resultFilters = [];
        $maxApiPages = 40;
        $deadline = microtime(true) + 20.0;

        while ($apiPage <= $maxApiPages) {
            if (microtime(true) >= $deadline) {
                break;
            }

            $materials = $fetchPage($apiPage, $apiPageSize);
            if (!($materials['ok'] ?? false)) {
                return [
                    'products' => $collected,
                    'totalCount' => $sellableSeen,
                    'resultFilters' => $resultFilters,
                    'apiError' => self::extractApiError($materials),
                ];
            }

            $data = is_array($materials['data'] ?? null) ? $materials['data'] : [];
            if ($apiPage === 1) {
                $apiTotalCount = max(0, (int) ($data['totalCount'] ?? $data['TotalCount'] ?? 0));
                $resultFilters = self::extractResultFiltersFromApiData($data);
            }

            $rawItems = $data['items'] ?? $data['Items'] ?? [];
            $items = self::withOfferPricing(is_array($rawItems) ? $rawItems : [], $contextOfferSlug);
            $items = StockReservationService::filterSellableProducts($items);

            foreach ($items as $item) {
                if ($sellableSeen >= $targetStart && $sellableSeen < $targetEnd) {
                    $collected[] = $item;
                }
                $sellableSeen++;
            }

            if (count($collected) >= $pageSize) {
                break;
            }

            if ($apiTotalCount > 0 && ($apiPage * $apiPageSize) >= $apiTotalCount) {
                break;
            }

            if ($apiTotalCount === 0 && count($rawItems) < $apiPageSize) {
                break;
            }

            $apiPage++;
        }

        return [
            'products' => $collected,
            'totalCount' => $sellableSeen,
            'resultFilters' => $resultFilters,
            'apiError' => null,
        ];
    }

    /** @return array{stores: list<array<string, mixed>>, groups: list<array<string, mixed>>, materialTypes?: list<string>, manufacturers?: list<string>, ageCategories?: list<string>, sizeRanges?: list<string>, countryOfOrigins?: list<string>} */
    public static function getCachedFilterOptions(): array
    {
        $cacheKey = 'store_filter_options_v2';
        $cached = ResponseCache::get($cacheKey);
        if (is_array($cached) && self::filterOptionsHaveData($cached)) {
            return $cached;
        }

        $options = self::loadFilterOptions();
        if (self::filterOptionsHaveData($options)) {
            ResponseCache::set($cacheKey, $options, 600);
        }

        return $options;
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $policy @return array<string, mixed>|null */
    private static function readCatalogCache(array $query, array $policy): ?array
    {
        $key = self::catalogCacheKey($query, $policy);
        if ($key === null) {
            return null;
        }

        $cached = ResponseCache::get($key);
        if (!is_array($cached)) {
            return null;
        }
        if (self::shouldRejectCachedCatalog($cached)) {
            ResponseCache::forget($key);

            return null;
        }

        return $cached;
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $policy @return array<string, mixed>|null */
    private static function readStaleCatalogCache(array $query, array $policy): ?array
    {
        $key = self::catalogCacheKey($query, $policy);
        if ($key === null) {
            return null;
        }

        $cached = ResponseCache::getStale($key);
        if (!is_array($cached)) {
            return null;
        }
        if (self::shouldRejectCachedCatalog($cached)) {
            return null;
        }

        return $cached;
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $policy @param array<string, mixed> $catalog */
    private static function writeCatalogCache(array $query, array $policy, array $catalog): void
    {
        $key = self::catalogCacheKey($query, $policy);
        if ($key === null) {
            return;
        }

        ResponseCache::set($key, $catalog, 180);
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $policy */
    private static function catalogCacheKey(array $query, array $policy): ?string
    {
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
            return null;
        }

        $readerKey = CustomerSession::check()
            ? 'customer:' . trim((string) (CustomerSession::customer()['id'] ?? ''))
            : 'guest:' . trim((string) ($policy['id'] ?? 'none'));

        $params = $query;
        unset($params['facetFilters'], $params['loadFilterOptions']);
        $policyRules = is_array($policy['filter_rules'] ?? null) ? $policy['filter_rules'] : [];
        $params['_policyStoreGuids'] = self::parseList($policyRules['store_guids'] ?? []);
        if (self::$labMixedCatalog) {
            $params['_labMixed'] = '1';
            $params['_labUnavailableLast'] = '1';
            $params['_season'] = implode(',', StoreSeasonService::priorityGroupGuids());
        }
        ksort($params);

        return 'store_catalog_v11:' . $readerKey . ':' . hash('sha256', json_encode($params, JSON_UNESCAPED_UNICODE));
    }

    /** @param array<string, mixed> $data */
    private static function extractResultFiltersFromApiData(array $data): array
    {
        $raw = $data['resultFilters'] ?? $data['ResultFilters'] ?? null;
        if (!is_array($raw)) {
            if (isset($data['materialTypes']) || isset($data['MaterialTypes']) || isset($data['groups']) || isset($data['Groups'])) {
                $raw = $data;
            } else {
                return [];
            }
        }

        $normalizeStringFacets = static function (mixed $facets): array {
            if (!is_array($facets)) {
                return [];
            }
            $items = [];
            foreach ($facets as $facet) {
                if (!is_array($facet)) {
                    continue;
                }
                $value = trim((string) ($facet['value'] ?? $facet['Value'] ?? ''));
                if ($value === '') {
                    continue;
                }
                $count = $facet['count'] ?? $facet['Count'] ?? null;
                $items[] = [
                    'value' => $value,
                    'count' => $count === null ? null : (int) $count,
                ];
            }

            return $items;
        };

        $normalizeGroupFacets = static function (mixed $facets): array {
            if (!is_array($facets)) {
                return [];
            }
            $items = [];
            foreach ($facets as $facet) {
                if (!is_array($facet)) {
                    continue;
                }
                $guid = trim((string) ($facet['guid'] ?? $facet['Guid'] ?? ''));
                if ($guid === '') {
                    continue;
                }
                $count = $facet['count'] ?? $facet['Count'] ?? null;
                $items[] = [
                    'guid' => $guid,
                    'code' => trim((string) ($facet['code'] ?? $facet['Code'] ?? '')),
                    'name' => trim((string) ($facet['name'] ?? $facet['Name'] ?? '')),
                    'count' => $count === null ? null : (int) $count,
                ];
            }

            return $items;
        };

        return [
            'materialTypes' => $normalizeStringFacets($raw['materialTypes'] ?? $raw['MaterialTypes'] ?? []),
            'ageCategories' => $normalizeStringFacets($raw['ageCategories'] ?? $raw['AgeCategories'] ?? []),
            'manufacturers' => $normalizeStringFacets($raw['manufacturers'] ?? $raw['Manufacturers'] ?? []),
            'sizeRanges' => $normalizeStringFacets($raw['sizeRanges'] ?? $raw['SizeRanges'] ?? []),
            'countryOfOrigins' => $normalizeStringFacets($raw['countryOfOrigins'] ?? $raw['CountryOfOrigins'] ?? []),
            'groups' => $normalizeGroupFacets($raw['groups'] ?? $raw['Groups'] ?? []),
        ];
    }

    /** @param array<string, mixed> $resultFilters */
    private static function resultFiltersAreEmpty(array $resultFilters): bool
    {
        foreach (['materialTypes', 'ageCategories', 'manufacturers', 'sizeRanges', 'countryOfOrigins', 'groups'] as $key) {
            $items = $resultFilters[$key] ?? [];
            if (is_array($items) && $items !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * Merge scoped facet counts with policy-visible options.
     * By default only in-stock/available choices are shown; selecting "unavailable"
     * includes zero-count options. Active selections are always kept visible.
     *
     * @param array<string, mixed> $filterOptions
     * @param array<string, mixed> $scopedFilters
     * @param array<string, mixed> $selectedFilters
     */
    private static function mergeDisplayResultFilters(
        array $filterOptions,
        array $scopedFilters,
        array $selectedFilters = [],
        bool $includeZeroCountOptions = false
    ): array {
        $mergeStringFacets = static function (
            array $globalValues,
            array $scopedFacets,
            array $selectedValues,
            bool $includeZeroCountOptions
        ): array {
            $countByValue = [];
            foreach ($scopedFacets as $facet) {
                if (!is_array($facet)) {
                    continue;
                }
                $value = trim((string) ($facet['value'] ?? ''));
                if ($value === '') {
                    continue;
                }
                $countByValue[strtolower($value)] = $facet['count'] ?? null;
            }

            $merged = [];
            $seen = [];
            $append = static function (string $value, mixed $count) use (&$merged, &$seen): void {
                $value = trim($value);
                if ($value === '') {
                    return;
                }
                $key = strtolower($value);
                if (isset($seen[$key])) {
                    return;
                }
                $seen[$key] = true;
                $merged[] = ['value' => $value, 'count' => $count];
            };

            if ($includeZeroCountOptions) {
                foreach ($globalValues as $value) {
                    $value = trim((string) $value);
                    if ($value === '') {
                        continue;
                    }
                    $append($value, $countByValue[strtolower($value)] ?? 0);
                }
                foreach ($scopedFacets as $facet) {
                    if (!is_array($facet)) {
                        continue;
                    }
                    $value = trim((string) ($facet['value'] ?? ''));
                    if ($value === '') {
                        continue;
                    }
                    $append($value, $facet['count'] ?? null);
                }
            } else {
                if ($globalValues !== []) {
                    foreach ($globalValues as $value) {
                        $value = trim((string) $value);
                        if ($value === '') {
                            continue;
                        }
                        $key = strtolower($value);
                        if (!array_key_exists($key, $countByValue)) {
                            continue;
                        }
                        $count = $countByValue[$key];
                        if ($count !== null && (int) $count <= 0) {
                            continue;
                        }
                        $append($value, $count);
                    }
                } else {
                    foreach ($scopedFacets as $facet) {
                        if (!is_array($facet) || !self::facetHasPositiveCount($facet)) {
                            continue;
                        }
                        $append((string) ($facet['value'] ?? ''), $facet['count'] ?? null);
                    }
                }
            }

            foreach ($selectedValues as $value) {
                $append((string) $value, $countByValue[strtolower(trim((string) $value))] ?? 0);
            }

            return $merged;
        };

        $mergeGroupFacets = static function (
            array $globalGroups,
            array $scopedFacets,
            array $selectedGuids,
            bool $includeZeroCountOptions
        ): array {
            $countByGuid = [];
            $scopedByGuid = [];
            foreach ($scopedFacets as $facet) {
                if (!is_array($facet)) {
                    continue;
                }
                $guid = strtolower(trim((string) ($facet['guid'] ?? '')));
                if ($guid === '') {
                    continue;
                }
                $countByGuid[$guid] = $facet['count'] ?? null;
                $scopedByGuid[$guid] = $facet;
            }

            $globalByGuid = [];
            foreach ($globalGroups as $group) {
                if (!is_array($group)) {
                    continue;
                }
                $guid = strtolower(trim((string) ($group['guid'] ?? '')));
                if ($guid === '') {
                    continue;
                }
                $globalByGuid[$guid] = $group;
            }

            $merged = [];
            $seen = [];
            $appendGroup = static function (string $guid, array $row) use (&$merged, &$seen): void {
                $key = strtolower($guid);
                if ($guid === '' || isset($seen[$key])) {
                    return;
                }
                $seen[$key] = true;
                $merged[] = $row;
            };

            if ($includeZeroCountOptions) {
                foreach ($globalGroups as $group) {
                    if (!is_array($group)) {
                        continue;
                    }
                    $guid = trim((string) ($group['guid'] ?? ''));
                    if ($guid === '') {
                        continue;
                    }
                    $key = strtolower($guid);
                    $appendGroup($guid, [
                        'guid' => $guid,
                        'code' => trim((string) ($group['code'] ?? '')),
                        'name' => trim((string) ($group['name'] ?? '')),
                        'count' => $countByGuid[$key] ?? 0,
                    ]);
                }
                foreach ($scopedFacets as $facet) {
                    if (!is_array($facet)) {
                        continue;
                    }
                    $guid = trim((string) ($facet['guid'] ?? ''));
                    if ($guid === '') {
                        continue;
                    }
                    $appendGroup($guid, [
                        'guid' => $guid,
                        'code' => trim((string) ($facet['code'] ?? '')),
                        'name' => trim((string) ($facet['name'] ?? '')),
                        'count' => $facet['count'] ?? null,
                    ]);
                }
            } elseif ($globalGroups !== []) {
                foreach ($globalGroups as $group) {
                    if (!is_array($group)) {
                        continue;
                    }
                    $guid = trim((string) ($group['guid'] ?? ''));
                    if ($guid === '') {
                        continue;
                    }
                    $key = strtolower($guid);
                    if (!array_key_exists($key, $countByGuid)) {
                        continue;
                    }
                    $count = $countByGuid[$key];
                    if ($count !== null && (int) $count <= 0) {
                        continue;
                    }
                    $appendGroup($guid, [
                        'guid' => $guid,
                        'code' => trim((string) ($group['code'] ?? '')),
                        'name' => trim((string) ($group['name'] ?? '')),
                        'count' => $count,
                    ]);
                }
            } else {
                foreach ($scopedFacets as $facet) {
                    if (!is_array($facet) || !self::facetHasPositiveCount($facet)) {
                        continue;
                    }
                    $guid = trim((string) ($facet['guid'] ?? ''));
                    if ($guid === '') {
                        continue;
                    }
                    $appendGroup($guid, [
                        'guid' => $guid,
                        'code' => trim((string) ($facet['code'] ?? '')),
                        'name' => trim((string) ($facet['name'] ?? '')),
                        'count' => $facet['count'] ?? null,
                    ]);
                }
            }

            foreach ($selectedGuids as $guid) {
                $guid = trim((string) $guid);
                if ($guid === '') {
                    continue;
                }
                $key = strtolower($guid);
                if (isset($seen[$key])) {
                    continue;
                }
                $source = $scopedByGuid[$key] ?? $globalByGuid[$key] ?? null;
                $appendGroup($guid, [
                    'guid' => $guid,
                    'code' => trim((string) (is_array($source) ? ($source['code'] ?? '') : '')),
                    'name' => trim((string) (is_array($source) ? ($source['name'] ?? '') : '')),
                    'count' => $countByGuid[$key] ?? 0,
                ]);
            }

            return $merged;
        };

        $result = $scopedFilters;
        foreach ([
            'materialTypes' => 'materialTypes',
            'ageCategories' => 'ageCategories',
            'manufacturers' => 'manufacturers',
            'sizeRanges' => 'sizeRanges',
            'countryOfOrigins' => 'countryOfOrigins',
        ] as $key => $selectedKey) {
            $global = is_array($filterOptions[$key] ?? null) ? $filterOptions[$key] : [];
            $scoped = is_array($scopedFilters[$key] ?? null) ? $scopedFilters[$key] : [];
            $selected = self::parseList($selectedFilters[$selectedKey] ?? []);
            if ($global !== [] || $scoped !== [] || $selected !== []) {
                $result[$key] = $mergeStringFacets($global, $scoped, $selected, $includeZeroCountOptions);
            }
        }

        $globalGroups = is_array($filterOptions['groups'] ?? null) ? $filterOptions['groups'] : [];
        $scopedGroups = is_array($scopedFilters['groups'] ?? null) ? $scopedFilters['groups'] : [];
        $selectedGroups = self::parseList($selectedFilters['groupGuids'] ?? []);
        if ($globalGroups !== [] || $scopedGroups !== [] || $selectedGroups !== []) {
            $result['groups'] = $mergeGroupFacets(
                $globalGroups,
                $scopedGroups,
                $selectedGroups,
                $includeZeroCountOptions
            );
        }

        return $result;
    }

    /** @param array<string, mixed> $filterOptions @return array<string, mixed> */
    private static function buildResultFiltersFromFilterOptions(array $filterOptions): array
    {
        $toStringFacets = static function (mixed $values): array {
            if (!is_array($values)) {
                return [];
            }
            $items = [];
            foreach ($values as $value) {
                $item = trim((string) $value);
                if ($item === '') {
                    continue;
                }
                $items[] = ['value' => $item, 'count' => null];
            }

            return $items;
        };

        $groupFacets = [];
        foreach (is_array($filterOptions['groups'] ?? null) ? $filterOptions['groups'] : [] as $group) {
            if (!is_array($group)) {
                continue;
            }
            $guid = trim((string) ($group['guid'] ?? ''));
            if ($guid === '') {
                continue;
            }
            $groupFacets[] = [
                'guid' => $guid,
                'code' => trim((string) ($group['code'] ?? '')),
                'name' => trim((string) ($group['name'] ?? '')),
                'count' => null,
            ];
        }

        return [
            'materialTypes' => $toStringFacets($filterOptions['materialTypes'] ?? []),
            'ageCategories' => $toStringFacets($filterOptions['ageCategories'] ?? []),
            'manufacturers' => $toStringFacets($filterOptions['manufacturers'] ?? []),
            'sizeRanges' => $toStringFacets($filterOptions['sizeRanges'] ?? []),
            'countryOfOrigins' => $toStringFacets($filterOptions['countryOfOrigins'] ?? []),
            'groups' => $groupFacets,
        ];
    }

    /** @param array<string, mixed> $filterOptions */
    private static function filterOptionsHaveData(array $filterOptions): bool
    {
        if (($filterOptions['stores'] ?? []) !== [] || ($filterOptions['groups'] ?? []) !== []) {
            return true;
        }
        foreach (['materialTypes', 'manufacturers', 'ageCategories', 'sizeRanges', 'countryOfOrigins'] as $key) {
            if (($filterOptions[$key] ?? []) !== []) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $catalog */
    private static function shouldRejectCachedCatalog(array $catalog): bool
    {
        if ((bool) ($catalog['filters_deferred'] ?? false)) {
            return false;
        }
        if (!(bool) ($catalog['allow_client_filters'] ?? false)) {
            return false;
        }
        if (trim((string) ($catalog['apiError'] ?? '')) !== '') {
            return false;
        }
        if ((int) ($catalog['totalCount'] ?? 0) <= 0) {
            return false;
        }

        return self::resultFiltersAreEmpty(is_array($catalog['resultFilters'] ?? null) ? $catalog['resultFilters'] : []);
    }

    /** @param array<string, mixed> $query @return array{filterOptions: array<string, mixed>, resultFilters: array<string, mixed>} */
    private static string $lastFiltersPayloadSource = 'unknown';

    public static function lastFiltersPayloadSource(): string
    {
        return self::$lastFiltersPayloadSource;
    }

    public static function getClientFiltersPayload(array $query = []): array
    {
        self::$lastFiltersPayloadSource = 'unknown';
        $policy = self::activePolicy();
        if ($policy === null) {
            return [
                'filterOptions' => ['stores' => [], 'groups' => []],
                'resultFilters' => [],
            ];
        }

        $policyRules = is_array($policy['filter_rules'] ?? null) ? $policy['filter_rules'] : [];
        $filterOptions = self::getCachedFilterOptions();
        self::scopeFilterOptionsStoresForPolicy($filterOptions, $policyRules);

        $sectionContext = CatalogSectionResolver::resolve(
            trim((string) ($query['section'] ?? '')),
            trim((string) ($query['offer'] ?? ''))
        );
        $baseRules = $policyRules;
        if ($sectionContext !== null) {
            $sectionRules = is_array($sectionContext['filter_rules'] ?? null) ? $sectionContext['filter_rules'] : [];
            $baseRules = self::mergeFilterRuleSets($policyRules, $sectionRules);
        }

        $storeOptions = is_array($policy['store_options'] ?? null)
            ? $policy['store_options']
            : AccessPolicyService::defaultStoreOptions();
        $visibleClientFilters = AccessPolicyService::resolvedVisibleClientFilters($storeOptions);
        if ($sectionContext !== null) {
            $sectionRules = is_array($sectionContext['filter_rules'] ?? null) ? $sectionContext['filter_rules'] : [];
            $lockedClientFilters = array_values(array_unique(array_merge(
                self::lockedPolicyClientFilters($policyRules),
                self::lockedSectionClientFilters($sectionRules)
            )));
            $isClientFilterVisible = static function (string $code) use ($visibleClientFilters, $lockedClientFilters): bool {
                if (in_array($code, $lockedClientFilters, true)) {
                    return false;
                }

                return in_array($code, $visibleClientFilters, true);
            };
        } else {
            $isClientFilterVisible = static fn (string $code): bool => in_array($code, $visibleClientFilters, true);
        }

        $requestFilters = self::parseRequestFilters($query, $storeOptions, $isClientFilterVisible);
        $includeZeroCountOptions = self::shouldIncludeZeroCountFilterOptions($requestFilters['isAvailable'] ?? null);
        $needsScopedFilters = self::shouldFetchScopedResultFilters($query, $requestFilters, $baseRules);
        if (!$needsScopedFilters) {
            self::$lastFiltersPayloadSource = 'global-options';
            $resultFilters = self::scopeResultFiltersForPolicy(
                self::buildResultFiltersFromFilterOptions($filterOptions),
                $baseRules
            );

            return [
                'filterOptions' => $filterOptions,
                'resultFilters' => $resultFilters,
            ];
        }

        $cachedPayload = self::readScopedFiltersCache($query, $policy);
        if ($cachedPayload !== null) {
            self::$lastFiltersPayloadSource = 'portal-cache';
            $cachedPayload['resultFilters'] = self::mergeDisplayResultFilters(
                $cachedPayload['filterOptions'],
                $cachedPayload['resultFilters'],
                $requestFilters,
                $includeZeroCountOptions
            );

            return $cachedPayload;
        }

        $resultFilters = self::fetchScopedResultFilters($query, $sectionContext, $baseRules, $policyRules, $requestFilters);
        if (self::resultFiltersAreEmpty($resultFilters) && !self::filterRulesHaveImplicitConstraints($baseRules)) {
            $resultFilters = self::scopeResultFiltersForPolicy(
                self::buildResultFiltersFromFilterOptions($filterOptions),
                $baseRules
            );
        } else {
            $resultFilters = self::mergeDisplayResultFilters(
                $filterOptions,
                $resultFilters,
                $requestFilters,
                $includeZeroCountOptions
            );
        }

        $payload = [
            'filterOptions' => $filterOptions,
            'resultFilters' => $resultFilters,
        ];
        if ($needsScopedFilters) {
            self::writeScopedFiltersCache($query, $policy, $payload);
        }

        return $payload;
    }

    /** @param array<string, mixed> $query @param array<string, mixed>|null $sectionContext @param array<string, mixed> $baseRules @param array<string, mixed> $policyRules @param array<string, mixed> $requestFilters @return array<string, mixed> */
    private static function fetchScopedResultFilters(
        array $query,
        ?array $sectionContext,
        array $baseRules,
        array $policyRules,
        array $requestFilters
    ): array {
        $independentFilters = self::buildIndependentDisplayFacetFilters($baseRules, $requestFilters);
        if ($independentFilters['has_conflict'] ?? false) {
            return [];
        }

        // Facet lists follow policy constraints; sellable stock is applied on product pages only.
        $scopeRules = $sectionContext !== null ? $baseRules : $policyRules;

        try {
            $resultFilters = self::requestResultFiltersFromApi(self::buildResultFiltersApiQuery($independentFilters));
            if ($resultFilters === []) {
                return [];
            }

            return self::scopeResultFiltersForPolicy($resultFilters, $scopeRules);
        } catch (\Throwable) {
            return [];
        }
    }

    /** @param array<string, mixed> $filterOptions @param array<string, mixed> $policyRules */
    private static function scopeFilterOptionsStoresForPolicy(array &$filterOptions, array $policyRules): void
    {
        $forcedStoreGuids = self::parseList($policyRules['store_guids'] ?? []);
        if ($forcedStoreGuids === []) {
            return;
        }
        $forcedStoreMap = array_flip(array_map('strtolower', $forcedStoreGuids));
        $filterOptions['stores'] = array_values(array_filter(
            is_array($filterOptions['stores'] ?? null) ? $filterOptions['stores'] : [],
            static fn (array $store): bool => isset($forcedStoreMap[strtolower((string) ($store['guid'] ?? ''))])
        ));
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $requestFilters */
    private static function requestWantsInlineResultFilters(array $query, array $requestFilters): bool
    {
        if (trim((string) ($query['facetFilters'] ?? '')) === '1') {
            return true;
        }

        return self::requestHasActiveFilters($requestFilters);
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $requestFilters @param array<string, mixed> $baseRules */
    private static function shouldFetchScopedResultFilters(array $query, array $requestFilters, array $baseRules): bool
    {
        if (self::requestWantsInlineResultFilters($query, $requestFilters)) {
            return true;
        }

        return self::filterRulesHaveImplicitConstraints($baseRules);
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $policy @return array{filterOptions: array<string, mixed>, resultFilters: array<string, mixed>}|null */
    private static function readScopedFiltersCache(array $query, array $policy): ?array
    {
        $key = self::scopedFiltersCacheKey($query, $policy);
        if ($key === null) {
            return null;
        }
        $cached = ResponseCache::get($key);
        if (!is_array($cached)) {
            return null;
        }
        if (!is_array($cached['filterOptions'] ?? null) || !is_array($cached['resultFilters'] ?? null)) {
            return null;
        }

        return [
            'filterOptions' => $cached['filterOptions'],
            'resultFilters' => $cached['resultFilters'],
        ];
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $policy @param array{filterOptions: array<string, mixed>, resultFilters: array<string, mixed>} $payload */
    private static function writeScopedFiltersCache(array $query, array $policy, array $payload): void
    {
        $key = self::scopedFiltersCacheKey($query, $policy);
        if ($key === null || self::resultFiltersAreEmpty($payload['resultFilters'])) {
            return;
        }

        ResponseCache::set($key, $payload, 600);
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $policy */
    private static function scopedFiltersCacheKey(array $query, array $policy): ?string
    {
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
            return null;
        }

        $readerKey = CustomerSession::check()
            ? 'customer:' . trim((string) (CustomerSession::customer()['id'] ?? ''))
            : 'guest:' . trim((string) ($policy['id'] ?? 'none'));

        // Display facets depend on policy/section context and availability mode only.
        $params = [
            'section' => trim((string) ($query['section'] ?? '')),
            'offer' => trim((string) ($query['offer'] ?? '')),
            'isAvailable' => trim((string) ($query['isAvailable'] ?? '')),
        ];

        return 'store_scoped_filters_v3:' . $readerKey . ':' . hash('sha256', json_encode($params, JSON_UNESCAPED_UNICODE));
    }

    /** @param array<string, mixed> $rules */
    private static function filterRulesHaveImplicitConstraints(array $rules): bool
    {
        if (trim((string) ($rules['keyword'] ?? '')) !== '') {
            return true;
        }
        if (array_key_exists('is_available', $rules) && $rules['is_available'] !== null) {
            return true;
        }
        if (array_key_exists('has_image', $rules) && $rules['has_image'] !== null) {
            return true;
        }
        foreach ([
            'material_types',
            'manufacturers',
            'age_categories',
            'size_ranges',
            'country_origins',
            'group_guids',
            'store_guids',
        ] as $key) {
            if (self::parseList($rules[$key] ?? []) !== []) {
                return true;
            }
        }
        foreach ([
            'min_warehouse_quantity',
            'max_warehouse_quantity',
            'min_unit_sale_price_syp',
            'max_unit_sale_price_syp',
            'min_unit_sale_price_usd',
            'max_unit_sale_price_usd',
            'min_unit_purchase_price_usd',
            'max_unit_purchase_price_usd',
        ] as $key) {
            $value = $rules[$key] ?? null;
            if ($value !== null && $value !== '') {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $requestFilters */
    private static function requestHasActiveFilters(array $requestFilters): bool
    {
        if (trim((string) ($requestFilters['search'] ?? '')) !== '') {
            return true;
        }
        foreach ([
            'materialTypes',
            'manufacturers',
            'ageCategories',
            'sizeRanges',
            'countryOfOrigins',
            'groupGuids',
            'storeGuids',
        ] as $key) {
            if (($requestFilters[$key] ?? []) !== []) {
                return true;
            }
        }
        if (($requestFilters['isAvailable'] ?? null) !== null) {
            return true;
        }
        foreach ([
            'minWarehouseQuantity',
            'maxWarehouseQuantity',
            'minUnitSalePriceSyp',
            'maxUnitSalePriceSyp',
            'minUnitSalePriceUsd',
            'maxUnitSalePriceUsd',
            'minUnitPurchasePriceUsd',
            'maxUnitPurchasePriceUsd',
        ] as $key) {
            if (($requestFilters[$key] ?? null) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $query
     * @param list<string> $visibleClientFilters
     * @param array<string, mixed> $requestFilters
     */
    private static function shouldLoadFilterOptionsOnRequest(array $query, array $visibleClientFilters, array $requestFilters): bool
    {
        if (trim((string) ($query['loadFilterOptions'] ?? '')) === '1') {
            return true;
        }

        if (in_array('stores', $visibleClientFilters, true) && ($requestFilters['storeGuids'] ?? []) !== []) {
            return true;
        }

        if (in_array('groups', $visibleClientFilters, true) && ($requestFilters['groupGuids'] ?? []) !== []) {
            return true;
        }

        return false;
    }

    /** @param array<string, mixed> $baseRules @param array<string, mixed> $overlayRules @return array<string, mixed> */
    public static function mergeShareFilterRules(array $baseRules, array $overlayRules): array
    {
        return self::mergeFilterRuleSets($baseRules, $overlayRules);
    }

    /** @param array<string, mixed> $baseRules @param array<string, mixed> $userFilters @return array<string, mixed> */
    public static function mergeShareCatalogFilters(array $baseRules, array $userFilters): array
    {
        return self::mergeCatalogFilters($baseRules, $userFilters);
    }

    /** @param array<string, mixed> $rules @return list<string> */
    public static function lockedClientFiltersForRules(array $rules): array
    {
        return self::lockedPolicyClientFilters($rules);
    }
}
