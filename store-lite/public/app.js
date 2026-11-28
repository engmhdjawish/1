(() => {
  const CART_KEY = 'jawish-store-lite-cart-v1';
  const state = {
    page: 1,
    pageSize: 24,
    totalCount: 0,
    totalPages: 1,
    keyword: '',
    sort: 'number:asc',
    filters: {
      materialTypes: [],
      manufacturers: [],
      ageCategories: [],
      sizeRanges: [],
      countryOfOrigins: [],
    },
    facets: {},
    items: [],
    cart: loadCart(),
    siteName: 'متجر محلي',
    loading: false,
  };

  const els = {
    siteName: document.getElementById('siteName'),
    keyword: document.getElementById('keyword'),
    sort: document.getElementById('sort'),
    availableOnly: document.getElementById('availableOnly'),
    facets: document.getElementById('facets'),
    grid: document.getElementById('grid'),
    status: document.getElementById('status'),
    error: document.getElementById('error'),
    summary: document.getElementById('summary'),
    pager: document.getElementById('pager'),
    cartCount: document.getElementById('cartCount'),
    cartBtn: document.getElementById('cartBtn'),
    drawer: document.getElementById('drawer'),
    backdrop: document.getElementById('backdrop'),
    cartList: document.getElementById('cartList'),
    cartTotal: document.getElementById('cartTotal'),
    clearCart: document.getElementById('clearCart'),
    closeCart: document.getElementById('closeCart'),
    searchBtn: document.getElementById('searchBtn'),
    resetBtn: document.getElementById('resetBtn'),
  };

  function loadCart() {
    try {
      const raw = localStorage.getItem(CART_KEY);
      const parsed = raw ? JSON.parse(raw) : [];
      return Array.isArray(parsed) ? parsed : [];
    } catch {
      return [];
    }
  }

  function saveCart() {
    localStorage.setItem(CART_KEY, JSON.stringify(state.cart));
    renderCartChrome();
  }

  function money(value) {
    const n = Number(value);
    if (!Number.isFinite(n)) return '—';
    return n.toLocaleString('ar-SY', { maximumFractionDigits: 0 }) + ' ل.س';
  }

  function imgUrl(guid) {
    if (!guid) return '';
    return `api.php?action=image&guid=${encodeURIComponent(guid)}&thumb=1`;
  }

  function queryFromState() {
    const q = {
      page: String(state.page),
      pageSize: String(state.pageSize),
      sort: state.sort,
      includeResultFilters: 'true',
      includeTotalCount: 'true',
    };
    if (state.keyword) q.keyword = state.keyword;
    if (els.availableOnly.checked) q.isAvailable = 'true';
    for (const [key, values] of Object.entries(state.filters)) {
      if (values.length) q[key] = values.join(',');
    }
    return q;
  }

  async function api(action, params = {}) {
    const url = new URL('api.php', window.location.href);
    url.searchParams.set('action', action);
    for (const [k, v] of Object.entries(params)) {
      if (v !== undefined && v !== null && v !== '') url.searchParams.set(k, String(v));
    }
    const res = await fetch(url.toString(), { headers: { Accept: 'application/json' } });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || `HTTP ${res.status}`);
    return data;
  }

  function setError(msg) {
    els.error.hidden = !msg;
    els.error.textContent = msg || '';
  }

  function setStatus(msg) {
    els.status.hidden = !msg;
    els.status.textContent = msg || '';
  }

  function renderFacets() {
    const groups = [
      ['materialTypes', 'النوع'],
      ['ageCategories', 'الفئة العمرية'],
      ['manufacturers', 'الشركة'],
      ['sizeRanges', 'المقاس'],
      ['countryOfOrigins', 'المنشأ'],
    ];
    els.facets.innerHTML = groups.map(([key, label]) => {
      const list = normalizeFacetList(state.facets[key] || state.facets[cap(key)] || []);
      if (!list.length) return '';
      const chips = list.slice(0, 40).map((item) => {
        const value = item.value ?? item.Value ?? '';
        const count = item.count ?? item.Count ?? '';
        const on = state.filters[key].includes(value);
        return `<button type="button" class="chip ${on ? 'is-on' : ''}" data-facet="${key}" data-value="${escapeAttr(value)}">${escapeHtml(value)}${count !== '' ? ` (${count})` : ''}</button>`;
      }).join('');
      return `<div class="field"><label>${label}</label><div class="chip-list">${chips}</div></div>`;
    }).join('');
  }

  function cap(key) {
    return key.charAt(0).toUpperCase() + key.slice(1);
  }

  function normalizeFacetList(list) {
    if (!Array.isArray(list)) return [];
    return list.map((item) => {
      if (typeof item === 'string') return { value: item, count: '' };
      return item;
    }).filter((item) => (item.value ?? item.Value ?? '') !== '');
  }

  function renderGrid() {
    if (!state.items.length) {
      els.grid.innerHTML = '<div class="empty-cart">لا توجد نتائج.</div>';
      return;
    }
    els.grid.innerHTML = state.items.map((item) => {
      const guid = item.materialGuid || item.MaterialGuid || '';
      const name = item.name || item.Name || 'بدون اسم';
      const code = item.materialCode || item.MaterialCode || '';
      const qty = item.warehouseQuantity ?? item.WarehouseQuantity;
      const price = item.unitSalePriceSyp ?? item.UnitSalePriceSyp;
      const imageGuid = item.productImageGuid || item.ProductImageGuid || '';
      const img = imgUrl(imageGuid);
      return `<article class="card" data-guid="${escapeAttr(guid)}">
        <div class="card-media">${img ? `<img src="${img}" alt="" loading="lazy" onerror="this.replaceWith(Object.assign(document.createElement('div'),{className:'empty',textContent:'بلا صورة'}))">` : `<div class="empty">بلا صورة</div>`}</div>
        <div class="card-body">
          <h3>${escapeHtml(name)}</h3>
          <div class="meta">${escapeHtml(code)}</div>
          <div class="price">${money(price)}</div>
          <div class="qty">الكمية: ${qty == null ? '—' : Number(qty)}</div>
          <div class="card-actions">
            <button type="button" class="primary" data-add="${escapeAttr(guid)}">أضف للسلة</button>
          </div>
        </div>
      </article>`;
    }).join('');
  }

  function renderPager() {
    els.summary.textContent = `الصفحة ${state.page} من ${state.totalPages} · ${state.totalCount} صنف`;
    els.pager.innerHTML = `
      <button type="button" class="ghost" data-page="prev" ${state.page <= 1 ? 'disabled' : ''}>السابق</button>
      <button type="button" class="ghost" data-page="next" ${state.page >= state.totalPages ? 'disabled' : ''}>التالي</button>
    `;
  }

  function renderCartChrome() {
    const count = state.cart.reduce((sum, row) => sum + Number(row.qty || 0), 0);
    els.cartCount.textContent = String(count);
    const total = state.cart.reduce((sum, row) => sum + Number(row.qty || 0) * Number(row.price || 0), 0);
    els.cartTotal.textContent = money(total);
    if (!state.cart.length) {
      els.cartList.innerHTML = '<div class="empty-cart">السلة فارغة</div>';
      return;
    }
    els.cartList.innerHTML = state.cart.map((row) => {
      const img = imgUrl(row.imageGuid);
      return `<div class="cart-item" data-guid="${escapeAttr(row.guid)}">
        ${img ? `<img src="${img}" alt="">` : `<div class="ph">بلا صورة</div>`}
        <div>
          <strong>${escapeHtml(row.name)}</strong>
          <div class="meta">${money(row.price)}</div>
          <div class="qty-ctrl">
            <button type="button" data-cart-dec="${escapeAttr(row.guid)}">−</button>
            <span>${row.qty}</span>
            <button type="button" data-cart-inc="${escapeAttr(row.guid)}">+</button>
          </div>
        </div>
        <button type="button" class="ghost" data-cart-remove="${escapeAttr(row.guid)}">حذف</button>
      </div>`;
    }).join('');
  }

  function escapeHtml(value) {
    return String(value ?? '')
      .replaceAll('&', '&amp;')
      .replaceAll('<', '&lt;')
      .replaceAll('>', '&gt;')
      .replaceAll('"', '&quot;');
  }

  function escapeAttr(value) {
    return escapeHtml(value).replaceAll("'", '&#39;');
  }

  function findItem(guid) {
    return state.items.find((item) => String(item.materialGuid || item.MaterialGuid) === String(guid));
  }

  function addToCart(guid) {
    const item = findItem(guid);
    if (!item) return;
    const existing = state.cart.find((row) => row.guid === guid);
    if (existing) {
      existing.qty += 1;
    } else {
      state.cart.push({
        guid,
        name: item.name || item.Name || '',
        code: item.materialCode || item.MaterialCode || '',
        price: Number(item.unitSalePriceSyp ?? item.UnitSalePriceSyp ?? 0) || 0,
        imageGuid: item.productImageGuid || item.ProductImageGuid || '',
        qty: 1,
      });
    }
    saveCart();
    openCart();
  }

  function openCart() {
    els.drawer.classList.add('is-open');
    els.backdrop.classList.add('is-open');
  }

  function closeCart() {
    els.drawer.classList.remove('is-open');
    els.backdrop.classList.remove('is-open');
  }

  async function loadMaterials() {
    state.loading = true;
    setError('');
    setStatus('جاري التحميل من أمين…');
    try {
      const data = await api('materials', queryFromState());
      const items = data.items || data.Items || [];
      state.items = Array.isArray(items) ? items : [];
      state.totalCount = Number(data.totalCount ?? data.TotalCount ?? state.items.length) || 0;
      state.page = Number(data.page ?? data.Page ?? state.page) || 1;
      state.pageSize = Number(data.pageSize ?? data.PageSize ?? state.pageSize) || 24;
      state.totalPages = Math.max(1, Math.ceil(state.totalCount / Math.max(1, state.pageSize)));
      const filters = data.resultFilters || data.ResultFilters || {};
      state.facets = {
        materialTypes: filters.materialTypes || filters.MaterialTypes || [],
        manufacturers: filters.manufacturers || filters.Manufacturers || [],
        ageCategories: filters.ageCategories || filters.AgeCategories || [],
        sizeRanges: filters.sizeRanges || filters.SizeRanges || [],
        countryOfOrigins: filters.countryOfOrigins || filters.CountryOfOrigins || [],
      };
      renderFacets();
      renderGrid();
      renderPager();
      setStatus('');
    } catch (err) {
      setStatus('');
      setError(err.message || 'تعذر تحميل المواد');
      els.grid.innerHTML = '';
    } finally {
      state.loading = false;
    }
  }

  async function boot() {
    try {
      const meta = await api('meta');
      state.siteName = meta.siteName || state.siteName;
      state.pageSize = Number(meta.pageSize || state.pageSize) || 24;
      els.siteName.textContent = state.siteName;
    } catch {
      // meta optional
    }
    renderCartChrome();
    await loadMaterials();
  }

  els.searchBtn.addEventListener('click', () => {
    state.keyword = els.keyword.value.trim();
    state.sort = els.sort.value;
    state.page = 1;
    loadMaterials();
  });
  els.keyword.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') els.searchBtn.click();
  });
  els.sort.addEventListener('change', () => {
    state.sort = els.sort.value;
    state.page = 1;
    loadMaterials();
  });
  els.availableOnly.addEventListener('change', () => {
    state.page = 1;
    loadMaterials();
  });
  els.resetBtn.addEventListener('click', () => {
    state.keyword = '';
    els.keyword.value = '';
    state.sort = 'number:asc';
    els.sort.value = 'number:asc';
    els.availableOnly.checked = true;
    state.filters = {
      materialTypes: [],
      manufacturers: [],
      ageCategories: [],
      sizeRanges: [],
      countryOfOrigins: [],
    };
    state.page = 1;
    loadMaterials();
  });
  els.facets.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-facet]');
    if (!btn) return;
    const key = btn.getAttribute('data-facet');
    const value = btn.getAttribute('data-value');
    const list = state.filters[key] || [];
    state.filters[key] = list.includes(value)
      ? list.filter((v) => v !== value)
      : [...list, value];
    state.page = 1;
    loadMaterials();
  });
  els.grid.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-add]');
    if (!btn) return;
    addToCart(btn.getAttribute('data-add'));
  });
  els.pager.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-page]');
    if (!btn || btn.disabled) return;
    if (btn.getAttribute('data-page') === 'prev') state.page = Math.max(1, state.page - 1);
    if (btn.getAttribute('data-page') === 'next') state.page = Math.min(state.totalPages, state.page + 1);
    loadMaterials();
  });
  els.cartBtn.addEventListener('click', openCart);
  els.closeCart.addEventListener('click', closeCart);
  els.backdrop.addEventListener('click', closeCart);
  els.clearCart.addEventListener('click', () => {
    state.cart = [];
    saveCart();
  });
  els.cartList.addEventListener('click', (e) => {
    const rem = e.target.closest('[data-cart-remove]');
    const inc = e.target.closest('[data-cart-inc]');
    const dec = e.target.closest('[data-cart-dec]');
    if (rem) {
      state.cart = state.cart.filter((row) => row.guid !== rem.getAttribute('data-cart-remove'));
      saveCart();
      return;
    }
    if (inc) {
      const row = state.cart.find((r) => r.guid === inc.getAttribute('data-cart-inc'));
      if (row) row.qty += 1;
      saveCart();
      return;
    }
    if (dec) {
      const guid = dec.getAttribute('data-cart-dec');
      const row = state.cart.find((r) => r.guid === guid);
      if (!row) return;
      row.qty -= 1;
      if (row.qty <= 0) state.cart = state.cart.filter((r) => r.guid !== guid);
      saveCart();
    }
  });

  boot();
})();
