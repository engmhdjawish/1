(function () {
  'use strict';

  const CART_KEY = 'light-portal-cart-v1';
  const DENSITY_KEY = 'se-density';

  const state = {
    filters: readFiltersFromUrl(),
    catalog: null,
    loading: false,
  };

  const els = {
    live: document.querySelector('[data-lp-live]'),
    grid: document.querySelector('[data-lp-grid]'),
    filters: document.querySelector('[data-lp-filters]'),
    chips: document.querySelector('[data-lp-chips]'),
    count: document.querySelector('[data-lp-count]'),
    empty: document.querySelector('[data-lp-empty]'),
    pager: document.querySelector('[data-lp-pager]'),
    search: document.querySelector('[data-lp-search]'),
    mode: document.querySelector('[data-lp-mode]'),
    drawer: document.querySelector('[data-lp-drawer]'),
    cartBody: document.querySelector('[data-lp-cart-body]'),
  };

  function readFiltersFromUrl() {
    const params = new URLSearchParams(window.location.search);
    const list = (key) => params.getAll(key + '[]').concat(params.getAll(key)).filter(Boolean);
    return {
      q: (params.get('q') || '').trim(),
      page: Math.max(1, parseInt(params.get('page') || '1', 10) || 1),
      sort: params.get('sort') || 'number:asc',
      isAvailable: params.get('isAvailable') || '',
      materialTypes: list('materialTypes'),
      manufacturers: list('manufacturers'),
      ageCategories: list('ageCategories'),
      sizeRanges: list('sizeRanges'),
      countryOfOrigins: list('countryOfOrigins'),
    };
  }

  function writeUrl() {
    const params = new URLSearchParams();
    if (state.filters.q) params.set('q', state.filters.q);
    if (state.filters.page > 1) params.set('page', String(state.filters.page));
    if (state.filters.sort && state.filters.sort !== 'number:asc') params.set('sort', state.filters.sort);
    if (state.filters.isAvailable) params.set('isAvailable', state.filters.isAvailable);
    ['materialTypes', 'manufacturers', 'ageCategories', 'sizeRanges', 'countryOfOrigins'].forEach((key) => {
      (state.filters[key] || []).forEach((value) => params.append(key + '[]', value));
    });
    const query = params.toString();
    const next = window.location.pathname + (query ? '?' + query : '');
    window.history.replaceState({}, '', next);
  }

  function apiUrl(action, extra) {
    const params = new URLSearchParams();
    params.set('action', action);
    Object.entries(extra || {}).forEach(([key, value]) => {
      if (Array.isArray(value)) {
        value.forEach((item) => {
          if (String(item).trim() !== '') params.append(key + '[]', String(item));
        });
      } else if (value !== null && value !== undefined && String(value) !== '') {
        params.set(key, String(value));
      }
    });
    return 'api.php?' + params.toString();
  }

  async function loadStatus() {
    try {
      const res = await fetch(apiUrl('status'), { credentials: 'same-origin' });
      const data = await res.json();
      if (!els.mode) return;
      els.mode.textContent = data.message || 'كتالوج فقط';
      els.mode.classList.toggle('is-ok', !!data.amine_ok && data.main_portal_ok !== false);
      els.mode.classList.toggle('is-local', data.main_portal_ok === false || !data.amine_ok);
    } catch {
      if (els.mode) {
        els.mode.textContent = 'وضع محلي — تحقق من اتصال الأمين';
        els.mode.classList.add('is-local');
      }
    }
  }

  async function loadCatalog() {
    state.loading = true;
    renderLoading();
    writeUrl();
    try {
      const res = await fetch(apiUrl('catalog', state.filters), { credentials: 'same-origin' });
      state.catalog = await res.json();
    } catch (error) {
      state.catalog = {
        ok: false,
        products: [],
        totalCount: 0,
        apiError: error.message || 'فشل التحميل',
        filters: state.filters,
        resultFilters: {},
        filterOptions: {},
      };
    } finally {
      state.loading = false;
      render();
    }
  }

  function escapeHtml(value) {
    return String(value ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function formatMoney(value, suffix) {
    const num = Number(value || 0);
    if (!Number.isFinite(num) || num <= 0) return '';
    const text = num >= 1000
      ? num.toLocaleString('en-US', { maximumFractionDigits: 0 })
      : num.toLocaleString('en-US', { maximumFractionDigits: 2 });
    return text + (suffix ? ' ' + suffix : '');
  }

  function formatQty(value) {
    const num = Number(value || 0);
    if (!Number.isFinite(num) || num <= 0) return '';
    return num.toLocaleString('en-US', { maximumFractionDigits: 2 });
  }

  function facetOptions(param) {
    const catalog = state.catalog || {};
    const selected = state.filters[param] || [];
    const options = {};
    const sources = [
      (catalog.resultFilters || {})[param] || [],
      (catalog.filterOptions || {})[param] || [],
    ];
    sources.forEach((source) => {
      source.forEach((row) => {
        const value = String(Array.isArray(row) ? '' : (row && typeof row === 'object' ? (row.value || '') : row)).trim();
        if (!value || Object.prototype.hasOwnProperty.call(options, value)) return;
        const count = row && typeof row === 'object' && row.count != null ? Number(row.count) : null;
        options[value] = Number.isFinite(count) ? count : null;
      });
    });
    selected.forEach((value) => {
      if (!Object.prototype.hasOwnProperty.call(options, value)) options[value] = null;
    });
    return options;
  }

  function renderLoading() {
    if (els.grid) {
      els.grid.innerHTML = '<p class="se-notice">جاري تحميل الكتالوج…</p>';
    }
  }

  function renderFilters() {
    if (!els.filters) return;
    const facetMeta = [
      { key: 'ageCategories', label: 'الفئة', icon: 'groups' },
      { key: 'materialTypes', label: 'النوع', icon: 'category' },
      { key: 'sizeRanges', label: 'القياس', icon: 'straighten' },
      { key: 'manufacturers', label: 'الشركة', icon: 'factory' },
      { key: 'countryOfOrigins', label: 'المنشأ', icon: 'public' },
    ];

    const pills = facetMeta.map((facet) => {
      const options = facetOptions(facet.key);
      const values = Object.keys(options);
      if (values.length === 0) return '';
      const selected = state.filters[facet.key] || [];
      const optionsHtml = values.map((value) => {
        const checked = selected.includes(value) ? ' checked' : '';
        const active = selected.includes(value) ? ' is-checked' : '';
        return `<label class="se-opt${active}" data-se-opt="${escapeHtml(value)}">
          <input type="checkbox" data-lp-facet="${escapeHtml(facet.key)}" value="${escapeHtml(value)}"${checked}>
          <span class="se-opt__box" aria-hidden="true"></span>
          <span class="se-opt__text">${escapeHtml(value)}</span>
        </label>`;
      }).join('');
      return `<details class="se-pill${selected.length ? ' is-active' : ''}" data-se-pill data-se-param="${escapeHtml(facet.key)}">
        <summary class="se-pill__summary">
          <span class="material-symbols-outlined se-pill__icon" aria-hidden="true">${facet.icon}</span>
          <span class="se-pill__label">${escapeHtml(facet.label)}</span>
          ${selected.length ? `<span class="se-pill__count">${selected.length}</span>` : ''}
          <span class="material-symbols-outlined se-pill__chev" aria-hidden="true">expand_more</span>
        </summary>
        <div class="se-pop" role="group" aria-label="${escapeHtml(facet.label)}">
          <div class="se-pop__head"><strong>${escapeHtml(facet.label)}</strong>
            <button type="button" class="se-pop__close" data-se-close aria-label="إغلاق">
              <span class="material-symbols-outlined" aria-hidden="true">close</span>
            </button>
          </div>
          <div class="se-pop__list">${optionsHtml}</div>
          <div class="se-pop__foot">
            <button type="button" class="se-btn se-btn--primary" data-lp-apply>عرض النتائج</button>
          </div>
        </div>
      </details>`;
    }).join('');

    const availableOn = state.filters.isAvailable === '1';
    els.filters.innerHTML = `<form class="se-bar" data-se-bar>
      <div class="se-bar__row">
        ${pills}
        <label class="se-toggle${availableOn ? ' is-on' : ''}">
          <input type="checkbox" data-lp-available value="1"${availableOn ? ' checked' : ''}>
          <span class="se-toggle__track" aria-hidden="true"><span class="se-toggle__thumb"></span></span>
          <span>المتوفر فقط</span>
        </label>
        <label class="se-sort">
          <span class="material-symbols-outlined" aria-hidden="true">swap_vert</span>
          <span class="sr-only">ترتيب</span>
          <select data-lp-sort>
            <option value="number:asc"${state.filters.sort === 'number:asc' ? ' selected' : ''}>رقم المادة</option>
            <option value="materialType:asc"${state.filters.sort === 'materialType:asc' ? ' selected' : ''}>النوع</option>
            <option value="manufacturer:asc"${state.filters.sort === 'manufacturer:asc' ? ' selected' : ''}>الشركة</option>
            <option value="unitSalePriceSyp:asc"${state.filters.sort === 'unitSalePriceSyp:asc' ? ' selected' : ''}>السعر من الأقل ل.س</option>
            <option value="unitSalePriceSyp:desc"${state.filters.sort === 'unitSalePriceSyp:desc' ? ' selected' : ''}>السعر من الأعلى ل.س</option>
          </select>
        </label>
      </div>
    </form>`;
  }

  function renderChips() {
    if (!els.chips) return;
    const chips = [];
    if (state.filters.q) chips.push({ key: 'q', value: null, text: state.filters.q, icon: 'search' });
    ['ageCategories', 'materialTypes', 'sizeRanges', 'manufacturers', 'countryOfOrigins'].forEach((key) => {
      (state.filters[key] || []).forEach((value) => chips.push({ key, value, text: value, icon: null }));
    });
    if (state.filters.isAvailable === '1') chips.push({ key: 'isAvailable', value: null, text: 'المتوفر فقط', icon: null });
    if (!chips.length) {
      els.chips.innerHTML = '';
      return;
    }
    els.chips.innerHTML = `<div class="se-chips" aria-label="الاختيارات">
      ${chips.map((chip) => `<button type="button" class="se-chip" data-lp-chip-key="${escapeHtml(chip.key)}" data-lp-chip-value="${escapeHtml(chip.value || '')}">
        ${chip.icon ? `<span class="material-symbols-outlined se-chip__icon" aria-hidden="true">${chip.icon}</span>` : ''}
        <span>${escapeHtml(chip.text)}</span>
        <span class="material-symbols-outlined se-chip__x" aria-hidden="true">close</span>
      </button>`).join('')}
      ${chips.length > 1 ? '<button type="button" class="se-chip se-chip--clear" data-lp-clear-all>مسح الكل</button>' : ''}
    </div>`;
  }

  function renderCards() {
    const products = (state.catalog && state.catalog.products) || [];
    const apiError = state.catalog && state.catalog.apiError;
    if (!products.length) {
      if (els.grid) els.grid.innerHTML = '';
      if (els.empty) {
        els.empty.hidden = false;
        if (apiError) {
          els.empty.innerHTML = `<div class="store-empty-state store-empty-state--maintenance" role="status">
            <span class="material-symbols-outlined store-empty-state__icon" aria-hidden="true">cloud_off</span>
            <strong class="store-empty-state__title">عطل مؤقت</strong>
            <p class="store-empty-state__text">${escapeHtml(apiError)}</p>
          </div>`;
        } else {
          els.empty.innerHTML = `<div class="se-empty" role="status">
            <span class="material-symbols-outlined se-empty__icon" aria-hidden="true">search_off</span>
            <strong class="se-empty__title">لا توجد مواد مطابقة</strong>
          </div>`;
        }
      }
      return;
    }
    if (els.empty) els.empty.hidden = true;
    if (!els.grid) return;

    els.grid.innerHTML = products.map((item) => {
      const unavailable = !item.isAvailable;
      const priceSp = formatMoney(item.unitSalePriceSyp, 'ل.س');
      const priceUsd = formatMoney(item.unitSalePriceUsd, '$');
      const stock = formatQty(item.packagesAvailable);
      const image = item.imageUrl
        ? `<img src="${escapeHtml(item.imageUrl)}" alt="" loading="lazy" class="mif-img">`
        : `<span class="mif-fallback material-symbols-outlined" aria-hidden="true">image</span>`;
      return `<article class="store-product-card${unavailable ? ' store-product-card--soon' : ''}">
        ${unavailable ? `<p class="store-soon-band"><span class="material-symbols-outlined" aria-hidden="true">block</span>غير متوفر</p>` : ''}
        <div class="store-product-card__media">
          ${item.materialType ? `<span class="store-product-card__chip">${escapeHtml(item.materialType)}</span>` : ''}
          ${item.materialCode ? `<span class="store-product-card__code-badge" dir="ltr">${escapeHtml(item.materialCode)}</span>` : ''}
          <span class="material-image-frame material-image-frame--card">${image}</span>
        </div>
        <div class="store-product-card__body">
          <h3 class="store-product-card__title">${escapeHtml(item.name)}</h3>
          ${item.manufacturer ? `<div class="store-product-card__brand">${escapeHtml(item.manufacturer)}</div>` : ''}
          <div class="store-product-card__pack">تعبئة <span class="store-num" dir="ltr">${escapeHtml(formatQty(item.packaging) || '1')}</span> ${escapeHtml(item.primaryUnit)} / ${escapeHtml(item.packageUnit)}</div>
          <div class="store-product-card__price">
            ${priceSp ? `<strong dir="ltr">${escapeHtml(priceSp)}</strong>` : ''}
            ${priceUsd ? `<span dir="ltr">${escapeHtml(priceUsd)}</span>` : ''}
          </div>
          ${stock && !unavailable ? `<div class="store-product-card__stock"><span class="material-symbols-outlined text-sm" aria-hidden="true">inventory</span><span class="store-num" dir="ltr">${escapeHtml(stock)}</span> ${escapeHtml(item.packageUnit)}</div>` : ''}
        </div>
        <div class="store-product-card__footer">
          <button type="button" class="lp-add" data-lp-add="${escapeHtml(item.materialGuid)}" ${unavailable ? 'disabled' : ''}>إضافة للسلة</button>
        </div>
      </article>`;
    }).join('');
  }

  function renderPager() {
    if (!els.pager) return;
    const catalog = state.catalog || {};
    const page = Number(catalog.page || 1);
    const totalPages = Number(catalog.totalPages || 1);
    if (totalPages <= 1) {
      els.pager.hidden = true;
      els.pager.innerHTML = '';
      return;
    }
    els.pager.hidden = false;
    els.pager.innerHTML = `
      <button type="button" data-lp-page="${page - 1}" ${page <= 1 ? 'disabled' : ''}>السابق</button>
      <span>${page} / ${totalPages}</span>
      <button type="button" data-lp-page="${page + 1}" ${page >= totalPages ? 'disabled' : ''}>التالي</button>
    `;
  }

  function renderCount() {
    if (!els.count) return;
    const total = Number((state.catalog && state.catalog.totalCount) || 0);
    els.count.innerHTML = total > 0 ? `<strong>${total}</strong> مادة` : '';
  }

  function render() {
    applyDensity();
    renderFilters();
    renderChips();
    renderCount();
    renderCards();
    renderPager();
    syncSearchInput();
  }

  function syncSearchInput() {
    const input = els.search && els.search.querySelector('input[name="q"]');
    if (input) input.value = state.filters.q || '';
  }

  function applyDensity() {
    const density = window.localStorage?.getItem(DENSITY_KEY) === '2' ? '2' : '1';
    document.documentElement.classList.toggle('se-dense', density === '2');
  }

  function readCart() {
    try {
      const raw = localStorage.getItem(CART_KEY);
      const data = raw ? JSON.parse(raw) : [];
      return Array.isArray(data) ? data : [];
    } catch {
      return [];
    }
  }

  function writeCart(items) {
    localStorage.setItem(CART_KEY, JSON.stringify(items));
    syncCartBadges();
    renderCart();
  }

  function syncCartBadges() {
    const count = readCart().reduce((sum, line) => sum + Number(line.quantity || 0), 0);
    document.querySelectorAll('[data-lp-cart-count]').forEach((node) => {
      node.textContent = String(count);
    });
  }

  function addToCart(guid) {
    const product = ((state.catalog && state.catalog.products) || []).find((row) => row.materialGuid === guid);
    if (!product) return;
    const items = readCart();
    const existing = items.find((line) => line.materialGuid === guid);
    if (existing) {
      existing.quantity = Number(existing.quantity || 0) + 1;
    } else {
      items.push({
        materialGuid: product.materialGuid,
        name: product.name,
        materialCode: product.materialCode,
        packaging: product.packaging,
        primaryUnit: product.primaryUnit,
        packageUnit: product.packageUnit,
        unitSalePriceSyp: product.unitSalePriceSyp,
        unitSalePriceUsd: product.unitSalePriceUsd,
        imageUrl: product.imageUrl,
        quantity: 1,
      });
    }
    writeCart(items);
    openDrawer();
  }

  function bumpCart(guid, delta) {
    const items = readCart()
      .map((line) => {
        if (line.materialGuid !== guid) return line;
        return { ...line, quantity: Math.max(0, Number(line.quantity || 0) + delta) };
      })
      .filter((line) => Number(line.quantity || 0) > 0);
    writeCart(items);
  }

  function renderCart() {
    if (!els.cartBody) return;
    const items = readCart();
    if (!items.length) {
      els.cartBody.innerHTML = '<div class="lp-empty-cart">السلة فارغة — اختر مواداً من الكتالوج.</div>';
      return;
    }
    els.cartBody.innerHTML = items.map((line) => {
      const price = formatMoney(Number(line.unitSalePriceSyp || 0) * Number(line.packaging || 1) * Number(line.quantity || 0), 'ل.س');
      return `<div class="lp-line">
        ${line.imageUrl ? `<img src="${escapeHtml(line.imageUrl)}" alt="">` : '<div></div>'}
        <div>
          <p class="lp-line__title">${escapeHtml(line.name)}</p>
          <p class="lp-line__meta" dir="ltr">${escapeHtml(line.materialCode || '')}</p>
          <p class="lp-line__meta">${escapeHtml(price)}</p>
        </div>
        <div class="lp-line__qty">
          <button type="button" data-lp-bump="${escapeHtml(line.materialGuid)}" data-delta="-1">−</button>
          <strong dir="ltr">${escapeHtml(String(line.quantity || 0))}</strong>
          <button type="button" data-lp-bump="${escapeHtml(line.materialGuid)}" data-delta="1">+</button>
        </div>
      </div>`;
    }).join('');
  }

  function openDrawer() {
    if (!els.drawer) return;
    els.drawer.classList.add('is-open');
    els.drawer.setAttribute('aria-hidden', 'false');
    renderCart();
  }

  function closeDrawer() {
    if (!els.drawer) return;
    els.drawer.classList.remove('is-open');
    els.drawer.setAttribute('aria-hidden', 'true');
  }

  function collectFacetSelections(param) {
    return Array.from(document.querySelectorAll(`[data-lp-facet="${param}"]:checked`)).map((input) => input.value);
  }

  function bindEvents() {
    els.search?.addEventListener('submit', (event) => {
      event.preventDefault();
      const input = els.search.querySelector('input[name="q"]');
      state.filters.q = (input && input.value || '').trim();
      state.filters.page = 1;
      loadCatalog();
    });

    document.addEventListener('click', (event) => {
      const target = event.target instanceof Element ? event.target : null;
      if (!target) return;

      const closeBtn = target.closest('[data-se-close]');
      if (closeBtn) {
        const pill = closeBtn.closest('[data-se-pill]');
        if (pill) pill.open = false;
        return;
      }

      const applyBtn = target.closest('[data-lp-apply]');
      if (applyBtn) {
        const pill = applyBtn.closest('[data-se-pill]');
        const param = pill && pill.getAttribute('data-se-param');
        if (param) {
          state.filters[param] = collectFacetSelections(param);
          state.filters.page = 1;
          loadCatalog();
        }
        return;
      }

      const chip = target.closest('[data-lp-chip-key]');
      if (chip) {
        const key = chip.getAttribute('data-lp-chip-key');
        const value = chip.getAttribute('data-lp-chip-value') || '';
        if (key === 'q' || key === 'isAvailable') {
          state.filters[key] = '';
        } else if (Array.isArray(state.filters[key])) {
          state.filters[key] = state.filters[key].filter((item) => item !== value);
        }
        state.filters.page = 1;
        loadCatalog();
        return;
      }

      if (target.closest('[data-lp-clear-all]')) {
        state.filters = {
          q: '',
          page: 1,
          sort: 'number:asc',
          isAvailable: '',
          materialTypes: [],
          manufacturers: [],
          ageCategories: [],
          sizeRanges: [],
          countryOfOrigins: [],
        };
        loadCatalog();
        return;
      }

      const pageBtn = target.closest('[data-lp-page]');
      if (pageBtn && !pageBtn.hasAttribute('disabled')) {
        state.filters.page = Math.max(1, parseInt(pageBtn.getAttribute('data-lp-page') || '1', 10) || 1);
        loadCatalog();
        window.scrollTo({ top: 0, behavior: 'smooth' });
        return;
      }

      const addBtn = target.closest('[data-lp-add]');
      if (addBtn) {
        addToCart(addBtn.getAttribute('data-lp-add') || '');
        return;
      }

      if (target.closest('[data-lp-cart-open]')) {
        openDrawer();
        return;
      }
      if (target.closest('[data-lp-drawer-close]')) {
        closeDrawer();
        return;
      }
      if (target.closest('[data-lp-cart-clear]')) {
        writeCart([]);
        return;
      }

      const bump = target.closest('[data-lp-bump]');
      if (bump) {
        bumpCart(bump.getAttribute('data-lp-bump') || '', Number(bump.getAttribute('data-delta') || 0));
      }
    });

    document.addEventListener('change', (event) => {
      const target = event.target;
      if (!(target instanceof HTMLElement)) return;
      if (target.matches('[data-lp-available]')) {
        state.filters.isAvailable = target.checked ? '1' : '';
        state.filters.page = 1;
        loadCatalog();
        return;
      }
      if (target.matches('[data-lp-sort]')) {
        state.filters.sort = target.value || 'number:asc';
        state.filters.page = 1;
        loadCatalog();
      }
    });
  }

  bindEvents();
  syncCartBadges();
  renderCart();
  loadStatus();
  loadCatalog();
})();
