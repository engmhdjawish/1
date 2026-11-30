<?php

declare(strict_types=1);

use LightPortal\CartService;
use LightPortal\PricePreference;

/** @var array<string, mixed> $catalog */
/** @var array<string, mixed> $displayOptions */
/** @var string $storePriceCurrency */

$catalog = is_array($catalog ?? null) ? $catalog : [];
$displayOptions = is_array($displayOptions ?? null) ? $displayOptions : [];
$filters = is_array($catalog['filters'] ?? null) ? $catalog['filters'] : [];
$products = is_array($catalog['products'] ?? null) ? $catalog['products'] : [];
$resultFilters = is_array($catalog['resultFilters'] ?? null) ? $catalog['resultFilters'] : [];
$filterOptions = is_array($catalog['filterOptions'] ?? null) ? $catalog['filterOptions'] : [];
$totalCount = (int) ($catalog['totalCount'] ?? 0);
$page = max(1, (int) ($catalog['page'] ?? 1));
$totalPages = max(1, (int) ($catalog['totalPages'] ?? 1));
$searchQuery = trim((string) ($filters['q'] ?? ''));
$activeSort = (string) ($filters['sort'] ?? 'number:asc');
$availabilityValue = ($filters['isAvailable'] ?? null) === true ? '1' : (($filters['isAvailable'] ?? null) === false ? '0' : '');
$hasImageValue = ($filters['hasImage'] ?? null) === true ? '1' : (($filters['hasImage'] ?? null) === false ? '0' : '');

$facetLabels = [
    'ageCategories' => 'الفئة',
    'materialTypes' => 'النوع',
    'sizeRanges' => 'القياس',
    'manufacturers' => 'الشركة',
    'countryOfOrigins' => 'المنشأ',
];
$facetIcons = [
    'ageCategories' => 'groups',
    'materialTypes' => 'category',
    'sizeRanges' => 'straighten',
    'manufacturers' => 'factory',
    'countryOfOrigins' => 'public',
];
$selectedFacets = [];
foreach (array_keys($facetLabels) as $param) {
    $selectedFacets[$param] = array_values(array_filter(
        array_map('strval', is_array($filters[$param] ?? null) ? $filters[$param] : []),
        static fn (string $v): bool => $v !== ''
    ));
}

$baseParams = array_filter([
    'q' => $searchQuery,
], static fn (string $v): bool => $v !== '');
$stateParams = $baseParams;
foreach ($selectedFacets as $param => $values) {
    if ($values !== []) {
        $stateParams[$param] = $values;
    }
}
if ($availabilityValue !== '') {
    $stateParams['isAvailable'] = $availabilityValue;
}
if ($hasImageValue !== '') {
    $stateParams['hasImage'] = $hasImageValue;
}
if (array_key_exists('sort', $_GET) || $activeSort !== 'number:asc') {
    $stateParams['sort'] = $activeSort;
}

$urlWithout = static function (string $param, ?string $value = null) use ($stateParams): string {
    $params = $stateParams;
    if ($value === null || !is_array($params[$param] ?? null)) {
        unset($params[$param]);
    } else {
        $params[$param] = array_values(array_filter($params[$param], static fn (string $v): bool => $v !== $value));
        if ($params[$param] === []) {
            unset($params[$param]);
        }
    }
    // clearing default filters should be explicit empty to override server defaults
    if ($param === 'isAvailable' || $param === 'hasImage') {
        // omit key => server defaults kick in; use sentinel for "all"
        if ($param === 'hasImage') {
            $params['hasImage'] = '';
        }
        if ($param === 'isAvailable') {
            $params['isAvailable'] = '';
        }
    }

    return store_url($params);
};

$facetOptions = static function (string $param, array $selected) use ($resultFilters, $filterOptions): array {
    $options = [];
    foreach ([$resultFilters[$param] ?? [], $filterOptions[$param] ?? []] as $source) {
        if (!is_array($source)) {
            continue;
        }
        foreach ($source as $row) {
            $value = trim((string) (is_array($row) ? ($row['value'] ?? '') : $row));
            if ($value === '' || isset($options[$value])) {
                continue;
            }
            $count = is_array($row) && isset($row['count']) && is_numeric($row['count']) ? (int) $row['count'] : null;
            $options[$value] = $count;
        }
        if ($options !== []) {
            break;
        }
    }
    foreach ($selected as $value) {
        if (!array_key_exists($value, $options)) {
            $options = [$value => null] + $options;
        }
    }

    return $options;
};

$pillFacets = [];
foreach ($facetLabels as $param => $label) {
    $options = $facetOptions($param, $selectedFacets[$param]);
    if ($options === []) {
        continue;
    }
    $pillFacets[$param] = ['label' => $label, 'icon' => $facetIcons[$param], 'options' => $options];
}

$chips = [];
if ($searchQuery !== '') {
    $chips[] = ['text' => $searchQuery, 'icon' => 'search', 'url' => $urlWithout('q'), 'param' => 'q', 'value' => null];
}
foreach ($selectedFacets as $param => $values) {
    foreach ($values as $value) {
        $chips[] = ['text' => $value, 'icon' => null, 'url' => $urlWithout($param, $value), 'param' => $param, 'value' => $value];
    }
}
if ($availabilityValue === '1') {
    $chips[] = ['text' => 'المتوفر فقط', 'icon' => null, 'url' => store_url(array_merge($stateParams, ['isAvailable' => ''])), 'param' => 'isAvailable', 'value' => null];
} elseif ($availabilityValue === '0') {
    $chips[] = ['text' => 'غير المتوفر', 'icon' => null, 'url' => store_url(array_merge($stateParams, ['isAvailable' => ''])), 'param' => 'isAvailable', 'value' => null];
}
if ($hasImageValue === '1') {
    $chips[] = ['text' => 'يحوي صورة', 'icon' => 'image', 'url' => store_url(array_merge($stateParams, ['hasImage' => ''])), 'param' => 'hasImage', 'value' => null];
} elseif ($hasImageValue === '0') {
    $chips[] = ['text' => 'بلا صورة', 'icon' => 'hide_image', 'url' => store_url(array_merge($stateParams, ['hasImage' => ''])), 'param' => 'hasImage', 'value' => null];
}

$hiddenFormParams = $baseParams;
foreach ($selectedFacets as $param => $values) {
    if ($values !== []) {
        $hiddenFormParams[$param] = $values;
    }
}
if ($hasImageValue !== '') {
    $hiddenFormParams['hasImage'] = $hasImageValue;
}

$buildStoreUrl = static function (int $targetPage) use ($stateParams): string {
    $params = $stateParams;
    if ($targetPage > 1) {
        $params['page'] = (string) $targetPage;
    }

    return store_url($params);
};

$cartQty = cart_qty_map();
$clearAllUrl = store_url(array_filter([
    'q' => '',
    'isAvailable' => '',
    'hasImage' => '',
], static fn () => false) + ['isAvailable' => '', 'hasImage' => '']);
?>
<div class="se store-lab">
  <section class="se-search" aria-label="البحث">
    <form class="hn-search" action="store.php" method="get" role="search" data-store-search>
      <?php foreach ($hiddenFormParams as $key => $value): ?>
        <?php if ($key === 'q') continue; ?>
        <?php if (is_array($value)): ?>
          <?php foreach ($value as $item): ?>
            <input type="hidden" name="<?= h($key) ?>[]" value="<?= h((string) $item) ?>">
          <?php endforeach; ?>
        <?php else: ?>
          <input type="hidden" name="<?= h($key) ?>" value="<?= h((string) $value) ?>">
        <?php endif; ?>
      <?php endforeach; ?>
      <label class="hn-search__box">
        <span class="material-symbols-outlined hn-search__icon" aria-hidden="true">search</span>
        <span class="sr-only">ابحث في المواد</span>
        <input type="search" name="q" value="<?= h($searchQuery) ?>" class="hn-search__input" placeholder="ابحث عن مادة أو شركة" autocomplete="off" spellcheck="false" enterkeyhint="search">
      </label>
      <button type="submit" class="hn-search__go">بحث</button>
    </form>
  </section>

  <div
    class="se-live"
    data-se-live
    data-se-total="<?= $totalCount ?>"
    data-se-shown="<?= (int) ($catalog['rangeEnd'] ?? count($products)) ?>"
    data-se-next="<?= $page < $totalPages ? h($buildStoreUrl($page + 1)) : '' ?>"
  >
    <?php if ($pillFacets !== [] || true): ?>
      <form class="se-bar" action="store.php" method="get" data-se-bar>
        <?php foreach ($hiddenFormParams as $key => $value): ?>
          <?php if (is_array($value)): ?>
            <?php foreach ($value as $item): ?>
              <input type="hidden" name="<?= h($key) ?>[]" value="<?= h((string) $item) ?>">
            <?php endforeach; ?>
          <?php else: ?>
            <input type="hidden" name="<?= h($key) ?>" value="<?= h((string) $value) ?>"<?= $key === 'q' ? ' data-hl-query-mirror' : '' ?>>
          <?php endif; ?>
        <?php endforeach; ?>

        <div class="se-bar__row">
          <?php foreach ($pillFacets as $param => $pill): ?>
            <?php
              $selected = $selectedFacets[$param];
              $selectedCount = count($selected);
            ?>
            <details class="se-pill<?= $selectedCount > 0 ? ' is-active' : '' ?>" data-se-pill data-se-param="<?= h($param) ?>">
              <summary class="se-pill__summary">
                <span class="material-symbols-outlined se-pill__icon" aria-hidden="true"><?= h($pill['icon']) ?></span>
                <span class="se-pill__label"><?= h($pill['label']) ?></span>
                <?php if ($selectedCount > 0): ?><span class="se-pill__count"><?= $selectedCount ?></span><?php endif; ?>
                <span class="material-symbols-outlined se-pill__chev" aria-hidden="true">expand_more</span>
              </summary>
              <div class="se-pop" role="group" aria-label="<?= h($pill['label']) ?>">
                <div class="se-pop__head">
                  <strong><?= h($pill['label']) ?></strong>
                  <button type="button" class="se-pop__close" data-se-close aria-label="إغلاق">
                    <span class="material-symbols-outlined" aria-hidden="true">close</span>
                  </button>
                </div>
                <?php if (count($pill['options']) > 8): ?>
                  <input type="search" class="se-pop__find" placeholder="<?= h($pill['label']) ?>" autocomplete="off" data-se-find>
                <?php endif; ?>
                <div class="se-pop__list">
                  <?php foreach ($pill['options'] as $value => $count): ?>
                    <?php $checked = in_array((string) $value, $selected, true); ?>
                    <label class="se-opt<?= $checked ? ' is-checked' : '' ?>" data-se-opt="<?= h((string) $value) ?>">
                      <input type="checkbox" name="<?= h($param) ?>[]" value="<?= h((string) $value) ?>"<?= $checked ? ' checked' : '' ?>>
                      <span class="se-opt__box" aria-hidden="true"></span>
                      <span class="se-opt__text"><?= h((string) $value) ?></span>
                    </label>
                  <?php endforeach; ?>
                </div>
                <div class="se-pop__foot">
                  <button type="submit" class="se-btn se-btn--primary" data-se-apply>عرض النتائج</button>
                  <?php if ($selectedCount > 0): ?>
                    <a href="<?= h($urlWithout($param)) ?>" class="se-btn se-btn--ghost">مسح</a>
                  <?php endif; ?>
                </div>
              </div>
            </details>
          <?php endforeach; ?>

          <input type="hidden" name="isAvailable" value="">
          <label class="se-toggle<?= $availabilityValue === '1' ? ' is-on' : '' ?>">
            <input type="checkbox" name="isAvailable" value="1"<?= $availabilityValue === '1' ? ' checked' : '' ?> data-se-autosubmit>
            <span class="se-toggle__track" aria-hidden="true"><span class="se-toggle__thumb"></span></span>
            <span>المتوفر فقط</span>
          </label>

          <label class="se-sort">
            <span class="material-symbols-outlined" aria-hidden="true">image</span>
            <span class="sr-only">الصورة</span>
            <select name="hasImage" data-se-autosubmit>
              <option value="1"<?= $hasImageValue === '1' ? ' selected' : '' ?>>يحوي صورة</option>
              <option value=""<?= $hasImageValue === '' ? ' selected' : '' ?>>كل الصور</option>
              <option value="0"<?= $hasImageValue === '0' ? ' selected' : '' ?>>بلا صورة</option>
            </select>
          </label>

          <label class="se-sort">
            <span class="material-symbols-outlined" aria-hidden="true">swap_vert</span>
            <span class="sr-only">ترتيب</span>
            <select name="sort" data-se-autosubmit>
              <option value="number:asc"<?= $activeSort === 'number:asc' ? ' selected' : '' ?>>رقم المادة</option>
              <option value="materialType:asc"<?= $activeSort === 'materialType:asc' ? ' selected' : '' ?>>النوع</option>
              <option value="manufacturer:asc"<?= $activeSort === 'manufacturer:asc' ? ' selected' : '' ?>>الشركة</option>
              <option value="unitSalePriceSyp:asc"<?= $activeSort === 'unitSalePriceSyp:asc' ? ' selected' : '' ?>>السعر من الأقل ل.س</option>
              <option value="unitSalePriceSyp:desc"<?= $activeSort === 'unitSalePriceSyp:desc' ? ' selected' : '' ?>>السعر من الأعلى ل.س</option>
            </select>
          </label>
        </div>
        <noscript><button type="submit" class="se-btn se-btn--primary">عرض النتائج</button></noscript>
      </form>
    <?php endif; ?>

    <p class="store-syp-disclaimer" data-store-syp-disclaimer role="note"<?= $storePriceCurrency !== PricePreference::SYP ? ' hidden' : '' ?>>
      <span class="material-symbols-outlined" aria-hidden="true">info</span>
      الأسعار بالليرة السورية تقريبية وقد تتغيّر حسب سعر الصرف وقت إتمام الطلب.
    </p>

    <?php if (!empty($catalog['apiError']) && $products !== []): ?>
      <p class="se-notice se-notice--warn"><?= h((string) $catalog['apiError']) ?></p>
    <?php endif; ?>

    <div class="se-results-head">
      <p class="se-results-count">
        <?php if ($totalCount > 0 && $products !== []): ?>
          <strong><?= $totalCount ?></strong> مادة
        <?php endif; ?>
      </p>
      <?php if ($chips !== []): ?>
        <div class="se-chips" aria-label="الاختيارات">
          <?php foreach ($chips as $chip): ?>
            <a href="<?= h($chip['url']) ?>" class="se-chip" data-se-chip="<?= h($chip['param']) ?>"<?= $chip['value'] !== null ? ' data-se-chip-value="' . h($chip['value']) . '"' : '' ?>>
              <?php if ($chip['icon'] !== null): ?>
                <span class="material-symbols-outlined se-chip__icon" aria-hidden="true"><?= h($chip['icon']) ?></span>
              <?php endif; ?>
              <span><?= h($chip['text']) ?></span>
              <span class="material-symbols-outlined se-chip__x" aria-hidden="true">close</span>
            </a>
          <?php endforeach; ?>
          <?php if (count($chips) > 1): ?>
            <a href="<?= h(store_url(['isAvailable' => '', 'hasImage' => ''])) ?>" class="se-chip se-chip--clear">مسح الكل</a>
          <?php endif; ?>
        </div>
      <?php endif; ?>
      <div class="se-results-actions">
        <div class="se-density" role="group" aria-label="طريقة العرض" data-se-density>
          <button type="button" data-se-density-set="1" aria-label="صورة كبيرة"><span class="material-symbols-outlined" aria-hidden="true">view_agenda</span></button>
          <button type="button" data-se-density-set="2" aria-label="صورتان"><span class="material-symbols-outlined" aria-hidden="true">grid_view</span></button>
        </div>
      </div>
    </div>

    <?php if ($products === [] && !empty($catalog['apiError'])): ?>
      <div class="store-empty-state store-empty-state--maintenance" role="status">
        <span class="material-symbols-outlined store-empty-state__icon" aria-hidden="true">cloud_off</span>
        <strong class="store-empty-state__title">عطل مؤقت</strong>
        <p class="store-empty-state__text"><?= h((string) $catalog['apiError']) ?></p>
      </div>
    <?php elseif ($products === []): ?>
      <div class="se-empty" role="status">
        <span class="material-symbols-outlined se-empty__icon" aria-hidden="true">search_off</span>
        <strong class="se-empty__title">لا توجد مواد مطابقة</strong>
        <a href="<?= h(store_url(['isAvailable' => '', 'hasImage' => ''])) ?>" class="se-btn se-btn--primary">مسح الفلاتر</a>
      </div>
    <?php else: ?>
      <div class="store-product-grid se-grid">
        <?php foreach ($products as $item): ?>
          <?php if (!is_array($item)) continue; ?>
          <?php
            $guid = (string) ($item['materialGuid'] ?? '');
            $unavailable = empty($item['isAvailable']);
            $qtyInCart = (float) ($cartQty[$guid] ?? 0);
            $preview = product_preview_payload($item, $displayOptions, $qtyInCart);
            $previewJson = json_encode($preview, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            $imageUrl = (string) ($item['imageUrl'] ?? '');
            $packaging = max(1.0, (float) ($item['packaging'] ?? 1));
            $primaryUnit = (string) ($item['primaryUnit'] ?? 'قطعة');
            $packageUnit = (string) ($item['packageUnit'] ?? 'طرد');
            $unitSp = (float) ($item['unitSalePriceSyp'] ?? 0);
            $unitUsd = (float) ($item['unitSalePriceUsd'] ?? 0);
            $packSp = (float) ($item['packageSalePriceSyp'] ?? 0);
            $packUsd = (float) ($item['packageSalePriceUsd'] ?? 0);
            $stock = packages_available_display($item);
          ?>
          <article
            class="store-product-card<?= $unavailable ? ' store-product-card--soon' : '' ?>"
            data-store-preview-card
            data-preview-guid="<?= h($guid) ?>"
            data-preview="<?= h((string) $previewJson) ?>"
          >
            <?php if ($unavailable): ?>
              <p class="store-soon-band"><span class="material-symbols-outlined" aria-hidden="true">block</span>غير متوفر</p>
            <?php endif; ?>
            <button type="button" class="store-product-card__media store-product-card__media--preview" data-store-product-preview title="معاينة الصورة والأسعار">
              <?php if (!$unavailable && (string) ($item['materialType'] ?? '') !== ''): ?>
                <span class="store-product-card__chip"><?= h((string) $item['materialType']) ?></span>
              <?php endif; ?>
              <?php if ((string) ($item['materialCode'] ?? '') !== ''): ?>
                <span class="store-product-card__code-badge" dir="ltr"><?= h((string) $item['materialCode']) ?></span>
              <?php endif; ?>
              <span class="store-product-card__zoom-hint material-symbols-outlined" aria-hidden="true">zoom_in</span>
              <div class="material-image-frame material-image-frame--card<?= $imageUrl === '' ? ' material-image-frame--empty' : '' ?>">
                <div class="material-image-frame__photo">
                  <?php if ($imageUrl !== ''): ?>
                    <img src="<?= h($imageUrl) ?>" alt="<?= h((string) ($item['name'] ?? '')) ?>" loading="lazy" decoding="async" class="material-image-frame__img" fetchpriority="low">
                  <?php else: ?>
                    <div class="material-image-frame__empty" role="img" aria-label="بلا صورة">
                      <span class="material-symbols-outlined material-image-frame__empty-icon" aria-hidden="true">hide_image</span>
                      <span class="material-image-frame__empty-label">بلا صورة</span>
                    </div>
                  <?php endif; ?>
                </div>
              </div>
            </button>
            <div class="store-product-card__body">
              <h3 class="store-product-card__title"><?= h((string) ($item['name'] ?? '-')) ?></h3>
              <?php if ((string) ($item['manufacturer'] ?? '') !== ''): ?>
                <div class="store-product-card__brand"><?= h((string) $item['manufacturer']) ?></div>
              <?php endif; ?>
              <div class="store-product-card__pack">تعبئة <span class="store-num" dir="ltr"><?= h(format_packaging($packaging)) ?></span> <?= h($primaryUnit) ?> / <?= h($packageUnit) ?></div>
              <div class="store-product-card__price">
                <div class="offer-price-block" data-store-price-block>
                  <?php if ($unitSp > 0 || $packSp > 0): ?>
                    <div class="store-price-currency store-price-currency--syp">
                      <?php if ($unitSp > 0): ?>
                        <div class="offer-price-block__row offer-price-block__row--main">
                          <span class="offer-price-block__label">سعر <?= h($primaryUnit) ?></span>
                          <div class="offer-price-block__values">
                            <span class="offer-price-block__amount offer-price-block__amount--syp"><span class="store-num" dir="ltr"><?= h(format_money($unitSp)) ?></span> <small>ل.س</small></span>
                          </div>
                        </div>
                      <?php endif; ?>
                      <?php if ($packSp > 0): ?>
                        <div class="offer-price-block__row">
                          <span class="offer-price-block__label">سعر <?= h($packageUnit) ?></span>
                          <div class="offer-price-block__values">
                            <span class="offer-price-block__amount offer-price-block__amount--pack offer-price-block__amount--syp"><span class="store-num" dir="ltr"><?= h(format_money($packSp)) ?></span> <small>ل.س</small></span>
                          </div>
                        </div>
                      <?php endif; ?>
                    </div>
                  <?php endif; ?>
                  <?php if ($unitUsd > 0 || $packUsd > 0): ?>
                    <div class="store-price-currency store-price-currency--usd">
                      <?php if ($unitUsd > 0): ?>
                        <div class="offer-price-block__row offer-price-block__row--main">
                          <span class="offer-price-block__label">سعر <?= h($primaryUnit) ?></span>
                          <div class="offer-price-block__values">
                            <span class="offer-price-block__amount"><span class="store-num" dir="ltr"><?= h(format_money($unitUsd)) ?></span> <small>$</small></span>
                          </div>
                        </div>
                      <?php endif; ?>
                      <?php if ($packUsd > 0): ?>
                        <div class="offer-price-block__row">
                          <span class="offer-price-block__label">سعر <?= h($packageUnit) ?></span>
                          <div class="offer-price-block__values">
                            <span class="offer-price-block__amount offer-price-block__amount--pack"><span class="store-num" dir="ltr"><?= h(format_money($packUsd)) ?></span> <small>$</small></span>
                          </div>
                        </div>
                      <?php endif; ?>
                    </div>
                  <?php endif; ?>
                </div>
              </div>
              <?php if (!$unavailable && $stock > 0): ?>
                <div class="store-product-card__stock">
                  <span class="material-symbols-outlined text-sm" aria-hidden="true">inventory</span>
                  <span class="store-num" dir="ltr"><?= h(format_packages_display($stock)) ?></span> <?= h($packageUnit) ?>
                </div>
              <?php endif; ?>
            </div>
            <?php if (!$unavailable): ?>
              <div class="store-product-card__footer">
                <form method="post" class="store-add-cart<?= $qtyInCart > 0 ? ' store-add-cart--in-cart' : '' ?>" action="#" data-store-add-cart="1" data-no-page-loading="1" data-cart-mode="<?= $qtyInCart > 0 ? 'in-cart' : 'add' ?>" data-material-guid="<?= h($guid) ?>" data-cart-qty="<?= h((string) $qtyInCart) ?>" data-qty-step="1" data-package-unit="<?= h($packageUnit) ?>" data-primary-unit="<?= h($primaryUnit) ?>">
                  <input type="hidden" name="action" value="add_to_cart">
                  <input type="hidden" name="material_guid" value="<?= h($guid) ?>">
                  <input type="hidden" name="material_code" value="<?= h((string) ($item['materialCode'] ?? '')) ?>">
                  <input type="hidden" name="material_name_ar" value="<?= h((string) ($item['name'] ?? 'مادة')) ?>">
                  <input type="hidden" name="primary_unit" value="<?= h($primaryUnit) ?>">
                  <input type="hidden" name="package_unit" value="<?= h($packageUnit) ?>">
                  <input type="hidden" name="packaging" value="<?= h((string) $packaging) ?>">
                  <input type="hidden" name="unit_sale_price_sp" value="<?= h((string) $unitSp) ?>">
                  <input type="hidden" name="unit_sale_price_usd" value="<?= h((string) $unitUsd) ?>">
                  <?php if ($imageUrl !== ''): ?><input type="hidden" name="image_url" value="<?= h($imageUrl) ?>"><?php endif; ?>

                  <div class="store-add-cart__in-cart"<?= $qtyInCart > 0 ? '' : ' hidden' ?>>
                    <div class="store-cart-panel store-cart-panel--in-cart">
                      <div class="store-cart-panel__badge">
                        <span class="material-symbols-outlined" aria-hidden="true">shopping_cart</span>
                        <span>في السلة</span>
                      </div>
                      <div class="store-cart-panel__controls">
                        <div class="store-qty-stepper store-qty-stepper--card" data-cart-qty-adjust>
                          <button type="button" data-cart-bump="-1" aria-label="إنقاص">−</button>
                          <div class="store-qty-stepper__value" dir="ltr">
                            <output class="store-num" data-cart-qty-display><?= h(format_packages_display($qtyInCart)) ?></output>
                            <span class="store-qty-stepper__unit"><?= h($packageUnit) ?></span>
                          </div>
                          <button type="button" data-cart-bump="1" aria-label="زيادة">+</button>
                        </div>
                      </div>
                    </div>
                  </div>

                  <div class="store-add-cart__add"<?= $qtyInCart > 0 ? ' hidden' : '' ?>>
                    <div class="store-cart-panel store-cart-panel--add">
                      <div class="store-cart-panel__controls">
                        <div class="store-qty-stepper store-qty-stepper--card">
                          <button type="button" data-qty-minus aria-label="إنقاص">−</button>
                          <div class="store-qty-stepper__value" dir="ltr">
                            <input type="number" name="quantity" class="store-num" min="1" step="1" value="1">
                            <span class="store-qty-stepper__unit"><?= h($packageUnit) ?></span>
                          </div>
                          <button type="button" data-qty-plus aria-label="زيادة">+</button>
                        </div>
                      </div>
                      <button type="submit" class="store-add-cart__submit">
                        <span class="material-symbols-outlined text-[20px]" aria-hidden="true">add_shopping_cart</span>
                        إضافة
                      </button>
                    </div>
                  </div>
                </form>
              </div>
            <?php endif; ?>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php if ($totalPages > 1): ?>
      <nav class="catalog-pagination" aria-label="صفحات">
        <?php if ($page > 1): ?><a class="store-btn store-btn--ghost" href="<?= h($buildStoreUrl($page - 1)) ?>">السابق</a><?php endif; ?>
        <span class="catalog-pagination__status"><?= $page ?> / <?= $totalPages ?></span>
        <?php if ($page < $totalPages): ?><a class="store-btn store-btn--ghost" href="<?= h($buildStoreUrl($page + 1)) ?>">التالي</a><?php endif; ?>
      </nav>
    <?php endif; ?>
  </div>
</div>
<?php
  $dockCartPackages = CartService::state()['cart_package_count'] ?? 0;
?>
<nav class="lab-dock" aria-label="التنقل">
  <div class="lab-dock__inner">
    <a href="store.php" class="lab-dock__item is-active">
      <span class="material-symbols-outlined" aria-hidden="true">storefront</span>
      <span>المتجر</span>
    </a>
    <button type="button" class="lab-dock__item" data-store-cart-open aria-haspopup="dialog" aria-controls="store-cart-drawer" aria-expanded="false">
      <span class="lab-dock__icon">
        <span class="material-symbols-outlined" aria-hidden="true">shopping_cart</span>
        <span
          data-store-cart-badge
          class="lab-dock__badge<?= ((float) $dockCartPackages) <= 0 ? ' hidden' : '' ?>"
          title="<?= ((float) $dockCartPackages) > 0 ? h(format_packages_display((float) $dockCartPackages) . ' طرد') : '' ?>"
        ><span data-store-cart-badge-packages><?= ((float) $dockCartPackages) > 0 ? h(format_packages_display((float) $dockCartPackages)) : '0' ?></span></span>
      </span>
      <span>السلة</span>
    </button>
  </div>
</nav>
