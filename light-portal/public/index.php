<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

$appName = (string) light_config('app_name', 'جاويش — كتالوج المعرض');
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#d81921">
  <title><?= htmlspecialchars($appName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></title>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,500,0,0">
  <link rel="stylesheet" href="css/store-ui.css">
  <link rel="stylesheet" href="css/material-image-frame.css">
  <link rel="stylesheet" href="css/store-lab.css">
  <link rel="stylesheet" href="css/store-easy.css">
  <link rel="stylesheet" href="css/store-cart.css">
  <link rel="stylesheet" href="assets/shell.css">
</head>
<body>
  <header class="lp-top">
    <div class="lp-top__inner">
      <div class="lp-brand">
        <div class="lp-brand__mark" aria-hidden="true">ج</div>
        <div class="lp-brand__text">
          <p class="lp-brand__name"><?= htmlspecialchars($appName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
          <p class="lp-brand__tag">داخل المعرض · تصفح واختيار فقط</p>
        </div>
      </div>
      <div class="lp-mode" data-lp-mode>كتالوج فقط</div>
    </div>
  </header>

  <main class="lp-wrap">
    <form class="lp-search" data-lp-search>
      <label class="sr-only" for="lp-q">بحث</label>
      <input id="lp-q" name="q" type="search" placeholder="ابحث برقم المادة أو الاسم…" autocomplete="off">
      <button type="submit">بحث</button>
      <button type="button" class="lp-cart-open" data-lp-cart-open aria-haspopup="dialog">
        <span class="material-symbols-outlined" aria-hidden="true">shopping_cart</span>
        السلة
        <span class="lp-cart-open__badge" data-lp-cart-count>0</span>
      </button>
    </form>

    <div class="se store-lab" data-product-share-scope>
      <div class="se-live" data-se-live data-lp-live>
        <div class="se-results-head">
          <p class="se-results-count" data-lp-count></p>
        </div>
        <div data-lp-filters></div>
        <div data-lp-chips></div>
        <div class="store-product-grid se-grid" data-lp-grid></div>
        <div data-lp-empty hidden></div>
        <nav class="catalog-pagination" data-lp-pager hidden></nav>
      </div>
    </div>
  </main>

  <div class="lp-dock">
    <div class="lp-dock__inner">
      <p class="lp-dock__hint">اعرض السلة لموظف المبيعات لإكمال الطلب على نظام المبيعات.</p>
      <button type="button" class="lp-cart-open" data-lp-cart-open>
        <span class="material-symbols-outlined" aria-hidden="true">shopping_bag</span>
        عرض السلة
        <span class="lp-cart-open__badge" data-lp-cart-count>0</span>
      </button>
    </div>
  </div>

  <div class="lp-drawer" data-lp-drawer aria-hidden="true">
    <div class="lp-drawer__backdrop" data-lp-drawer-close></div>
    <aside class="lp-drawer__panel" role="dialog" aria-label="سلة الاختيار">
      <div class="lp-drawer__head">
        <strong>سلة الاختيار</strong>
        <button type="button" class="lp-drawer__close" data-lp-drawer-close>إغلاق</button>
      </div>
      <div class="lp-drawer__body" data-lp-cart-body></div>
      <div class="lp-drawer__foot">
        <p class="lp-dock__hint" style="margin:0">للعرض أمام الموظف فقط — لا إرسال طلب من هذا التطبيق.</p>
        <button type="button" class="lp-drawer__clear" data-lp-cart-clear>تفريغ السلة</button>
      </div>
    </aside>
  </div>

  <script src="assets/app.js" defer></script>
</body>
</html>
