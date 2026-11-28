<?php

declare(strict_types=1);

use Portal\Auth\CustomerSession;
use Portal\Auth\WebSession;
use Portal\Services\PortalSettingsService;
use Portal\Services\StoreCartService;
use Portal\Services\StoreCatalogService;
use Portal\Support\StorePricePreference;

/** @var string $title */
/** @var string $content */
/** @var array<string, string>|null $companyContext */
/** @var string|null $companyLogoUrl */
/** @var bool|null $enableQuickView */
/** @var bool|null $enableStoreCartJs */
/** @var bool|null $deferStoreCartJs */
/** @var bool|null $enableProductPreview */
/** @var bool|null $enableOnboarding */
/** @var string|null $lcpPreloadUrl */

/** @var array<string, mixed>|null $storeCartBootstrap */

require_once __DIR__ . '/helpers.php';

if (!headers_sent()) {
    header('Permissions-Policy: geolocation=(self)');
}

$companyContext ??= PortalSettingsService::companySettings();
$companyLogoUrl ??= PortalSettingsService::companyLogoUrl($companyContext);
$siteName = trim((string) ($companyContext['company_name'] ?? '')) !== ''
    ? (string) $companyContext['company_name']
    : 'جاويش للتجارة';

$customer = CustomerSession::isLoggedIn() ? CustomerSession::customer() : null;
$staffLoggedIn = WebSession::check();
$staffUser = $staffLoggedIn ? WebSession::user() : null;
$staffSiteMode = $staffLoggedIn && $customer === null;
$notifReader = $customer !== null ? 'customer' : ($staffLoggedIn ? 'staff' : 'guest');
$priceLockAuth = portal_price_lock_auth();
$pagePath = portal_request_path();
$isCatalogPage = portal_is_catalog_page($pagePath);
$isLightPage = in_array($pagePath, ['/login.php', '/staff-login.php', '/customer-login.php', '/register.php', '/about.php'], true);
$storeDisplay = StoreCatalogService::displayOptions();
StorePricePreference::bootstrap();
StorePricePreference::applyFromRequest($_GET);
$storeShowPrice = StoreCatalogService::headerShowsPriceCurrency($pagePath);
$storePriceCurrency = StorePricePreference::current();
if (isset($storeCartBootstrap) && is_array($storeCartBootstrap)) {
    $storeAllowCart = (bool) ($storeAllowCart ?? ($storeCartBootstrap['share_token'] ?? '') !== '');
    $storeCartCount = (int) ($storeCartCount ?? ($storeCartBootstrap['cart_count'] ?? 0));
    $storeCartPackageCount = (float) ($storeCartPackageCount ?? ($storeCartBootstrap['cart_package_count'] ?? 0));
} else {
    $storeAllowCart = (bool) ($storeAllowCart ?? ($storeDisplay['allow_cart'] ?? false));
    $storeCartCount = (int) ($storeCartCount ?? ($storeAllowCart ? StoreCartService::itemCount() : 0));
    $storeCartPackageCount = (float) ($storeCartPackageCount ?? ($storeAllowCart ? StoreCartService::packageCount() : 0.0));
}

$enableQuickView = (bool) ($enableQuickView ?? $isCatalogPage);
$deferStoreCartJs = (bool) ($deferStoreCartJs ?? false);
$enableStoreCartJs = (bool) ($enableStoreCartJs ?? ($storeAllowCart && !$isLightPage && !$deferStoreCartJs));
$enableProductPreview = (bool) ($enableProductPreview ?? false);
$siteTour = (string) ($siteTour ?? '');
$enableOnboarding = $siteTour !== '' || (bool) ($enableOnboarding ?? !$isLightPage);
if ($enableOnboarding && $siteTour === '') {
    $siteTour = 'site';
}
if (!isset($siteTagline)) {
    try {
        $siteLayoutGeneral = \Portal\Services\HomeLayoutService::config()['general'] ?? [];
        $siteTagline = !empty($siteLayoutGeneral['brand']) ? (string) ($siteLayoutGeneral['tagline'] ?? '') : '';
    } catch (Throwable) {
        $siteTagline = '';
    }
}
$headerShowCurrency = $storeShowPrice && empty($hideHeaderCurrency);
$enableSiteAnalytics = (bool) ($enableSiteAnalytics ?? true);

$metaDescription = portal_seo_description($pagePath, $siteName, $metaDescription ?? null, $companyContext);
$canonicalUrl = portal_canonical_url($canonicalUrl ?? null);
$ogTitle = trim((string) ($ogTitle ?? $title . ' — ' . $siteName));
$ogImage = trim((string) ($ogImage ?? ''));
$ogImageAlt = trim((string) ($ogImageAlt ?? $siteName));
$ogImageIsCard = $ogImage === '' || str_contains($ogImage, '/share-image.php');
if ($ogImage === '') {
    $ogImage = \Portal\Services\ShareCardService::siteCardUrl($companyContext);
}
if (!str_starts_with($ogImage, 'http')) {
    $ogImage = portal_absolute_url($ogImage);
}
$jsonLdBlocks = [
    portal_json_ld_organization($siteName, $companyLogoUrl ?? null),
];
if ($pagePath === '/index.php' || $pagePath === '/') {
    $jsonLdBlocks[] = portal_json_ld_website($siteName);
}
$jsonLdPayload = count($jsonLdBlocks) === 1
    ? $jsonLdBlocks[0]
    : ['@context' => 'https://schema.org', '@graph' => $jsonLdBlocks];

$navLinks = [
    ['href' => '/index.php', 'label' => 'الرئيسية', 'icon' => 'home'],
    ['href' => '/store.php', 'label' => 'المتجر', 'icon' => 'storefront'],
    ['href' => '/about.php', 'label' => 'من نحن', 'icon' => 'groups'],
];
?>
<!DOCTYPE html>
<html class="light" lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <?php
      $earlyCanonicalHost = \Portal\Support\HttpsGate::configuredHost();
      if ($earlyCanonicalHost === '' || filter_var($earlyCanonicalHost, FILTER_VALIDATE_IP) || in_array($earlyCanonicalHost, ['localhost', '127.0.0.1', '::1'], true)) {
          $earlyCanonicalHost = '';
      }
    ?>
    <script>
      (function () {
        // HTTPS only — never bounce www↔apex. Soft host redirects break already-
        // damaged home-screen apps: once Chrome opens a Custom Tab, display-mode
        // is no longer standalone, so a host bounce keeps the × title bar forever.
        // Cookies are shared via PORTAL_COOKIE_DOMAIN; SEO uses rel=canonical.
        // Skip on localhost, private LAN IPs, and Portal Lite (Amine-host LAN installs).
        if (window.location.protocol === 'http:') {
          var host = window.location.hostname;
          if (host === 'localhost' || host === '127.0.0.1' || host === '::1') return;
          if (/^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[0-1])\.)/.test(host)) return;
          <?php if (\Portal\Support\PortalLite::isEnabled()): ?>
          return;
          <?php endif; ?>
          window.location.replace(
            'https://' + host + window.location.pathname + window.location.search + window.location.hash
          );
        }
      })();
      (function () {
        // Keep navigation inside the installed app's scope: links to the www↔apex
        // sibling host would open a Custom Tab (× title bar) in a WebAPK.
        var here = window.location.hostname.toLowerCase();
        function sibling(h) {
          h = String(h || '').toLowerCase();
          return h !== here && (h === 'www.' + here || here === 'www.' + h);
        }
        function fix(el) {
          if (!el || !el.href) return;
          try {
            var u = new URL(el.href, window.location.href);
            if (sibling(u.hostname)) {
              el.href = window.location.origin + u.pathname + u.search + u.hash;
            }
          } catch (e) {}
        }
        document.addEventListener('click', function (ev) {
          var t = ev.target;
          fix(t && t.closest ? t.closest('a[href]') : null);
        }, true);
        document.addEventListener('submit', function (ev) {
          var f = ev.target;
          if (!f || !f.getAttribute || !f.getAttribute('action')) return;
          try {
            var u = new URL(f.action, window.location.href);
            if (sibling(u.hostname)) {
              f.action = window.location.origin + u.pathname + u.search + u.hash;
            }
          } catch (e) {}
        }, true);
      })();
    </script>
    <?php require __DIR__ . '/partials/head-icons.php'; ?>
    <title><?= h($title) ?> — <?= h($siteName) ?></title>
    <meta name="description" content="<?= h($metaDescription) ?>">
    <meta name="robots" content="<?= h((string) ($metaRobots ?? (\Portal\Support\PortalLite::isEnabled() ? 'noindex, nofollow' : 'index, follow'))) ?>">
    <link rel="canonical" href="<?= h($canonicalUrl) ?>">
    <meta property="og:type" content="<?= h((string) ($ogType ?? 'website')) ?>">
    <meta property="og:locale" content="ar_SY">
    <meta property="og:site_name" content="<?= h($siteName) ?>">
    <meta property="og:title" content="<?= h($ogTitle) ?>">
    <meta property="og:description" content="<?= h($metaDescription) ?>">
    <meta property="og:url" content="<?= h($canonicalUrl) ?>">
    <meta property="og:image" content="<?= h($ogImage) ?>">
    <?php if (str_starts_with($ogImage, 'https://')): ?>
      <meta property="og:image:secure_url" content="<?= h($ogImage) ?>">
    <?php endif; ?>
    <?php if ($ogImageIsCard): ?>
      <meta property="og:image:type" content="image/jpeg">
      <meta property="og:image:width" content="1200">
      <meta property="og:image:height" content="630">
    <?php endif; ?>
    <meta property="og:image:alt" content="<?= h($ogImageAlt) ?>">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?= h($ogTitle) ?>">
    <meta name="twitter:description" content="<?= h($metaDescription) ?>">
    <meta name="twitter:image" content="<?= h($ogImage) ?>">
    <script type="application/ld+json"><?= json_encode($jsonLdPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <?php if (!empty($lcpPreloadUrl ?? '')): ?>
      <?= portal_preload_image((string) $lcpPreloadUrl) ?>
    <?php endif; ?>
    <?= portal_stylesheet('/css/site-app.min.css') ?>
    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;600;700;800&family=Material+Symbols+Outlined&display=swap" rel="stylesheet">
    <style><?= portal_inline_critical_css() ?>
      body { font-family: Manrope, system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; background: #f6f6f8; color: #111827; }
      .site-link { color: #374151; }
      .site-link:hover, .site-link.is-active { color: #D81921; }
      .sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
      .material-symbols-outlined { font-family: 'Material Symbols Outlined', sans-serif; font-variation-settings: 'FILL' 0, 'wght' 500, 'GRAD' 0, 'opsz' 24; vertical-align: middle; line-height: 1; font-size: 1.35rem; }
    </style>
    <?php if ($pagePath === '/index.php'): ?>
      <link rel="prefetch" href="/store.php" as="document">
    <?php endif; ?>
    <?php if (!empty($extraHead ?? '')): ?>
      <?= $extraHead ?>
    <?php endif; ?>
</head>
<?php
  $earlyCookieDomain = \Portal\Support\CookieOptions::domain();
?>
<body class="min-h-screen text-text-main bg-surface-bg flex flex-col<?= $staffSiteMode ? ' site-staff-mode' : '' ?><?= !empty($appDock) ? ' has-app-dock' : '' ?><?= !empty($pageOwnsCurrency) ? ' has-page-currency' : '' ?>" data-store-price-currency="<?= h($storePriceCurrency) ?>" data-notif-reader="<?= h($notifReader) ?>" data-price-lock-auth="<?= h($priceLockAuth) ?>"<?= $earlyCanonicalHost !== '' ? ' data-canonical-host="' . h($earlyCanonicalHost) . '"' : '' ?><?= $earlyCookieDomain !== '' ? ' data-cookie-domain="' . h($earlyCookieDomain) . '"' : '' ?>>
<script>
window.portalMaterialImageFrameEmpty=function(img){if(!(img instanceof HTMLImageElement))return;img.onerror=null;img.removeAttribute("src");img.classList.add("is-broken");var frame=img.closest(".material-image-frame"),photo=img.parentElement;if(frame){frame.classList.add("material-image-frame--empty","material-image-frame--broken")}if(photo&&!photo.querySelector(".material-image-frame__empty")){var empty=document.createElement("div");empty.className="material-image-frame__empty";empty.setAttribute("role","img");empty.setAttribute("aria-label","بلا صورة");empty.innerHTML='<span class="material-symbols-outlined material-image-frame__empty-icon" aria-hidden="true">hide_image</span><span class="material-image-frame__empty-label">بلا صورة</span>';photo.appendChild(empty)}};
</script>
<?php require __DIR__ . '/partials/site-header.php'; ?>

<div class="max-w-7xl w-full mx-auto px-4 pt-4 md:pt-6">
  <?php require __DIR__ . '/partials/portal-lite-banner.php'; ?>
  <?php require __DIR__ . '/partials/amine-service-banner.php'; ?>
</div>

<main class="flex-1 max-w-7xl w-full mx-auto px-4 py-6 md:py-8">
  <?= $content ?>
</main>

<?php require __DIR__ . '/partials/site-footer.php'; ?>

<button type="button" id="siteScrollTopBtn" class="site-scroll-top" hidden aria-label="العودة لأعلى الصفحة">
  <span class="material-symbols-outlined" aria-hidden="true">keyboard_arrow_up</span>
</button>

<?php if ($storeAllowCart && !in_array($pagePath, ['/store-cart.php', '/cart.php'], true)): ?>
  <?php require __DIR__ . '/partials/store-cart-drawer.php'; ?>
  <?php require __DIR__ . '/partials/store-image-lightbox.php'; ?>
<?php endif; ?>

<?php if (($enableStoreCartJs || $deferStoreCartJs || $enableProductPreview) && empty($GLOBALS['storeProductPreviewRendered'])): ?>
  <?php $GLOBALS['storeProductPreviewRendered'] = true; ?>
  <?php require __DIR__ . '/partials/store-product-preview.php'; ?>
<?php endif; ?>

<?php if ($enableOnboarding): ?>
  <?php
    $siteOnboardingAutoStart = true;
    require __DIR__ . '/partials/site-onboarding.php';
  ?>
<?php endif; ?>

<?= portal_defer_script('/assets/public-nav.js') ?>
<?php if ($enableQuickView): ?>
  <?php require __DIR__ . '/partials/product-quick-view.php'; ?>
  <?= portal_defer_script('/assets/product-quick-view.js') ?>
<?php endif; ?>
<?php if ($storeShowPrice): ?>
  <?= portal_defer_script('/assets/store-pref.js') ?>
<?php endif; ?>
<?php if ($enableStoreCartJs): ?>
  <script type="application/json" id="storeCartBootstrap"><?= json_encode(
      is_array($storeCartBootstrap ?? null) ? $storeCartBootstrap : StoreCartService::bootstrapPayload(),
      JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
  ) ?></script>
  <script>
    (() => {
      if (window.__storeCartSubmitGuard) return;
      window.__storeCartSubmitGuard = true;
      document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-store-add-cart')) return;
        event.preventDefault();
      }, true);
    })();
  </script>
  <?= portal_defer_script('/assets/store-image-zoom.js') ?>
  <?= portal_defer_script('/assets/store-cart.js') ?>
  <?php if (empty($GLOBALS['storeProductPreviewScriptLoaded'])): ?>
    <?php $GLOBALS['storeProductPreviewScriptLoaded'] = true; ?>
    <?= portal_defer_script('/assets/store-product-preview.js') ?>
  <?php endif; ?>
<?php elseif ($deferStoreCartJs): ?>
  <script type="application/json" id="storeCartBootstrap"><?= json_encode(
      is_array($storeCartBootstrap ?? null) ? $storeCartBootstrap : StoreCartService::bootstrapPayload(),
      JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
  ) ?></script>
  <script type="application/json" id="deferStoreScriptUrls"><?= json_encode([
      portal_asset_url('/assets/store-image-zoom.js'),
      portal_asset_url('/assets/store-cart.js'),
      portal_asset_url('/assets/store-product-preview.js'),
  ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
  <script>
    (() => {
      if (window.__storeCartSubmitGuard) return;
      window.__storeCartSubmitGuard = true;
      document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-store-add-cart')) return;
        event.preventDefault();
      }, true);
    })();
  </script>
  <?php if ($enableProductPreview && empty($GLOBALS['storeProductPreviewScriptLoaded'])): ?>
    <?php $GLOBALS['storeProductPreviewScriptLoaded'] = true; ?>
    <?= portal_defer_script('/assets/store-image-zoom.js') ?>
    <?= portal_defer_script('/assets/store-product-preview.js') ?>
  <?php endif; ?>
<?php elseif ($enableProductPreview && empty($GLOBALS['storeProductPreviewScriptLoaded'])): ?>
  <?php $GLOBALS['storeProductPreviewScriptLoaded'] = true; ?>
  <?= portal_defer_script('/assets/store-image-zoom.js') ?>
  <?= portal_defer_script('/assets/store-product-preview.js') ?>
<?php endif; ?>
<?php if ($enableOnboarding): ?>
  <?= portal_defer_script('/assets/site-onboarding.js') ?>
<?php endif; ?>
<?php if ($enableSiteAnalytics): ?>
  <script src="<?= h(portal_asset_url('/assets/site-analytics.js')) ?>" data-endpoint="/api/site-analytics.php" defer></script>
<?php endif; ?>
<?= portal_defer_script('/assets/phone-input.js') ?>
<?php if (!empty($enableLoginPageJs)): ?>
  <?= portal_defer_script('/assets/login-page.js') ?>
<?php endif; ?>
<?= portal_defer_script('/assets/pwa.js') ?>
<?= portal_defer_script('/assets/pwa-status.js') ?>
<?= portal_defer_script('/assets/site-page-loading.js') ?>
<?= portal_defer_script('/assets/notifications.js') ?>
<?php if ($enableSiteAnalytics): ?>
<script>
(function () {
  const visitorId = (() => {
    try {
      const key = 'jawish_vid';
      let id = localStorage.getItem(key);
      if (!id) {
        id = window.crypto?.randomUUID?.() || `v-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
        localStorage.setItem(key, id);
      }
      return id;
    } catch {
      return '';
    }
  })();
  if (!visitorId) return;
  const beat = () => fetch('/api/session-heartbeat.php', {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ visitor_id: visitorId }),
  })
    .then((response) => response.json().catch(() => null))
    .then((data) => {
      if (!data || !data.login_required) return;
      const path = window.location.pathname + window.location.search;
      if (document.body.dataset.notifReader === 'guest' && !path.startsWith('/dashboard')) return;
      if (path.startsWith('/dashboard')) {
        window.location.href = '/staff-login.php?redirect=' + encodeURIComponent(path);
        return;
      }
      if (path.startsWith('/my-') || path.startsWith('/cart.php') || path.startsWith('/store-cart.php')) {
        window.location.href = '/customer-login.php?redirect=' + encodeURIComponent(path);
      }
    })
    .catch(() => {});
  beat();
  window.setInterval(beat, 60000);
})();
</script>
<?php endif; ?>
<?php if (!empty($extraFooter ?? '')): ?>
  <?= $extraFooter ?>
<?php endif; ?>
</body>
</html>
