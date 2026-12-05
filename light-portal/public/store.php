<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';
require dirname(__DIR__) . '/views/helpers.php';

use LightPortal\CartService;
use LightPortal\CatalogService;
use LightPortal\PricePreference;
use LightPortal\StatusService;

CartService::boot();

$appName = (string) light_config('app_name', 'جاويش — كتالوج المعرض');
$storePriceCurrency = PricePreference::current();
$status = StatusService::snapshot();

$query = $_GET;
// Normalise duplicate isAvailable from hidden+checkbox into a single scalar.
if (isset($query['isAvailable']) && is_array($query['isAvailable'])) {
    $vals = array_values(array_filter(array_map('strval', $query['isAvailable']), static fn (string $v): bool => $v !== ''));
    $query['isAvailable'] = $vals[0] ?? '';
}

try {
    $catalog = CatalogService::catalogFromRequest($query);
} catch (Throwable $e) {
    $catalog = CatalogService::catalogFromRequest(['page' => 1, 'isAvailable' => '1', 'hasImage' => '1']);
    $catalog['apiError'] = $e->getMessage();
    $catalog['ok'] = false;
}

$displayOptions = is_array($catalog['display'] ?? null) ? $catalog['display'] : [
    'show_price' => true,
    'show_quantity' => true,
    'allow_cart' => true,
    'allow_order' => false,
    'show_images' => true,
];
$displayOptions['price_mode'] = $storePriceCurrency;
$displayOptions['allow_order'] = false;

$cartBootstrap = CartService::state();
$storeAllowCart = true;
$storeCartCount = (int) ($cartBootstrap['cart_count'] ?? 0);
$storeCartPackageCount = (float) ($cartBootstrap['cart_package_count'] ?? 0);
$customer = null;

ob_start();
require dirname(__DIR__) . '/views/store-easy.php';
$content = ob_get_clean();
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#d81921">
  <title><?= h($appName) ?></title>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,500,0,0">
  <link rel="stylesheet" href="css/site-app.min.css">
  <link rel="stylesheet" href="css/site-header.css">
  <link rel="stylesheet" href="css/material-image-frame.css">
  <link rel="stylesheet" href="css/home-lab.css">
  <link rel="stylesheet" href="css/store-lab.css">
  <link rel="stylesheet" href="css/store-easy.css">
  <link rel="stylesheet" href="css/lab-access.css">
  <link rel="stylesheet" href="css/hn-search.css">
  <link rel="stylesheet" href="css/store-ui.css">
  <link rel="stylesheet" href="css/store-cart.css">
  <link rel="stylesheet" href="assets/shell.css">
</head>
<body class="min-h-screen text-text-main has-app-dock" data-store-price-currency="<?= h($storePriceCurrency) ?>">
  <header class="lp-top site-header">
    <div class="lp-top__inner site-header__inner">
      <div class="lp-brand">
        <div class="lp-brand__mark" aria-hidden="true">ج</div>
        <div class="lp-brand__text">
          <p class="lp-brand__name"><?= h($appName) ?></p>
          <p class="lp-brand__tag">كتالوج المعرض · بدون طلب عبر الموقع</p>
        </div>
      </div>
      <div class="site-header__tools lp-header-tools">
        <div class="site-header__currency" role="group" aria-label="عملة عرض الأسعار">
          <span class="site-header__currency-label">العملة</span>
          <div class="store-currency-toggle">
            <button type="button" class="store-currency-toggle__btn<?= $storePriceCurrency === PricePreference::SYP ? ' is-active' : '' ?>" data-store-currency="<?= h(PricePreference::SYP) ?>" title="عرض الأسعار بالليرة السورية">ل.س</button>
            <button type="button" class="store-currency-toggle__btn<?= $storePriceCurrency === PricePreference::USD ? ' is-active' : '' ?>" data-store-currency="<?= h(PricePreference::USD) ?>" title="عرض الأسعار بالدولار">$</button>
          </div>
        </div>
        <a
          href="price-checker.php"
          class="site-header__icon-btn"
          title="فاحص الأسعار"
          aria-label="فاحص الأسعار"
        >
          <span class="material-symbols-outlined" aria-hidden="true">barcode_scanner</span>
        </a>
        <a
          href="price-checker-settings.php"
          class="site-header__icon-btn"
          title="إعدادات فاحص الأسعار"
          aria-label="إعدادات فاحص الأسعار"
        >
          <span class="material-symbols-outlined" aria-hidden="true">settings</span>
        </a>
        <button
          type="button"
          class="site-header__icon-btn site-header__icon-btn--cart"
          data-store-cart-open
          title="السلة"
          aria-label="السلة"
          aria-controls="store-cart-drawer"
          aria-expanded="false"
        >
          <span class="material-symbols-outlined" aria-hidden="true">shopping_cart</span>
          <span
            data-store-cart-badge
            class="site-header__badge<?= $storeCartPackageCount > 0 ? '' : ' hidden' ?>"
            title="<?= $storeCartPackageCount > 0 ? h(format_packages_display($storeCartPackageCount) . ' طرد') : '' ?>"
          ><span data-store-cart-badge-packages><?= $storeCartPackageCount > 0 ? h(format_packages_display($storeCartPackageCount)) : '0' ?></span></span>
        </button>
        <div class="lp-mode<?= !empty($status['amine_ok']) ? ' is-ok' : ' is-local' ?>" data-lp-mode><?= h((string) ($status['message'] ?? 'كتالوج فقط')) ?></div>
      </div>
    </div>
  </header>

  <main class="lp-wrap">
    <?= $content ?>
  </main>

  <?php require dirname(__DIR__) . '/views/partials/store-cart-drawer.php'; ?>
  <?php require dirname(__DIR__) . '/views/partials/store-image-lightbox.php'; ?>
  <?php require dirname(__DIR__) . '/views/partials/store-product-preview.php'; ?>

  <script type="application/json" id="storeCartBootstrap"><?= json_encode($cartBootstrap, JSON_UNESCAPED_UNICODE) ?></script>
  <script src="assets/store-pref.js" defer></script>
  <script src="assets/store-image-zoom.js" defer></script>
  <script src="assets/store-cart.js" defer></script>
  <script src="assets/store-product-preview.js" defer></script>
  <script src="assets/store-easy.js" defer></script>
  <script src="assets/hn-search.js" defer></script>
</body>
</html>
