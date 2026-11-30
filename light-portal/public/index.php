<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

$appName = (string) light_config('app_name', 'جاويش — كتالوج المعرض');
$h = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#d81921">
  <title><?= $h($appName) ?></title>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,500,0,0">
  <link rel="stylesheet" href="css/store-ui.css">
  <link rel="stylesheet" href="css/material-image-frame.css">
  <link rel="stylesheet" href="css/hn-search.css">
  <link rel="stylesheet" href="css/store-lab.css">
  <link rel="stylesheet" href="css/store-easy.css">
  <link rel="stylesheet" href="css/store-cart.css">
  <link rel="stylesheet" href="assets/shell.css">
</head>
<body class="store-lab-page">
  <header class="lp-top">
    <div class="lp-top__inner">
      <div class="lp-brand">
        <div class="lp-brand__mark" aria-hidden="true">ج</div>
        <div class="lp-brand__text">
          <p class="lp-brand__name"><?= $h($appName) ?></p>
          <p class="lp-brand__tag">داخل المعرض · تصفح واختيار فقط</p>
        </div>
      </div>
      <div class="lp-mode" data-lp-mode>كتالوج فقط</div>
    </div>
  </header>

  <main class="lp-wrap">
    <div class="se store-lab">
      <section class="se-search" aria-label="البحث">
        <form class="hn-search" method="get" role="search" data-lp-search data-store-search>
          <label class="hn-search__box">
            <span class="material-symbols-outlined hn-search__icon" aria-hidden="true">search</span>
            <span class="sr-only">ابحث في المواد</span>
            <input
              id="lp-q"
              type="search"
              name="q"
              class="hn-search__input"
              placeholder="ابحث عن مادة أو شركة"
              autocomplete="off"
              spellcheck="false"
              enterkeyhint="search"
            >
          </label>
          <button type="submit" class="hn-search__go">بحث</button>
        </form>
      </section>

      <div class="se-live" data-se-live data-lp-live>
        <div data-lp-filters></div>
        <div class="se-results-head">
          <p class="se-results-count" data-lp-count></p>
          <div data-lp-chips></div>
          <div class="se-results-actions">
            <div class="se-density" role="group" aria-label="طريقة العرض" data-se-density>
              <button type="button" data-se-density-set="1" aria-label="صورة كبيرة" aria-pressed="true">
                <span class="material-symbols-outlined" aria-hidden="true">view_agenda</span>
              </button>
              <button type="button" data-se-density-set="2" aria-label="صورتان" aria-pressed="false">
                <span class="material-symbols-outlined" aria-hidden="true">grid_view</span>
              </button>
            </div>
          </div>
        </div>
        <div class="store-product-grid se-grid" data-lp-grid></div>
        <div data-lp-empty hidden></div>
        <nav class="catalog-pagination" data-lp-pager hidden></nav>
      </div>
    </div>
  </main>

  <nav class="lab-dock" aria-label="التنقل">
    <div class="lab-dock__inner">
      <button type="button" class="lab-dock__item is-active" data-lp-scroll-top>
        <span class="material-symbols-outlined" aria-hidden="true">storefront</span>
        <span>المتجر</span>
      </button>
      <button type="button" class="lab-dock__item" data-lp-cart-open aria-haspopup="dialog">
        <span class="material-symbols-outlined" aria-hidden="true">shopping_cart</span>
        <span>السلة</span>
        <span class="lab-dock__badge" data-lp-cart-count>0</span>
      </button>
    </div>
  </nav>

  <div id="store-cart-drawer" class="store-cart-drawer" hidden aria-hidden="true" data-lp-drawer>
    <div class="store-cart-drawer__backdrop" data-lp-drawer-close aria-hidden="true"></div>
    <aside class="store-cart-drawer__panel" role="dialog" aria-modal="true" aria-labelledby="store-cart-drawer-title">
      <header class="store-cart-drawer__header">
        <h2 id="store-cart-drawer-title" class="store-cart-drawer__title">سلة المتجر</h2>
        <button type="button" class="store-cart-drawer__close" data-lp-drawer-close aria-label="إغلاق السلة">
          <span class="material-symbols-outlined text-base" aria-hidden="true">close</span>
        </button>
      </header>
      <div class="store-cart-drawer__shell" data-store-cart-page="drawer">
        <div class="store-cart-drawer__scroll">
          <p class="store-cart-drawer__note">للعرض أمام موظف المبيعات — لا إرسال طلب من هذا التطبيق.</p>
          <div data-lp-cart-body data-cart-body></div>
        </div>
        <footer class="store-cart-drawer__footer">
          <div class="store-panel store-cart-summary store-cart-summary--drawer space-y-3">
            <p class="store-cart-summary__hint">أكمل الطلب على نظام المبيعات بعد عرض السلة للموظف.</p>
            <button type="button" class="store-btn store-btn--ghost" data-lp-cart-clear>تفريغ السلة</button>
            <button type="button" class="store-btn store-btn--primary" data-lp-drawer-close>متابعة التصفح</button>
          </div>
        </footer>
      </div>
    </aside>
  </div>

  <script src="assets/app.js" defer></script>
</body>
</html>
