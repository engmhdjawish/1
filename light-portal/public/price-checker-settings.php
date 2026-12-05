<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';
require dirname(__DIR__) . '/views/helpers.php';

use LightPortal\LocalSettingsStore;
use LightPortal\PriceCheckerService;

$flashOk = '';
$flashError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string) ($_POST['action'] ?? 'save'));
    try {
        if ($action === 'clear_cache') {
            PriceCheckerService::clearCaches();
            $flashOk = 'تم مسح الذاكرة المؤقتة لفاحص الأسعار.';
        } else {
            $storeGuids = $_POST['store_guids'] ?? [];
            if (!is_array($storeGuids)) {
                $storeGuids = [];
            }
            LocalSettingsStore::save([
                'store_guids' => $storeGuids,
                'price_checker' => [
                    'enabled' => isset($_POST['enabled']),
                    'page_title_ar' => (string) ($_POST['page_title_ar'] ?? ''),
                    'display_seconds' => (int) ($_POST['display_seconds'] ?? 5),
                    'error_display_seconds' => (int) ($_POST['error_display_seconds'] ?? 5),
                    'slideshow_enabled' => isset($_POST['slideshow_enabled']),
                    'slideshow_count' => (int) ($_POST['slideshow_count'] ?? 5),
                    'slideshow_interval_ms' => (int) ($_POST['slideshow_interval_ms'] ?? 20000),
                    'slideshow_show_price' => isset($_POST['slideshow_show_price']),
                    'show_product_image' => isset($_POST['show_product_image']),
                ],
            ]);
            PriceCheckerService::clearCaches();
            $flashOk = 'تم حفظ الإعدادات محلياً في XML.';
        }
    } catch (Throwable $e) {
        $flashError = $e->getMessage();
    }
}

$settings = LocalSettingsStore::all();
$pc = is_array($settings['price_checker'] ?? null) ? $settings['price_checker'] : [];
$selectedStores = LocalSettingsStore::storeGuids();
$selectedMap = array_fill_keys(array_map('strtolower', $selectedStores), true);
$stores = LocalSettingsStore::listStores();
$settingsPath = LocalSettingsStore::path();
$appName = (string) light_config('app_name', 'جاويش — كتالوج المعرض');
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>إعدادات فاحص الأسعار — <?= h($appName) ?></title>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,500,0,0">
  <link rel="stylesheet" href="css/price-checker-settings.css">
</head>
<body class="lp-pc-settings">
  <header class="lp-pc-settings__top">
    <div>
      <p class="lp-pc-settings__eyebrow">Light Portal · محلي</p>
      <h1>إعدادات فاحص الأسعار</h1>
      <p class="lp-pc-settings__lead">تُحفظ على جهاز الأمين في ملف XML — بدون قاعدة بيانات البورتال.</p>
    </div>
    <div class="lp-pc-settings__actions">
      <a href="price-checker.php" class="lp-btn lp-btn--ghost">العودة للشاشة</a>
      <a href="store.php" class="lp-btn lp-btn--ghost">الكتالوج</a>
    </div>
  </header>

  <?php if ($flashOk !== ''): ?>
    <p class="lp-flash lp-flash--ok"><?= h($flashOk) ?></p>
  <?php endif; ?>
  <?php if ($flashError !== ''): ?>
    <p class="lp-flash lp-flash--err"><?= h($flashError) ?></p>
  <?php endif; ?>

  <form method="post" class="lp-pc-settings__form">
    <input type="hidden" name="action" value="save">

    <section class="lp-card">
      <h2>المستودعات</h2>
      <p class="lp-card__hint">الكميات والمنتجات تُجلب من المستودعات المحددة فقط. اتركها فارغة لعرض كل المستودعات.</p>
      <?php if ($stores === []): ?>
        <p class="lp-muted">تعذر جلب قائمة المستودعات من Amine حالياً.</p>
        <?php if ($selectedStores !== []): ?>
          <div class="lp-store-list">
            <?php foreach ($selectedStores as $guid): ?>
              <label class="lp-check">
                <input type="checkbox" name="store_guids[]" value="<?= h($guid) ?>" checked>
                <span><?= h($guid) ?></span>
              </label>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      <?php else: ?>
        <div class="lp-store-list">
          <?php foreach ($stores as $store): ?>
            <?php $checked = isset($selectedMap[strtolower($store['guid'])]); ?>
            <label class="lp-check">
              <input type="checkbox" name="store_guids[]" value="<?= h($store['guid']) ?>"<?= $checked ? ' checked' : '' ?>>
              <span><?= h($store['name']) ?></span>
            </label>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>

    <section class="lp-card">
      <h2>عام</h2>
      <label class="lp-check lp-check--row">
        <input type="checkbox" name="enabled" value="1"<?= !empty($pc['enabled']) ? ' checked' : '' ?>>
        <span>تفعيل فاحص الأسعار</span>
      </label>
      <label class="lp-field">
        <span>عنوان الصفحة</span>
        <input type="text" name="page_title_ar" value="<?= h((string) ($pc['page_title_ar'] ?? '')) ?>" maxlength="200">
      </label>
      <div class="lp-grid-2">
        <label class="lp-field">
          <span>مدة عرض المنتج (ثانية)</span>
          <input type="number" min="2" max="120" name="display_seconds" value="<?= (int) ($pc['display_seconds'] ?? 5) ?>">
        </label>
        <label class="lp-field">
          <span>مدة رسالة الخطأ (ثانية)</span>
          <input type="number" min="2" max="60" name="error_display_seconds" value="<?= (int) ($pc['error_display_seconds'] ?? 5) ?>">
        </label>
      </div>
      <label class="lp-check lp-check--row">
        <input type="checkbox" name="show_product_image" value="1"<?= !empty($pc['show_product_image']) ? ' checked' : '' ?>>
        <span>عرض صورة المادة مع السعر عند المسح</span>
      </label>
    </section>

    <section class="lp-card">
      <h2>إعلانات الانتظار</h2>
      <label class="lp-check lp-check--row">
        <input type="checkbox" name="slideshow_enabled" value="1"<?= !empty($pc['slideshow_enabled']) ? ' checked' : '' ?>>
        <span>تفعيل عرض المنتجات أثناء الانتظار</span>
      </label>
      <label class="lp-check lp-check--row">
        <input type="checkbox" name="slideshow_show_price" value="1"<?= !empty($pc['slideshow_show_price']) ? ' checked' : '' ?>>
        <span>عرض الأسعار في الإعلانات</span>
      </label>
      <div class="lp-grid-2">
        <label class="lp-field">
          <span>عدد المنتجات في الدفعة</span>
          <input type="number" min="1" max="20" name="slideshow_count" value="<?= (int) ($pc['slideshow_count'] ?? 5) ?>">
        </label>
        <label class="lp-field">
          <span>مدة كل إعلان (مللي ثانية)</span>
          <input type="number" min="3000" max="120000" step="1000" name="slideshow_interval_ms" value="<?= (int) ($pc['slideshow_interval_ms'] ?? 20000) ?>">
        </label>
      </div>
    </section>

    <div class="lp-pc-settings__footer">
      <button type="submit" class="lp-btn lp-btn--primary">حفظ الإعدادات</button>
      <button type="submit" name="action" value="clear_cache" class="lp-btn lp-btn--ghost">مسح الذاكرة المؤقتة</button>
    </div>
  </form>

  <p class="lp-path" dir="ltr"><?= h($settingsPath) ?></p>
</body>
</html>
