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
            $branches = $_POST['branches'] ?? [];
            if (!is_array($branches)) {
                $branches = [];
            }
            LocalSettingsStore::save([
                'branches' => $branches,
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
                    'fonts' => is_array($_POST['fonts'] ?? null) ? $_POST['fonts'] : [],
                ],
            ]);
            PriceCheckerService::clearCaches();
            $flashOk = 'تم حفظ إعدادات الفروع والشاشة محلياً في XML.';
        }
    } catch (Throwable $e) {
        $flashError = $e->getMessage();
    }
}

$settings = LocalSettingsStore::all();
$pc = is_array($settings['price_checker'] ?? null) ? $settings['price_checker'] : [];
$branches = LocalSettingsStore::branches();
$stores = LocalSettingsStore::listStores();
$settingsPath = LocalSettingsStore::path();
$appName = (string) light_config('app_name', 'جاويش — كتالوج المعرض');
$fonts = \LightPortal\PriceCheckerFonts::normalize($pc['fonts'] ?? []);
$fontElements = \LightPortal\PriceCheckerFonts::elements();
$fontFamilies = \LightPortal\PriceCheckerFonts::families();
$fontGroups = [];
foreach ($fontElements as $key => $element) {
    $fontGroups[$element['group']][$key] = $element;
}

$priceLabels = [
    LocalSettingsStore::PRICE_SYP => 'سوري فقط',
    LocalSettingsStore::PRICE_USD => 'دولار فقط',
    LocalSettingsStore::PRICE_BOTH => 'سوري ودولار',
];
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>إعدادات فاحص الأسعار — <?= h($appName) ?></title>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,500,0,0">
  <link rel="stylesheet" href="css/price-checker-settings.css">
  <?php $settingsFontStylesheet = \LightPortal\PriceCheckerFonts::stylesheetUrl($fonts); ?>
  <?php if ($settingsFontStylesheet !== ''): ?>
    <link rel="stylesheet" href="<?= h($settingsFontStylesheet) ?>">
  <?php endif; ?>
</head>
<body class="lp-pc-settings">
  <header class="lp-pc-settings__top">
    <div>
      <p class="lp-pc-settings__eyebrow">Light Portal · محلي</p>
      <h1>إعدادات فاحص الأسعار</h1>
      <p class="lp-pc-settings__lead">لكل فرع مستودعاته وسعره الظاهر. الإعدادات تُحفظ على جهاز الأمين في ملف XML.</p>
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

  <form method="post" class="lp-pc-settings__form" id="pc-settings-form">
    <input type="hidden" name="action" value="save">

    <section class="lp-card">
      <div class="lp-card__head">
        <div>
          <h2>فروع المتجر</h2>
          <p class="lp-card__hint">كل شاشة تفتح رابط فرعها. الكمية تُحسب من مستودعات ذلك الفرع، والسعر يظهر حسب اختياره.</p>
        </div>
        <button type="button" class="lp-btn lp-btn--ghost" id="add-branch-btn">إضافة فرع</button>
      </div>

      <?php if ($stores === []): ?>
        <p class="lp-muted">تعذر جلب قائمة المستودعات من Amine حالياً. المستودعات المحفوظة تبقى ظاهرة بأرقامها.</p>
      <?php endif; ?>

      <div id="branch-list" class="lp-branch-list">
        <?php foreach ($branches as $index => $branch): ?>
          <?php
            $selectedMap = array_fill_keys(array_map('strtolower', $branch['store_guids']), true);
            $kioskUrl = 'price-checker.php?branch=' . rawurlencode((string) $branch['id']);
          ?>
          <article class="lp-branch" data-branch-card>
            <input type="hidden" name="branches[<?= (int) $index ?>][id]" value="<?= h((string) $branch['id']) ?>">
            <div class="lp-branch__top">
              <label class="lp-field">
                <span>اسم الفرع</span>
                <input type="text" name="branches[<?= (int) $index ?>][name]" value="<?= h((string) $branch['name']) ?>" maxlength="80" required>
              </label>
              <button type="button" class="lp-btn lp-btn--ghost lp-branch__remove" data-remove-branch>حذف الفرع</button>
            </div>

            <fieldset class="lp-price-mode">
              <legend>السعر الظاهر على الشاشة</legend>
              <?php foreach ($priceLabels as $value => $label): ?>
                <label class="lp-radio">
                  <input type="radio" name="branches[<?= (int) $index ?>][price_display]" value="<?= h($value) ?>"<?= $branch['price_display'] === $value ? ' checked' : '' ?>>
                  <span><?= h($label) ?></span>
                </label>
              <?php endforeach; ?>
            </fieldset>

            <p class="lp-card__hint">المستودعات الخاصة بهذا الفرع. اتركها فارغة لعرض كل المستودعات.</p>
            <div class="lp-store-list">
              <?php
                $listed = [];
                foreach ($stores as $store) {
                    $listed[strtolower($store['guid'])] = true;
                    $checked = isset($selectedMap[strtolower($store['guid'])]);
              ?>
                <label class="lp-check">
                  <input type="checkbox" name="branches[<?= (int) $index ?>][store_guids][]" value="<?= h($store['guid']) ?>"<?= $checked ? ' checked' : '' ?>>
                  <span><?= h($store['name']) ?></span>
                </label>
              <?php } ?>
              <?php foreach ($branch['store_guids'] as $guid): ?>
                <?php if (!isset($listed[strtolower($guid)])): ?>
                  <label class="lp-check">
                    <input type="checkbox" name="branches[<?= (int) $index ?>][store_guids][]" value="<?= h($guid) ?>" checked>
                    <span><?= h($guid) ?></span>
                  </label>
                <?php endif; ?>
              <?php endforeach; ?>
            </div>

            <p class="lp-branch__link">رابط شاشة هذا الفرع: <a href="<?= h($kioskUrl) ?>" dir="ltr"><?= h($kioskUrl) ?></a></p>
          </article>
        <?php endforeach; ?>
      </div>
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
      <div class="lp-card__head">
        <div>
          <h2>الخط وحجم الخط</h2>
          <p class="lp-card__hint">كل جزء من الشاشة له خطه وحجمه. اترك الحجم فارغاً ليبقى الحجم التلقائي الحالي. الحجم بالبكسل، من <?= (int) \LightPortal\PriceCheckerFonts::MIN_SIZE ?> إلى <?= (int) \LightPortal\PriceCheckerFonts::MAX_SIZE ?>. خطا Cairo و Noto Sans Arabic يُحمَّلان من الإنترنت عند اختيارهما، وباقي الخطوط من خطوط ويندوز.</p>
        </div>
        <button type="button" class="lp-btn lp-btn--ghost" id="reset-fonts-btn">إعادة الخطوط للافتراضي</button>
      </div>
      <?php foreach ($fontGroups as $groupName => $groupElements): ?>
        <h3 class="lp-font-group"><?= h((string) $groupName) ?></h3>
        <div class="lp-font-head" aria-hidden="true">
          <span>الجزء</span>
          <span>الخط</span>
          <span>الحجم</span>
        </div>
        <?php foreach ($groupElements as $key => $element): ?>
          <?php $fontRow = $fonts[$key] ?? ['family' => '', 'size' => 0]; ?>
          <div class="lp-font-row" data-font-row>
            <div>
              <strong><?= h((string) $element['label']) ?></strong>
              <?php
                $sampleStyle = '';
                if ((string) $fontRow['family'] !== '') {
                    $sampleStyle .= 'font-family:' . \LightPortal\PriceCheckerFonts::cssFamily((string) $fontRow['family']) . ';';
                }
                if ((int) $fontRow['size'] > 0) {
                    $sampleStyle .= 'font-size:' . (int) $fontRow['size'] . 'px;';
                }
              ?>
              <span class="lp-font-sample" data-font-sample<?= $sampleStyle !== '' ? ' style="' . h($sampleStyle) . '"' : '' ?>><?= h((string) $element['sample']) ?></span>
            </div>
            <label class="lp-field lp-field--compact">
              <span class="lp-sr">الخط</span>
              <select name="fonts[<?= h((string) $key) ?>][family]" data-font-family>
                <?php foreach ($fontFamilies as $familyValue => $familyLabel): ?>
                  <option value="<?= h((string) $familyValue) ?>"<?= (string) $fontRow['family'] === (string) $familyValue ? ' selected' : '' ?>><?= h((string) $familyLabel) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label class="lp-field lp-field--compact">
              <span class="lp-sr">الحجم</span>
              <input type="number" name="fonts[<?= h((string) $key) ?>][size]" data-font-size min="<?= (int) \LightPortal\PriceCheckerFonts::MIN_SIZE ?>" max="<?= (int) \LightPortal\PriceCheckerFonts::MAX_SIZE ?>" placeholder="تلقائي" value="<?= (int) $fontRow['size'] > 0 ? (int) $fontRow['size'] : '' ?>">
            </label>
          </div>
        <?php endforeach; ?>
      <?php endforeach; ?>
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

  <template id="branch-template">
    <article class="lp-branch" data-branch-card>
      <input type="hidden" data-field="id" value="">
      <div class="lp-branch__top">
        <label class="lp-field">
          <span>اسم الفرع</span>
          <input type="text" data-field="name" maxlength="80" required>
        </label>
        <button type="button" class="lp-btn lp-btn--ghost lp-branch__remove" data-remove-branch>حذف الفرع</button>
      </div>
      <fieldset class="lp-price-mode">
        <legend>السعر الظاهر على الشاشة</legend>
        <?php foreach ($priceLabels as $value => $label): ?>
          <label class="lp-radio">
            <input type="radio" data-field="price_display" value="<?= h($value) ?>"<?= $value === LocalSettingsStore::PRICE_BOTH ? ' checked' : '' ?>>
            <span><?= h($label) ?></span>
          </label>
        <?php endforeach; ?>
      </fieldset>
      <p class="lp-card__hint">المستودعات الخاصة بهذا الفرع. اتركها فارغة لعرض كل المستودعات.</p>
      <div class="lp-store-list">
        <?php foreach ($stores as $store): ?>
          <label class="lp-check">
            <input type="checkbox" data-field="store" value="<?= h($store['guid']) ?>">
            <span><?= h($store['name']) ?></span>
          </label>
        <?php endforeach; ?>
      </div>
      <p class="lp-branch__link">احفظ الإعدادات ليظهر رابط شاشة هذا الفرع.</p>
    </article>
  </template>

  <p class="lp-path" dir="ltr"><?= h($settingsPath) ?></p>
  <script>
    (function () {
      const list = document.getElementById('branch-list');
      const template = document.getElementById('branch-template');
      const addBtn = document.getElementById('add-branch-btn');
      if (!list || !template || !addBtn) return;

      function nextIndex() {
        return list.querySelectorAll('[data-branch-card]').length;
      }

      function reindex() {
        list.querySelectorAll('[data-branch-card]').forEach((card, index) => {
          card.querySelectorAll('[name]').forEach((el) => {
            el.name = el.name.replace(/branches\[\d+]/, 'branches[' + index + ']');
          });
        });
      }

      function bindRemove(card) {
        card.querySelector('[data-remove-branch]')?.addEventListener('click', () => {
          if (list.querySelectorAll('[data-branch-card]').length <= 1) {
            alert('يجب الإبقاء على فرع واحد على الأقل.');
            return;
          }
          card.remove();
          reindex();
        });
      }

      list.querySelectorAll('[data-branch-card]').forEach(bindRemove);

      addBtn.addEventListener('click', () => {
        const index = nextIndex();
        const card = template.content.firstElementChild.cloneNode(true);
        const id = 'branch-' + Date.now().toString(36);
        card.querySelector('[data-field="id"]').name = 'branches[' + index + '][id]';
        card.querySelector('[data-field="id"]').value = id;
        const name = card.querySelector('[data-field="name"]');
        name.name = 'branches[' + index + '][name]';
        name.value = 'فرع ' + (index + 1);
        card.querySelectorAll('[data-field="price_display"]').forEach((input) => {
          input.name = 'branches[' + index + '][price_display]';
        });
        card.querySelectorAll('[data-field="store"]').forEach((input) => {
          input.name = 'branches[' + index + '][store_guids][]';
        });
        list.appendChild(card);
        bindRemove(card);
        name.focus();
      });
    })();

    (function () {
      const rows = document.querySelectorAll('[data-font-row]');
      const resetBtn = document.getElementById('reset-fonts-btn');
      const stacks = {
        '': '',
        'Cairo': '"Cairo", Tahoma, sans-serif',
        'Noto Sans Arabic': '"Noto Sans Arabic", Tahoma, sans-serif',
        'Courier New': '"Courier New", ui-monospace, monospace'
      };

      function preview(row) {
        const sample = row.querySelector('[data-font-sample]');
        const family = row.querySelector('[data-font-family]')?.value || '';
        const size = row.querySelector('[data-font-size]')?.value || '';
        if (!sample) return;
        sample.style.fontFamily = family ? (stacks[family] || ('"' + family + '", Tahoma, sans-serif')) : '';
        sample.style.fontSize = size ? (size + 'px') : '';
      }

      rows.forEach((row) => {
        row.querySelector('[data-font-family]')?.addEventListener('change', () => preview(row));
        row.querySelector('[data-font-size]')?.addEventListener('input', () => preview(row));
      });

      resetBtn?.addEventListener('click', () => {
        rows.forEach((row) => {
          const family = row.querySelector('[data-font-family]');
          const size = row.querySelector('[data-font-size]');
          if (family) family.value = '';
          if (size) size.value = '';
          preview(row);
        });
      });
    })();
  </script>
</body>
</html>
