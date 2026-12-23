<?php

declare(strict_types=1);

/** @var string $self */
/** @var string $siteName */
/** @var string $pageTitle */
/** @var string $logoUrl */
/** @var int $displaySec */
/** @var int $errorSec */
/** @var int $promoInterval */
/** @var bool $promoShowPrice */
/** @var bool $slideshowEnabled */
/** @var bool $showProductImage */
/** @var string $catalogUrl */
/** @var string $settingsUrl */
/** @var string $branchName */
/** @var string $priceDisplay */
/** @var string $endpointBase */
$catalogUrl = $catalogUrl ?? 'store.php';
$settingsUrl = $settingsUrl ?? 'price-checker-settings.php';
$showProductImage = $showProductImage ?? true;
$branchName = $branchName ?? '';
$priceDisplay = in_array(($priceDisplay ?? 'both'), ['syp', 'usd', 'both'], true) ? $priceDisplay : 'both';
$endpointBase = $endpointBase ?? ($self . '?');
$showSyp = $priceDisplay !== 'usd';
$showUsd = $priceDisplay !== 'syp';
$fonts = \LightPortal\PriceCheckerFonts::normalize($fonts ?? []);
$fontCss = \LightPortal\PriceCheckerFonts::css($fonts);
$fontStylesheet = \LightPortal\PriceCheckerFonts::stylesheetUrl($fonts);
?>
<!DOCTYPE html>
<html dir="rtl" lang="ar">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, user-scalable=no" />
  <meta name="theme-color" content="#D81921" />
  <title><?= h($pageTitle) ?> — <?= h($siteName) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet" />
  <script src="https://cdn.tailwindcss.com"></script>
  <script>
    tailwind.config = {
      theme: {
        extend: {
          fontFamily: { manrope: ['Manrope', 'sans-serif'] },
          colors: {
            primary: '#D81921', tertiary: '#005990',
            surface: '#f9f9fb', 'on-surface': '#1a1c1d',
            'on-surface-variant': '#5d3f3c',
            'surface-container': '#edeef0', 'surface-variant': '#e2e2e4',
          }
        }
      }
    };
  </script>
  <link rel="stylesheet" href="css/price-checker.css" />
  <?php if ($fontStylesheet !== ''): ?>
    <link rel="stylesheet" href="<?= h($fontStylesheet) ?>" />
  <?php endif; ?>
  <?php if ($fontCss !== ''): ?>
    <style id="pc-font-overrides"><?= $fontCss ?></style>
  <?php endif; ?>
</head>
<body class="text-on-surface bg-surface">

  <div id="loading-overlay" class="loading-overlay is-hidden"><div class="spinner"></div></div>

  <section id="state-standby" class="state-screen">
    <div id="ss-screensaver"<?= $slideshowEnabled ? '' : ' class="no-promo"' ?>>
      <div class="ss-idle-pattern" aria-hidden="true"></div>
      <div id="ss-bg-a" class="ss-bg" aria-hidden="true"></div>
      <div id="ss-bg-b" class="ss-bg" aria-hidden="true"></div>
      <div class="ss-veil" aria-hidden="true"></div>

      <header class="ss-header">
        <div>
          <?php if ($logoUrl !== ''): ?>
            <img src="<?= h($logoUrl) ?>" alt="<?= h($siteName) ?>" class="logo-img w-auto object-contain" decoding="async" fetchpriority="high" onerror="this.style.display='none';this.nextElementSibling?.classList.remove('hidden');" />
            <span class="logo-text hidden"><?= h($siteName) ?></span>
          <?php else: ?>
            <span class="logo-text"><?= h($siteName) ?></span>
          <?php endif; ?>
          <?php if ($branchName !== ''): ?>
            <p class="lp-pc-branch-name"><?= h($branchName) ?></p>
          <?php endif; ?>
          <div class="lp-pc-header-links">
            <a href="<?= h($catalogUrl) ?>" class="lp-pc-catalog-link" title="كتالوج المعرض">الكتالوج</a>
            <a href="<?= h($settingsUrl) ?>" class="lp-pc-settings-btn" title="الإعدادات">
              <span aria-hidden="true">⚙</span> إعدادات
            </a>
          </div>
        </div>
        <div id="clock" class="ss-clock tabular-nums"></div>
      </header>

      <main class="ss-stage">
        <div class="ss-idle-logo">
          <?php if ($logoUrl !== ''): ?>
            <img src="<?= h($logoUrl) ?>" alt="<?= h($siteName) ?>" class="logo-img w-auto object-contain drop-shadow-lg" decoding="async" onerror="this.style.display='none'" />
          <?php endif; ?>
          <p class="mt-4 text-lg md:text-xl font-bold text-on-surface-variant"><?= h($siteName) ?></p>
        </div>

        <?php if ($slideshowEnabled): ?>
        <article id="promo-card" aria-live="polite">
          <div id="promo-card-header">
            <h2 class="font-extrabold text-primary">عرض مميز</h2>
            <span id="promo-counter" class="font-bold text-zinc-400 bg-zinc-100 rounded-full tabular-nums">—</span>
          </div>
          <div id="promo-image-wrap">
            <span id="promo-badge-live" class="bg-primary text-white font-extrabold rounded-full shadow">متوفر</span>
            <img id="promo-image" src="" alt="" class="is-loading" loading="lazy" />
          </div>
          <div id="promo-body">
            <p id="promo-manufacturer" class="font-bold text-tertiary uppercase tracking-wider truncate"></p>
            <p id="promo-name" class="font-extrabold text-zinc-900 leading-snug line-clamp-2"></p>
            <div class="flex gap-2">
              <div id="promo-price-sp-box" class="hidden flex-1 bg-primary/10 border border-primary/15 text-center">
                <p id="promo-price-sp-label" class="text-primary font-bold">ل.س</p>
                <p id="promo-price-sp" class="font-extrabold text-primary tabular-nums leading-none"></p>
              </div>
              <div id="promo-price-usd-box" class="hidden flex-1 bg-tertiary/10 border border-tertiary/15 text-center">
                <p id="promo-price-usd-label" class="text-tertiary font-bold">USD</p>
                <p id="promo-price-usd" class="font-extrabold text-tertiary tabular-nums leading-none"></p>
              </div>
            </div>
          </div>
          <div id="promo-card-footer">
            <div id="promo-dots" class="flex items-center justify-center gap-1.5 min-h-[8px]"></div>
          </div>
        </article>
        <?php endif; ?>
      </main>

      <footer class="ss-scan-bar" aria-label="تعليمات المسح">
        <div class="ss-scan-inner">
          <div class="ss-scan-icon" aria-hidden="true">
            <svg class="w-6 h-6 text-white" viewBox="0 0 64 64" fill="none">
              <rect x="10" y="10" width="44" height="44" rx="6" stroke="currentColor" stroke-width="3" opacity=".9"/>
              <path d="M18 24V18H24M40 18H46V24M46 40V46H40M24 46H18V40" stroke="currentColor" stroke-width="3" stroke-linecap="round"/>
              <rect x="22" y="27" width="2" height="10" fill="currentColor"/>
              <rect x="30" y="24" width="3" height="16" fill="currentColor"/>
              <rect x="39" y="26" width="2" height="12" fill="currentColor"/>
            </svg>
          </div>
          <div class="ss-scan-text text-right">
            <h2>امسح الباركود لمعرفة السعر</h2>
            <p>ضع المنتج أمام الماسح الضوئي — النظام جاهز</p>
          </div>
          <button type="button" id="open-search-btn" class="pc-search-open-btn" title="بحث بالاسم أو الرقم">
            بحث
          </button>
        </div>
        <form id="barcode-form" class="pc-barcode-form" autocomplete="off" aria-label="إدخال الباركود يدوياً">
          <label class="pc-barcode-form__label" for="barcode-input">أو اكتب الباركود</label>
          <input
            id="barcode-input"
            name="barcode"
            type="text"
            class="pc-barcode-form__input"
            inputmode="numeric"
            autocomplete="off"
            autocorrect="off"
            spellcheck="false"
            enterkeyhint="search"
            placeholder="رقم الباركود"
          />
          <button type="submit" class="pc-barcode-form__btn">عرض السعر</button>
        </form>
      </footer>

      <?php if ($slideshowEnabled): ?>
      <div id="ss-progress-wrap"><div id="promo-progress"></div></div>
      <?php endif; ?>
    </div>

    <div id="scan-preview" class="text-xs md:text-sm font-mono border px-4 py-2 rounded-full opacity-0 transition-all shadow-lg">...</div>
  </section>

  <section id="state-error" class="state-screen hidden-state is-hidden bg-slate-50 h-screen max-h-screen overflow-hidden">
    <main class="h-full flex items-center justify-center diagonal-stripes relative">
      <div class="text-center px-6 max-w-lg">
        <div class="w-44 h-44 mx-auto mb-8 bg-white border border-red-100 rounded-full flex items-center justify-center shadow-xl">
          <svg class="w-20 h-20 text-red-600" viewBox="0 0 24 24" fill="none">
            <rect x="10.5" y="3" width="3" height="18" rx="1.5" transform="rotate(45 12 12)" fill="currentColor"/>
            <rect x="10.5" y="3" width="3" height="18" rx="1.5" transform="rotate(-45 12 12)" fill="currentColor"/>
          </svg>
        </div>
        <h1 id="error-title" class="text-3xl font-extrabold text-red-600">الباركود خاطئ</h1>
        <p id="error-message" class="mt-3 text-slate-500 text-lg">يرجى المحاولة مرة أخرى</p>
        <p id="error-barcode" class="mt-4 font-mono text-sm text-slate-400 bg-white/70 inline-block px-4 py-1.5 rounded-full border"></p>
        <div class="mt-12 w-56 h-1 bg-slate-200 rounded-full overflow-hidden mx-auto">
          <div class="h-full bg-red-600 w-full animate-progress"></div>
        </div>
      </div>
    </main>
  </section>

  <section id="state-product" class="state-screen hidden-state is-hidden bg-surface h-screen max-h-screen flex flex-col overflow-hidden">
    <header id="product-header" class="pc-product-header bg-white border-b-4 border-primary/10 flex flex-row-reverse justify-between items-center px-6 md:px-10 h-24 md:h-28 relative shadow-md shrink-0">
      <div class="shrink-0 bg-white p-1.5 rounded-xl border shadow-sm">
        <?php if ($logoUrl !== ''): ?>
          <img src="<?= h($logoUrl) ?>" alt="<?= h($siteName) ?>" class="h-14 w-auto max-w-[120px] object-contain" decoding="async" onerror="this.style.display='none'" />
        <?php endif; ?>
      </div>
      <div class="flex flex-col items-start gap-0.5 flex-1 overflow-hidden ml-4 min-w-0">
        <h1 id="product-badge-name" class="pc-product-name text-zinc-900 font-extrabold leading-tight break-words line-clamp-2 w-full">اسم المنتج</h1>
        <p id="product-barcode" class="pc-product-barcode font-mono text-zinc-400 truncate w-full"></p>
      </div>
      <div class="absolute bottom-0 left-0 w-full h-1.5 bg-zinc-100">
        <div id="product-progress-bar" class="h-full bg-primary" style="width:100%"></div>
      </div>
    </header>
    <div id="product-offer-strip" class="pc-offer-strip-compact hidden" aria-live="polite">
      <span id="product-offer-discount" class="pc-offer-strip-compact__pct hidden">-0%</span>
      <div class="pc-offer-strip-compact__text">
        <strong id="product-offer-badge">عرض خاص</strong>
        <span id="product-offer-title" class="pc-offer-strip-compact__title"></span>
      </div>
    </div>
    <main id="product-main" class="pc-product-main flex-1 p-4 md:p-8 flex flex-col gap-4 md:gap-6 overflow-hidden bg-[#f0f2f5] min-h-0">
      <div id="product-result-layout" class="pc-result-layout<?= $showProductImage ? '' : ' pc-result-layout--no-image' ?>">
        <div id="product-image-panel" class="pc-product-image-panel<?= $showProductImage ? '' : ' hidden' ?>">
          <div class="pc-product-image-frame">
            <img id="product-image" src="" alt="" class="pc-product-image is-empty" decoding="async" />
            <div id="product-image-empty" class="pc-product-image-empty">لا توجد صورة</div>
          </div>
        </div>
        <div id="product-prices-normal" class="pc-prices-normal<?= $priceDisplay === 'both' ? '' : ' pc-prices-normal--single' ?>">
        <div id="price-card-sp" class="pc-price-card pc-price-card--syp<?= $showSyp ? '' : ' hidden' ?>"<?= $showSyp ? '' : ' hidden' ?>>
          <div class="pc-price-card__body pc-price-card__body--syp">
            <span class="pc-price-card__currency pc-price-card__currency--syp">SYP</span>
            <div class="pc-price-stack">
              <p class="pc-price-stack__label">سعر القطعة</p>
              <p id="price-sp-unit-old" class="pc-price-stack__old hidden"></p>
              <div id="price-sp-unit" class="pc-price-stack__value text-primary">0</div>
            </div>
          </div>
          <div class="pc-price-card__footer">
            <span class="pc-price-card__footer-label">سعر الطرد</span>
            <p id="price-sp-box-old" class="pc-price-stack__old pc-price-stack__old--dark hidden"></p>
            <div id="price-sp-box" class="pc-price-stack__value pc-price-stack__value--footer text-white">0</div>
          </div>
        </div>
        <div id="price-card-usd" class="pc-price-card pc-price-card--usd<?= $showUsd ? '' : ' hidden' ?>"<?= $showUsd ? '' : ' hidden' ?>>
          <div class="pc-price-card__body pc-price-card__body--usd">
            <span class="pc-price-card__currency pc-price-card__currency--usd">USD</span>
            <div class="pc-price-stack">
              <p class="pc-price-stack__label">سعر القطعة</p>
              <p id="price-usd-unit-old" class="pc-price-stack__old hidden"></p>
              <div id="price-usd-unit" class="pc-price-stack__value text-tertiary">$0.00</div>
            </div>
          </div>
          <div class="pc-price-card__footer">
            <span class="pc-price-card__footer-label">سعر الطرد</span>
            <p id="price-usd-box-old" class="pc-price-stack__old pc-price-stack__old--dark hidden"></p>
            <div id="price-usd-box" class="pc-price-stack__value pc-price-stack__value--footer text-white">$0.00</div>
          </div>
        </div>
      </div>
      </div>

      <div id="product-meta-row" class="pc-meta-row">
        <div class="pc-meta-card">
          <div><p class="pc-meta-card__label">تعبئة الطرد</p><p id="pcs-per-box" class="pc-meta-card__value">0</p></div>
        </div>
        <div id="product-stock-card" class="pc-meta-card pc-meta-card--stock" hidden>
          <div><p class="pc-meta-card__label">المخزون</p><p id="available-qty" class="pc-meta-card__value">0</p></div>
        </div>
        <button type="button" id="product-info-btn" class="pc-info-btn" hidden>
          <span class="pc-info-btn__icon" aria-hidden="true">ℹ</span>
          <span>معلومات المستودعات</span>
        </button>
      </div>
    </main>
  </section>

  <div id="warehouse-modal" class="pc-modal is-hidden" hidden aria-hidden="true">
    <div class="pc-modal__backdrop" data-close-warehouse-modal></div>
    <div class="pc-modal__panel" role="dialog" aria-modal="true" aria-labelledby="warehouse-modal-title">
      <header class="pc-modal__head">
        <h2 id="warehouse-modal-title">كميات المستودعات</h2>
        <button type="button" class="pc-modal__close" data-close-warehouse-modal aria-label="إغلاق">×</button>
      </header>
      <p id="warehouse-modal-subtitle" class="pc-modal__sub"></p>
      <div id="warehouse-modal-body" class="pc-modal__body">
        <p class="pc-modal__loading">جاري التحميل…</p>
      </div>
    </div>
  </div>

  <div id="search-panel" class="pc-search-panel is-hidden" hidden aria-hidden="true">
    <div class="pc-search-panel__inner">
      <header class="pc-search-panel__head">
        <h2>بحث بالاسم أو الرقم</h2>
        <button type="button" id="close-search-btn" class="pc-modal__close" aria-label="إغلاق">×</button>
      </header>
      <div class="pc-search-panel__field">
        <input id="search-input" type="text" inputmode="none" autocomplete="off" spellcheck="false" placeholder="اسم المادة أو رقمها أو الباركود" />
        <button type="button" id="search-go-btn" class="pc-search-go">بحث</button>
      </div>
      <div id="search-results" class="pc-search-results" aria-live="polite"></div>
      <div id="osk" class="pc-osk" aria-label="لوحة مفاتيح الشاشة"></div>
    </div>
  </div>

  <script>
    window.PRICE_CHECKER = {
      apiUrl: <?= json_encode($endpointBase . '&action=lookup&barcode=', JSON_UNESCAPED_UNICODE) ?>,
      warmupUrl: <?= json_encode($endpointBase . '&action=warmup', JSON_UNESCAPED_UNICODE) ?>,
      promoUrl: <?= json_encode($endpointBase . '&action=slideshow', JSON_UNESCAPED_UNICODE) ?>,
      storeQtyUrl: <?= json_encode($endpointBase . '&action=store-quantities&guid=', JSON_UNESCAPED_UNICODE) ?>,
      searchUrl: <?= json_encode($endpointBase . '&action=search&q=', JSON_UNESCAPED_UNICODE) ?>,
      lookupGuidUrl: <?= json_encode($endpointBase . '&action=lookup-guid&guid=', JSON_UNESCAPED_UNICODE) ?>,
      displaySeconds: <?= (int) $displaySec ?>,
      errorSeconds: <?= (int) $errorSec ?>,
      promoInterval: <?= (int) $promoInterval ?>,
      promoShowPrice: <?= $promoShowPrice ? 'true' : 'false' ?>,
      slideshowEnabled: <?= $slideshowEnabled ? 'true' : 'false' ?>,
      showProductImage: <?= $showProductImage ? 'true' : 'false' ?>,
      priceDisplay: <?= json_encode($priceDisplay, JSON_UNESCAPED_UNICODE) ?>
    };
  </script>
  <script src="assets/price-checker.js" defer></script>
</body>
</html>
