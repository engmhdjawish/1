<?php

declare(strict_types=1);

/**
 * Branch warehouses and price display for the in-store price checker.
 *
 * @var list<array<string, mixed>> $branches
 * @var array<string, mixed> $materialFilterOptions
 * @var string $publicUrl
 */

require __DIR__ . '/token-picker.php';

$storeOptionObjects = [];
foreach ($materialFilterOptions['stores'] ?? [] as $store) {
    if (!is_array($store)) {
        continue;
    }
    $guid = trim((string) ($store['guid'] ?? $store['Guid'] ?? ''));
    if ($guid === '') {
        continue;
    }
    $storeOptionObjects[] = [
        'value' => $guid,
        'label' => trim((string) ($store['name'] ?? $store['Name'] ?? '')) ?: $guid,
    ];
}

$priceOptions = [
    'both' => 'سوري ودولار',
    'syp' => 'سوري فقط',
    'usd' => 'دولار فقط',
];
?>
<form method="post" class="bg-white border border-border-subtle rounded-2xl p-5 space-y-4 mb-6" id="price-checker-branches-form">
  <input type="hidden" name="action" value="save_branches">
  <div class="flex flex-wrap items-start justify-between gap-3">
    <div>
      <h2 class="text-lg font-extrabold text-slate-900">فروع المتجر</h2>
      <p class="text-sm text-text-muted mt-1 max-w-3xl">
        كل فرع له مستودعاته، ويختار السعر الظاهر على شاشته: سوري أو دولار أو الاثنين.
        شاشة الفرع تُعرف من عناوين IP الخاصة به.
      </p>
    </div>
    <button type="button" id="add-price-checker-branch" class="h-10 px-4 rounded-xl border border-border-subtle bg-white text-sm font-bold text-slate-700 hover:bg-slate-50">
      إضافة فرع
    </button>
  </div>

  <div id="price-checker-branch-list" class="space-y-4">
    <?php foreach ($branches as $index => $branch): ?>
      <?php
        $slug = (string) ($branch['slug'] ?? '');
        $selectedStores = array_map('strval', is_array($branch['store_guids'] ?? null) ? $branch['store_guids'] : []);
        $previewUrl = rtrim($publicUrl, '/') . ($slug !== '' ? ('?branch=' . rawurlencode($slug)) : '');
        $priceDisplay = (string) ($branch['price_display'] ?? 'both');
      ?>
      <article class="rounded-2xl border border-border-subtle p-4 space-y-3" data-branch-card>
        <input type="hidden" name="branches[<?= (int) $index ?>][id]" value="<?= h((string) ($branch['id'] ?? '')) ?>">
        <input type="hidden" name="branches[<?= (int) $index ?>][slug]" value="<?= h($slug) ?>">
        <div class="flex flex-wrap items-end justify-between gap-3">
          <label class="block text-sm font-bold text-slate-800 flex-1 min-w-[14rem]">
            اسم الفرع
            <input name="branches[<?= (int) $index ?>][name_ar]" value="<?= h((string) ($branch['name_ar'] ?? '')) ?>" maxlength="120" required class="mt-1 h-11 w-full rounded-xl border border-border-subtle px-4 text-sm">
          </label>
          <label class="flex items-center gap-2 text-sm font-bold text-slate-800">
            <input type="checkbox" name="branches[<?= (int) $index ?>][enabled]" value="1" <?= !empty($branch['enabled']) ? 'checked' : '' ?>>
            مفعّل
          </label>
          <button type="button" class="h-10 px-3 rounded-xl border border-border-subtle text-sm font-bold text-slate-700" data-remove-branch>حذف</button>
        </div>

        <fieldset>
          <legend class="text-sm font-bold text-slate-800 mb-2">السعر الظاهر</legend>
          <div class="flex flex-wrap gap-3">
            <?php foreach ($priceOptions as $value => $label): ?>
              <label class="flex items-center gap-2 text-sm font-bold text-slate-700">
                <input type="radio" name="branches[<?= (int) $index ?>][price_display]" value="<?= h($value) ?>" <?= $priceDisplay === $value ? 'checked' : '' ?>>
                <?= h($label) ?>
              </label>
            <?php endforeach; ?>
          </div>
        </fieldset>

        <label class="block text-sm font-bold text-slate-800">
          عناوين IP لهذا الفرع
          <textarea name="branches[<?= (int) $index ?>][allowed_ips]" rows="3" dir="ltr" class="mt-1 w-full rounded-xl border border-border-subtle px-4 py-3 text-sm font-mono" placeholder="203.0.113.45"><?= h((string) ($branch['allowed_ips'] ?? '')) ?></textarea>
        </label>

        <div>
          <?php $renderTokenPicker('مستودعات الفرع', 'branches[' . (int) $index . '][store_guids][]', $storeOptionObjects, $selectedStores, 'pc-branch-stores-' . (int) $index, false, false, false, 4); ?>
          <p class="text-xs text-text-muted mt-1">اتركها فارغة لعرض كمية كل المستودعات. الكمية على الشاشة تُحسب من المستودعات المحددة فقط.</p>
        </div>

        <?php if ($slug !== ''): ?>
          <p class="text-xs text-text-muted">معاينة من عنوان مسموح: <a class="font-mono text-primary" dir="ltr" href="<?= h($previewUrl) ?>" target="_blank" rel="noopener"><?= h($previewUrl) ?></a></p>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
  </div>

  <?php if ($branches === []): ?>
    <p class="text-sm text-text-muted" id="price-checker-branch-empty">لا توجد فروع بعد. أضف فرعين، وحدّد مستودعات كل فرع والسعر الذي يظهر فيه.</p>
  <?php endif; ?>

  <button type="submit" class="h-11 px-6 rounded-xl bg-primary text-white text-sm font-extrabold hover:bg-primary/90">حفظ الفروع</button>
</form>

<template id="price-checker-branch-template">
  <article class="rounded-2xl border border-border-subtle p-4 space-y-3" data-branch-card>
    <input type="hidden" data-field="id" value="">
    <input type="hidden" data-field="slug" value="">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <label class="block text-sm font-bold text-slate-800 flex-1 min-w-[14rem]">
        اسم الفرع
        <input data-field="name_ar" maxlength="120" required class="mt-1 h-11 w-full rounded-xl border border-border-subtle px-4 text-sm">
      </label>
      <label class="flex items-center gap-2 text-sm font-bold text-slate-800">
        <input type="checkbox" data-field="enabled" value="1" checked>
        مفعّل
      </label>
      <button type="button" class="h-10 px-3 rounded-xl border border-border-subtle text-sm font-bold text-slate-700" data-remove-branch>حذف</button>
    </div>
    <fieldset>
      <legend class="text-sm font-bold text-slate-800 mb-2">السعر الظاهر</legend>
      <div class="flex flex-wrap gap-3">
        <?php foreach ($priceOptions as $value => $label): ?>
          <label class="flex items-center gap-2 text-sm font-bold text-slate-700">
            <input type="radio" data-field="price_display" value="<?= h($value) ?>" <?= $value === 'both' ? 'checked' : '' ?>>
            <?= h($label) ?>
          </label>
        <?php endforeach; ?>
      </div>
    </fieldset>
    <label class="block text-sm font-bold text-slate-800">
      عناوين IP لهذا الفرع
      <textarea data-field="allowed_ips" rows="3" dir="ltr" class="mt-1 w-full rounded-xl border border-border-subtle px-4 py-3 text-sm font-mono" placeholder="203.0.113.45"></textarea>
    </label>
    <div>
      <span class="text-text-muted block mb-1 text-sm">مستودعات الفرع</span>
      <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
        <?php foreach ($storeOptionObjects as $store): ?>
          <label class="flex items-center gap-2 text-sm">
            <input type="checkbox" data-field="store" value="<?= h((string) $store['value']) ?>">
            <span><?= h((string) $store['label']) ?></span>
          </label>
        <?php endforeach; ?>
      </div>
      <?php if ($storeOptionObjects === []): ?>
        <p class="text-xs text-text-muted">تعذر جلب المستودعات الآن. يمكن حفظ الفرع ثم إعادة فتح الصفحة.</p>
      <?php endif; ?>
    </div>
  </article>
</template>

<script>
  (function () {
    const list = document.getElementById('price-checker-branch-list');
    const template = document.getElementById('price-checker-branch-template');
    const addBtn = document.getElementById('add-price-checker-branch');
    const empty = document.getElementById('price-checker-branch-empty');
    if (!list || !template || !addBtn) return;

    function reindex() {
      list.querySelectorAll('[data-branch-card]').forEach((card, index) => {
        card.querySelectorAll('[name]').forEach((el) => {
          el.name = el.name.replace(/branches\[\d+]/, 'branches[' + index + ']');
        });
      });
      if (empty) empty.hidden = list.querySelectorAll('[data-branch-card]').length > 0;
    }

    function bindRemove(card) {
      card.querySelector('[data-remove-branch]')?.addEventListener('click', () => {
        card.remove();
        reindex();
      });
    }

    list.querySelectorAll('[data-branch-card]').forEach(bindRemove);

    addBtn.addEventListener('click', () => {
      const index = list.querySelectorAll('[data-branch-card]').length;
      const card = template.content.firstElementChild.cloneNode(true);
      const slug = 'branch-' + (index + 1);
      card.querySelector('[data-field="id"]').name = 'branches[' + index + '][id]';
      card.querySelector('[data-field="slug"]').name = 'branches[' + index + '][slug]';
      card.querySelector('[data-field="slug"]').value = slug;
      const name = card.querySelector('[data-field="name_ar"]');
      name.name = 'branches[' + index + '][name_ar]';
      name.value = 'فرع ' + (index + 1);
      card.querySelector('[data-field="enabled"]').name = 'branches[' + index + '][enabled]';
      card.querySelectorAll('[data-field="price_display"]').forEach((input) => {
        input.name = 'branches[' + index + '][price_display]';
      });
      card.querySelector('[data-field="allowed_ips"]').name = 'branches[' + index + '][allowed_ips]';
      card.querySelectorAll('[data-field="store"]').forEach((input) => {
        input.name = 'branches[' + index + '][store_guids][]';
      });
      list.appendChild(card);
      bindRemove(card);
      reindex();
      name.focus();
    });
  })();
</script>
