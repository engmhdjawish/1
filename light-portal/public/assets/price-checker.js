(function () {
  const cfg = window.PRICE_CHECKER || {};
  const API_URL = cfg.apiUrl || '?action=lookup&barcode=';
  const WARMUP_URL = cfg.warmupUrl || '?action=warmup';
  const PROMO_URL = cfg.promoUrl || '?action=slideshow';
  const STORE_QTY_URL = cfg.storeQtyUrl || '?action=store-quantities&guid=';
  const SEARCH_URL = cfg.searchUrl || '?action=search&q=';
  const LOOKUP_GUID_URL = cfg.lookupGuidUrl || '?action=lookup-guid&guid=';
  const DISPLAY_SECONDS = Number(cfg.displaySeconds || 5);
  const ERROR_SECONDS = Number(cfg.errorSeconds || 5);
  const PROMO_INTERVAL = Number(cfg.promoInterval || 20000);
  const PROMO_SHOW_PRICE = cfg.promoShowPrice !== false;
  const SLIDESHOW_ENABLED = cfg.slideshowEnabled !== false;
  const SHOW_PRODUCT_IMAGE = cfg.showProductImage !== false;
  const PRICE_DISPLAY = cfg.priceDisplay === 'syp' || cfg.priceDisplay === 'usd' ? cfg.priceDisplay : 'both';
  const SHOW_SYP = PRICE_DISPLAY !== 'usd';
  const SHOW_USD = PRICE_DISPLAY !== 'syp';
  const urlParams = new URLSearchParams(location.search);
  const MANUAL_ENTRY = urlParams.has('manual');
  const IS_MOBILE_UI = window.matchMedia('(max-width: 768px)').matches;

  document.documentElement.style.setProperty('--pc-error-seconds', ERROR_SECONDS + 's');
  if (MANUAL_ENTRY) document.body.classList.add('pc-show-manual-entry');

  const states = ['standby', 'product', 'error'];
  let activeState = 'standby';
  let scanBuffer = '';
  let scanResetTimer = null;
  let timerInterval = null;
  let errorTimeout = null;
  let lastBarcode = '';
  let currentMaterial = null;
  let countdownPaused = false;
  let countdownLeft = 0;
  let isLoading = false;
  let searchTimer = 0;
  let oskMode = 'ar';
  let promoItems = [];
  let promoIndex = 0;
  let promoTimer = null;
  let promoPaused = false;
  let promoReloading = false;
  let promoReloadAbort = null;
  let ssBgFlip = false;
  let lookupOverlayTimer = null;
  const promoImageReady = new Set();
  const promoImageLoading = new Map();

  function $(id) { return document.getElementById(id); }

  function setLoading(on) {
    isLoading = on;
    $('loading-overlay')?.classList.toggle('is-hidden', !on);
  }

  function updateClock() {
    const el = $('clock');
    if (!el) return;
    const now = new Date();
    el.textContent = now.toLocaleDateString('ar-SY', { weekday: 'short', day: 'numeric', month: 'short' })
      + '  ' + now.toLocaleTimeString('ar-SY', { hour: '2-digit', minute: '2-digit' });
  }
  updateClock();
  setInterval(updateClock, 30000);

  function setScreensaverBg(url) {
    if (promoPaused || activeState !== 'standby' || !url) return;
    const a = $('ss-bg-a');
    const b = $('ss-bg-b');
    if (!a || !b) return;
    const show = ssBgFlip ? b : a;
    const hide = ssBgFlip ? a : b;
    show.style.backgroundImage = 'url("' + String(url).replace(/"/g, '\\"') + '")';
    hide.classList.remove('is-active');
    show.classList.add('is-active');
    ssBgFlip = !ssBgFlip;
  }

  function updatePromoVisibility() {
    const show = SLIDESHOW_ENABLED && activeState === 'standby' && promoItems.length > 0 && !promoPaused;
    $('ss-screensaver')?.classList.toggle('has-promo', show);
  }

  function pausePromo() {
    promoPaused = true;
    if (promoTimer) { clearInterval(promoTimer); promoTimer = null; }
    if (promoReloadAbort) { promoReloadAbort.abort(); promoReloadAbort = null; }
    const img = $('promo-image');
    if (img) { img.onload = null; img.onerror = null; }
    promoImageLoading.clear();
    updatePromoVisibility();
  }

  function resumePromo() {
    if (!SLIDESHOW_ENABLED || activeState !== 'standby') return;
    promoPaused = false;
    updatePromoVisibility();
    if (promoItems.length > 0) {
      showPromoItem(promoIndex);
      startPromoRotation();
    } else {
      initPromo(false);
    }
  }

  function showState(name) {
    if (errorTimeout) { clearTimeout(errorTimeout); errorTimeout = null; }
    if (name !== 'standby') pausePromo();
    activeState = name;
    states.forEach((s) => {
      const el = $('state-' + s);
      if (!el) return;
      const show = s === name;
      el.classList.toggle('hidden-state', !show);
      el.classList.toggle('is-hidden', !show);
    });
    if (name !== 'standby') updateScanPreview('');
    if (name === 'standby') {
      resumePromo();
      clearBarcodeInput();
    } else {
      updatePromoVisibility();
    }
  }

  function clearBarcodeInput() {
    const input = $('barcode-input');
    if (input) input.value = '';
  }

  function submitBarcode(code) {
    const trimmed = String(code || '').trim();
    if (!trimmed || isLoading) return;
    clearBarcodeInput();
    scanBuffer = '';
    updateScanPreview('');
    // مسح نفس الباركود مرتين أثناء عرض المنتج → إظهار المخزون فقط
    if (activeState === 'product' && currentMaterial && trimmed === lastBarcode) {
      revealStock();
      return;
    }
    if (activeState === 'product') clearInterval(timerInterval);
    loadByBarcode(trimmed);
  }

  function hideStock() {
    const card = $('product-stock-card');
    if (card) card.hidden = true;
  }

  function revealStock() {
    const card = $('product-stock-card');
    if (card) card.hidden = false;
  }

  function updateScanPreview(v) {
    const el = $('scan-preview');
    if (!el) return;
    el.textContent = v || '...';
    el.classList.toggle('opacity-0', !v);
    el.classList.toggle('opacity-100', !!v);
  }

  function formatNumber(v, d) {
    return Number(v || 0).toLocaleString('en-US', { minimumFractionDigits: d, maximumFractionDigits: d });
  }

  function setOldPrice(el, value, formatter, show) {
    if (!el) return;
    if (!show) {
      el.classList.add('hidden');
      el.textContent = '';
      return;
    }
    el.textContent = formatter(value);
    el.classList.remove('hidden');
  }

  function setOfferChrome(m, perBox) {
    const hasOffer = !!m.hasOffer;
    $('state-product')?.classList.toggle('pc-product--offer', hasOffer);
    $('product-offer-strip')?.classList.toggle('hidden', !hasOffer);
    $('price-card-sp')?.classList.toggle('pc-price-card--offer', hasOffer);
    $('price-card-usd')?.classList.toggle('pc-price-card--offer', hasOffer);

    if (!hasOffer) {
      ['price-sp-unit-old', 'price-sp-box-old', 'price-usd-unit-old', 'price-usd-box-old'].forEach((id) => {
        const el = $(id);
        if (el) {
          el.classList.add('hidden');
          el.textContent = '';
        }
      });
      $('product-offer-discount')?.classList.add('hidden');
      return;
    }

    const badgeEl = $('product-offer-badge');
    if (badgeEl) badgeEl.textContent = m.offerBadge || 'عرض خاص';
    const titleEl = $('product-offer-title');
    if (titleEl) titleEl.textContent = m.offerTitle || '';

    const unitSp = Number(m.salePrice_SP || 0);
    const unitUsd = Number(m.salePrice_Usd || 0);
    const oldUnitSp = Number(m.originalSalePrice_SP || 0);
    const oldUnitUsd = Number(m.originalSalePrice_Usd || 0);
    const boxSp = unitSp * perBox;
    const boxUsd = unitUsd * perBox;
    const oldBoxSp = Number(m.originalBoxSalePrice_SP || oldUnitSp * perBox);
    const oldBoxUsd = Number(m.originalBoxSalePrice_Usd || oldUnitUsd * perBox);

    let discountValue = Number(m.discountPercent || 0);
    if (discountValue <= 0) {
      const candidates = [];
      if (oldUnitSp > unitSp + 0.01 && oldUnitSp > 0) candidates.push(Math.round((1 - unitSp / oldUnitSp) * 100));
      if (oldUnitUsd > unitUsd + 0.0001 && oldUnitUsd > 0) candidates.push(Math.round((1 - unitUsd / oldUnitUsd) * 100));
      discountValue = candidates.length ? Math.max(...candidates) : 0;
    }

    const discountEl = $('product-offer-discount');
    if (discountEl) {
      if (discountValue > 0) {
        discountEl.textContent = '-' + discountValue + '%';
        discountEl.classList.remove('hidden');
      } else {
        discountEl.classList.add('hidden');
      }
    }

    setOldPrice($('price-sp-unit-old'), oldUnitSp, (v) => formatNumber(v, 0) + ' ل.س', oldUnitSp > unitSp + 0.01);
    setOldPrice($('price-sp-box-old'), oldBoxSp, (v) => formatNumber(v, 0) + ' ل.س', oldBoxSp > boxSp + 0.01);
    setOldPrice($('price-usd-unit-old'), oldUnitUsd, (v) => '$' + formatNumber(v, 2), oldUnitUsd > unitUsd + 0.0001);
    setOldPrice($('price-usd-box-old'), oldBoxUsd, (v) => '$' + formatNumber(v, 2), oldBoxUsd > boxUsd + 0.0001);
  }

  function setProductImage(m) {
    const panel = $('product-image-panel');
    const img = $('product-image');
    const empty = $('product-image-empty');
    const layout = $('product-result-layout');
    const show = SHOW_PRODUCT_IMAGE && (m?.showImage !== false);
    layout?.classList.toggle('pc-result-layout--no-image', !show);
    panel?.classList.toggle('hidden', !show);
    if (!show || !img) return;

    const url = String(m.imageUrl || '').trim();
    img.onload = () => {
      img.classList.remove('is-empty');
      empty?.classList.remove('is-visible');
    };
    img.onerror = () => {
      img.removeAttribute('src');
      img.classList.add('is-empty');
      empty?.classList.add('is-visible');
    };
    if (!url) {
      img.removeAttribute('src');
      img.classList.add('is-empty');
      empty?.classList.add('is-visible');
      return;
    }
    img.alt = m.name || '';
    img.src = url;
  }

  function updateProductUI(m, barcode) {
    currentMaterial = m || null;
    const qty = Number(m.availableQuantity ?? m.availableQunatity ?? 0);
    const perBox = Number(m.pcsPerBox || 1);
    const unitSp = Number(m.salePrice_SP || 0);
    const unitUsd = Number(m.salePrice_Usd || 0);
    const name = m.name || 'معلومات المنتج';
    const nameEl = $('product-badge-name');
    if (nameEl) {
      nameEl.textContent = name;
      nameEl.classList.remove('pc-product-name--pending');
      nameEl.classList.toggle('pc-product-name--long', name.length > 40);
    }
    const barcodeEl = $('product-barcode');
    if (barcodeEl) {
      const code = m.materialCode || barcode || '';
      barcodeEl.textContent = [barcode, code].filter(Boolean).filter((v, i, a) => a.indexOf(v) === i).join(' · ');
    }
    const infoBtn = $('product-info-btn');
    if (infoBtn) infoBtn.hidden = !m.materialGuid;
    hideStock();
    setProductImage(m);
    const spUnit = $('price-sp-unit');
    if (spUnit) spUnit.textContent = formatNumber(unitSp, 0);
    const spBox = $('price-sp-box');
    if (spBox) spBox.textContent = formatNumber(unitSp * perBox, 0) + ' ل.س';
    const usdUnit = $('price-usd-unit');
    if (usdUnit) usdUnit.textContent = '$' + formatNumber(unitUsd, 2);
    const usdBox = $('price-usd-box');
    if (usdBox) usdBox.textContent = '$' + formatNumber(unitUsd * perBox, 2);
    setOfferChrome(m, perBox);
    const pcsBox = $('pcs-per-box');
    if (pcsBox) pcsBox.textContent = perBox + ' قطعة';
    const qtyEl = $('available-qty');
    if (qtyEl) {
      if (perBox > 1) {
        const boxes = Math.floor(qty / perBox);
        const pieces = qty % perBox;
        const out = [];
        if (boxes > 0) out.push(boxes + ' طرد');
        if (pieces > 0) out.push(pieces + ' قطعة');
        qtyEl.textContent = out.length ? out.join(' + ') : '0';
      } else {
        qtyEl.textContent = formatNumber(qty, 0) + ' قطعة';
      }
    }
  }

  function startProductCountdown(sec) {
    clearInterval(timerInterval);
    countdownPaused = false;
    countdownLeft = sec;
    const bar = $('product-progress-bar');
    if (bar) {
      bar.style.transition = 'none';
      bar.style.width = '100%';
      requestAnimationFrame(() => requestAnimationFrame(() => {
        bar.style.transition = 'width ' + sec + 's linear';
        bar.style.width = '0%';
      }));
    }
    timerInterval = setInterval(() => {
      if (countdownPaused) return;
      if (--countdownLeft <= 0) {
        clearInterval(timerInterval);
        closeWarehouseModal();
        showState('standby');
      }
    }, 1000);
  }

  function pauseCountdown() {
    countdownPaused = true;
    const bar = $('product-progress-bar');
    if (bar) {
      const computed = getComputedStyle(bar).width;
      bar.style.transition = 'none';
      bar.style.width = computed;
    }
  }

  function resumeCountdown() {
    if (activeState !== 'product') return;
    countdownPaused = false;
    const bar = $('product-progress-bar');
    if (bar && countdownLeft > 0) {
      requestAnimationFrame(() => requestAnimationFrame(() => {
        bar.style.transition = 'width ' + countdownLeft + 's linear';
        bar.style.width = '0%';
      }));
    }
  }

  function openWarehouseModal() {
    const modal = $('warehouse-modal');
    if (!modal || !currentMaterial?.materialGuid) return;
    revealStock();
    pauseCountdown();
    modal.hidden = false;
    modal.classList.remove('is-hidden');
    modal.setAttribute('aria-hidden', 'false');
    const sub = $('warehouse-modal-subtitle');
    if (sub) sub.textContent = currentMaterial.name || '';
    const body = $('warehouse-modal-body');
    if (body) body.innerHTML = '<p class="pc-modal__loading">جاري التحميل…</p>';
    loadWarehouseQuantities(currentMaterial.materialGuid);
  }

  function closeWarehouseModal() {
    const modal = $('warehouse-modal');
    if (!modal) return;
    modal.hidden = true;
    modal.classList.add('is-hidden');
    modal.setAttribute('aria-hidden', 'true');
    if (activeState === 'product') resumeCountdown();
  }

  async function loadWarehouseQuantities(guid) {
    const body = $('warehouse-modal-body');
    if (!body) return;
    try {
      const res = await fetch(STORE_QTY_URL + encodeURIComponent(guid), {
        cache: 'no-store',
        headers: { Accept: 'application/json' },
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok) {
        body.innerHTML = '<p class="pc-modal__empty">' + (data.message || 'تعذر جلب كميات المستودعات') + '</p>';
        return;
      }
      const items = Array.isArray(data.items) ? data.items : [];
      if (!items.length) {
        body.innerHTML = '<p class="pc-modal__empty">لا توجد كميات حسب المستودع</p>';
        return;
      }
      const perBox = Number(currentMaterial?.pcsPerBox || 1);
      body.innerHTML = '<table class="pc-wh-table"><thead><tr><th>المستودع</th><th>الكمية</th></tr></thead><tbody>'
        + items.map((row) => {
          const qty = Number(row.quantity || 0);
          let label = formatNumber(qty, qty % 1 ? 2 : 0);
          if (perBox > 1) {
            const boxes = Math.floor(qty / perBox);
            const pieces = qty % perBox;
            const parts = [];
            if (boxes > 0) parts.push(boxes + ' طرد');
            if (pieces > 0) parts.push(formatNumber(pieces, pieces % 1 ? 2 : 0) + ' قطعة');
            if (parts.length) label = parts.join(' + ');
          }
          return '<tr><td>' + escapeHtml(row.storeName || row.storeGuid || '—')
            + '</td><td>' + escapeHtml(label) + '</td></tr>';
        }).join('')
        + '</tbody></table>';
    } catch {
      body.innerHTML = '<p class="pc-modal__empty">خطأ في الاتصال</p>';
    }
  }

  function escapeHtml(value) {
    return String(value || '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function showError(barcode, title, message) {
    const barcodeEl = $('error-barcode');
    if (barcodeEl) barcodeEl.textContent = barcode || lastBarcode;
    const titleEl = $('error-title');
    if (titleEl) titleEl.textContent = title || 'الباركود خاطئ';
    const messageEl = $('error-message');
    if (messageEl) messageEl.textContent = message || 'يرجى المحاولة مرة أخرى';
    const bar = document.querySelector('#state-error .animate-progress');
    if (bar) { bar.style.animation = 'none'; void bar.offsetWidth; bar.style.animation = ''; }
    showState('error');
    errorTimeout = setTimeout(() => showState('standby'), ERROR_SECONDS * 1000);
  }

  function setLookupLoading(on) {
    if (lookupOverlayTimer) {
      clearTimeout(lookupOverlayTimer);
      lookupOverlayTimer = null;
    }
    if (on) {
      lookupOverlayTimer = setTimeout(() => {
        lookupOverlayTimer = null;
        setLoading(true);
      }, 250);
      return;
    }
    setLoading(false);
  }

  function showLookupPending(barcode) {
    showState('product');
    const nameEl = $('product-badge-name');
    if (nameEl) {
      nameEl.textContent = 'جاري التحميل...';
      nameEl.classList.add('pc-product-name--pending');
      nameEl.classList.remove('pc-product-name--long');
    }
    const barcodeEl = $('product-barcode');
    if (barcodeEl) barcodeEl.textContent = barcode;
    ['price-sp-unit', 'price-sp-box', 'price-usd-unit', 'price-usd-box', 'pcs-per-box', 'available-qty'].forEach((id) => {
      const el = $(id);
      if (el) el.textContent = '…';
    });
    $('product-offer-strip')?.classList.add('hidden');
    $('state-product')?.classList.remove('pc-product--offer');
    $('price-card-sp')?.classList.remove('pc-price-card--offer');
    $('price-card-usd')?.classList.remove('pc-price-card--offer');
    const infoBtn = $('product-info-btn');
    if (infoBtn) infoBtn.hidden = true;
    currentMaterial = null;
    hideStock();
    setProductImage({ imageUrl: '', name: '', showImage: SHOW_PRODUCT_IMAGE });
    startProductCountdown(DISPLAY_SECONDS + 3);
  }

  async function loadByBarcode(barcode) {
    if (isLoading) return;
    pausePromo();
    lastBarcode = barcode;
    isLoading = true;
    showLookupPending(barcode);
    setLookupLoading(true);
    try {
      const res = await fetch(API_URL + encodeURIComponent(barcode), {
        cache: 'no-store',
        priority: 'high',
        headers: { Accept: 'application/json' },
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok) {
        if (data.error === 'api_error') return showError(barcode, 'خطأ في النظام', data.message || '');
        if (data.error === 'forbidden') return showError(barcode, 'غير مسموح', 'الوصول مرفوض من هذا الجهاز');
        return showError(barcode, 'الباركود خاطئ', 'لم يُعثر على المنتج');
      }
      updateProductUI(data, barcode);
      showState('product');
      startProductCountdown(DISPLAY_SECONDS);
    } catch {
      showError(barcode, 'خطأ في الاتصال', 'تحقق من الشبكة');
    } finally {
      isLoading = false;
      setLookupLoading(false);
    }
  }

  function renderPromoDots() {
    const dots = $('promo-dots');
    if (!dots) return;
    dots.innerHTML = '';
    const maxDots = Math.min(promoItems.length, 8);
    for (let i = 0; i < maxDots; i++) {
      const d = document.createElement('span');
      d.className = 'promo-dot' + (i === promoIndex % maxDots ? ' is-active' : '');
      dots.appendChild(d);
    }
  }

  function startPromoProgress() {
    const bar = $('promo-progress');
    if (!bar) return;
    bar.style.transition = 'none';
    bar.style.width = '100%';
    requestAnimationFrame(() => requestAnimationFrame(() => {
      bar.style.transition = 'width ' + PROMO_INTERVAL + 'ms linear';
      bar.style.width = '0%';
    }));
  }

  function preloadPromoImage(url) {
    if (!url) return Promise.resolve('');
    if (promoImageReady.has(url)) return Promise.resolve(url);
    if (promoImageLoading.has(url)) return promoImageLoading.get(url);
    const p = new Promise((resolve) => {
      const img = new Image();
      img.decoding = 'async';
      img.onload = () => { promoImageReady.add(url); promoImageLoading.delete(url); resolve(url); };
      img.onerror = () => { promoImageLoading.delete(url); resolve(url); };
      img.src = url;
    });
    promoImageLoading.set(url, p);
    return p;
  }

  function preloadUpcoming(fromIndex) {
    if (promoPaused || activeState !== 'standby') return;
    for (let n = 1; n <= 3; n++) {
      const item = promoItems[fromIndex + n];
      if (item?.image) preloadPromoImage(item.image);
    }
  }

  function fillPromoText(item) {
    const img = $('promo-image');
    const manufacturer = $('promo-manufacturer');
    const name = $('promo-name');
    if (manufacturer) manufacturer.textContent = item.manufacturer || '';
    if (name) name.textContent = item.name || '';
    if (img) img.alt = item.name || '';

    const sp = Number(item.priceSp || 0);
    const usd = Number(item.priceUsd || 0);
    const spBox = $('promo-price-sp-box');
    const usdBox = $('promo-price-usd-box');

    if (PROMO_SHOW_PRICE && SHOW_SYP && sp > 0 && spBox) {
      spBox.classList.remove('hidden');
      const spEl = $('promo-price-sp');
      if (spEl) spEl.textContent = formatNumber(sp, 0);
    } else if (spBox) {
      spBox.classList.add('hidden');
    }

    if (PROMO_SHOW_PRICE && SHOW_USD && usd > 0 && usdBox) {
      usdBox.classList.remove('hidden');
      const usdEl = $('promo-price-usd');
      if (usdEl) usdEl.textContent = '$' + formatNumber(usd, 2);
    } else if (usdBox) {
      usdBox.classList.add('hidden');
    }
  }

  function showPromoItem(i) {
    if (!SLIDESHOW_ENABLED || promoPaused || activeState !== 'standby') return;
    const item = promoItems[i];
    if (!item) return;
    const card = $('promo-card');
    const img = $('promo-image');
    if (!card || !img) return;

    const url = item.image;

    const revealItem = (readyUrl) => {
      if (promoPaused || activeState !== 'standby' || promoItems[promoIndex] !== item) return;
      const counter = $('promo-counter');
      if (counter) counter.textContent = (i + 1) + ' / ' + promoItems.length;
      fillPromoText(item);
      img.src = readyUrl;
      img.classList.remove('is-loading');
      card.classList.remove('promo-switching');
      setScreensaverBg(readyUrl);
      renderPromoDots();
      startPromoProgress();
      card.classList.remove('promo-fade');
      void card.offsetWidth;
      card.classList.add('promo-fade');
    };

    card.classList.add('promo-switching');
    img.classList.add('is-loading');
    img.removeAttribute('src');

    if (promoImageReady.has(url)) {
      revealItem(url);
    } else {
      preloadPromoImage(url).then(revealItem);
    }

    preloadUpcoming(i);
  }

  function advancePromo() {
    if (!SLIDESHOW_ENABLED || promoPaused || promoReloading || activeState !== 'standby' || promoItems.length === 0) return;
    promoIndex++;
    if (promoIndex >= promoItems.length) {
      reloadPromoBatch();
      return;
    }
    showPromoItem(promoIndex);
  }

  function startPromoRotation() {
    if (promoTimer) clearInterval(promoTimer);
    if (promoItems.length < 2) return;
    promoTimer = setInterval(advancePromo, PROMO_INTERVAL);
  }

  function collectShownGuids() {
    return promoItems.map((it) => it.imageGuid).filter(Boolean);
  }

  async function reloadPromoBatch() {
    if (!SLIDESHOW_ENABLED || promoReloading || promoPaused || activeState !== 'standby') return;
    promoReloading = true;
    if (promoTimer) { clearInterval(promoTimer); promoTimer = null; }

    const exclude = collectShownGuids().join(',');
    const url = PROMO_URL + (PROMO_URL.includes('?') ? '&' : '?') + 'refresh=1'
      + (exclude ? '&exclude=' + encodeURIComponent(exclude) : '');

    promoReloadAbort = new AbortController();
    try {
      const res = await fetch(url, { signal: promoReloadAbort.signal, cache: 'no-store' });
      const data = await res.json();
      const items = Array.isArray(data.items) ? data.items : [];
      if (items.length > 0) {
        promoItems = items;
        promoIndex = 0;
        showPromoItem(0);
        startPromoRotation();
      } else {
        promoIndex = 0;
        await initPromo(true);
      }
    } catch (e) {
      if (e.name !== 'AbortError') {
        promoIndex = 0;
        await initPromo(true);
      }
    } finally {
      promoReloading = false;
      promoReloadAbort = null;
    }
  }

  async function initPromo(forceRefresh) {
    if (!SLIDESHOW_ENABLED || (promoPaused && !forceRefresh)) return;
    const url = PROMO_URL + (forceRefresh ? (PROMO_URL.includes('?') ? '&' : '?') + 'refresh=1' : '');
    try {
      const res = await fetch(url, { cache: forceRefresh ? 'no-store' : 'default' });
      const data = await res.json();
      promoItems = Array.isArray(data.items) ? data.items : [];
      if (!promoItems.length) return;
      promoIndex = 0;
      promoPaused = false;
      updatePromoVisibility();
      preloadPromoImage(promoItems[0].image).then(() => preloadUpcoming(0));
      showPromoItem(0);
      startPromoRotation();
    } catch {
      // slideshow is optional
    }
  }

  const barcodeForm = $('barcode-form');
  const barcodeInput = $('barcode-input');
  if (barcodeForm && barcodeInput) {
    barcodeForm.addEventListener('submit', (e) => {
      e.preventDefault();
      submitBarcode(barcodeInput.value);
    });
    barcodeInput.addEventListener('input', () => {
      updateScanPreview(barcodeInput.value);
      if (barcodeInput.value && activeState === 'standby') pausePromo();
    });
  }

  function isSearchOpen() {
    const panel = $('search-panel');
    return !!(panel && !panel.hidden && !panel.classList.contains('is-hidden'));
  }

  function openSearchPanel() {
    const panel = $('search-panel');
    if (!panel) return;
    pausePromo();
    panel.hidden = false;
    panel.classList.remove('is-hidden');
    panel.setAttribute('aria-hidden', 'false');
    buildOsk();
    const input = $('search-input');
    if (input) {
      input.value = '';
      input.focus();
    }
    const results = $('search-results');
    if (results) results.innerHTML = '';
  }

  function closeSearchPanel() {
    const panel = $('search-panel');
    if (!panel) return;
    panel.hidden = true;
    panel.classList.add('is-hidden');
    panel.setAttribute('aria-hidden', 'true');
    if (activeState === 'standby') resumePromo();
  }

  function buildOsk() {
    const root = $('osk');
    if (!root) return;
    const rows = oskMode === 'num'
      ? [['1', '2', '3'], ['4', '5', '6'], ['7', '8', '9'], ['0', '-', '.']]
      : oskMode === 'en'
        ? [
          ['Q', 'W', 'E', 'R', 'T', 'Y', 'U', 'I', 'O', 'P'],
          ['A', 'S', 'D', 'F', 'G', 'H', 'J', 'K', 'L'],
          ['Z', 'X', 'C', 'V', 'B', 'N', 'M'],
        ]
        : [
          ['ض', 'ص', 'ث', 'ق', 'ف', 'غ', 'ع', 'ه', 'خ', 'ح', 'ج'],
          ['ش', 'س', 'ي', 'ب', 'ل', 'ا', 'ت', 'ن', 'م', 'ك', 'ط'],
          ['ئ', 'ء', 'ؤ', 'ر', 'لا', 'ى', 'ة', 'و', 'ز', 'ظ', 'د'],
        ];
    root.innerHTML = '';
    rows.forEach((row) => {
      const rowEl = document.createElement('div');
      rowEl.className = 'pc-osk__row';
      row.forEach((key) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.textContent = key;
        btn.addEventListener('click', () => insertOsk(key));
        rowEl.appendChild(btn);
      });
      root.appendChild(rowEl);
    });
    const controls = document.createElement('div');
    controls.className = 'pc-osk__row';
    const mk = (label, cls, fn) => {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.textContent = label;
      btn.className = cls;
      btn.addEventListener('click', fn);
      controls.appendChild(btn);
    };
    mk('مسافة', 'is-wide', () => insertOsk(' '));
    mk('مسح', 'is-danger is-wide', () => backspaceOsk());
    mk(oskMode === 'ar' ? 'EN' : oskMode === 'en' ? '123' : 'عربي', 'is-accent is-wide', () => {
      oskMode = oskMode === 'ar' ? 'en' : oskMode === 'en' ? 'num' : 'ar';
      buildOsk();
    });
    mk('بحث', 'is-accent is-wide', () => runSearch());
    root.appendChild(controls);
  }

  function insertOsk(char) {
    const input = $('search-input');
    if (!input) return;
    input.value += char;
    queueSearch();
  }

  function backspaceOsk() {
    const input = $('search-input');
    if (!input) return;
    input.value = input.value.slice(0, -1);
    queueSearch();
  }

  function queueSearch() {
    window.clearTimeout(searchTimer);
    searchTimer = window.setTimeout(runSearch, 280);
  }

  async function runSearch() {
    const input = $('search-input');
    const results = $('search-results');
    if (!input || !results) return;
    const q = input.value.trim();
    if (q.length < 1) {
      results.innerHTML = '';
      return;
    }
    results.innerHTML = '<p class="pc-modal__loading">جاري البحث…</p>';
    try {
      const res = await fetch(SEARCH_URL + encodeURIComponent(q), {
        cache: 'no-store',
        headers: { Accept: 'application/json' },
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok) {
        results.innerHTML = '<p class="pc-modal__empty">' + escapeHtml(data.message || 'تعذر البحث في المواد') + '</p>';
        return;
      }
      const items = Array.isArray(data.items) ? data.items : [];
      if (!items.length) {
        results.innerHTML = '<p class="pc-modal__empty">لا نتائج</p>';
        return;
      }
      results.innerHTML = '';
      items.forEach((item) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'pc-search-hit';
        const priceParts = [];
        if (SHOW_SYP) priceParts.push(formatNumber(Number(item.salePrice_SP || 0), 0) + ' ل.س');
        if (SHOW_USD) priceParts.push('$' + formatNumber(Number(item.salePrice_Usd || 0), 2));
        btn.innerHTML = '<div><strong>' + escapeHtml(item.name || 'مادة') + '</strong>'
          + '<span>' + escapeHtml(item.barcodeHint || item.materialCode || item.materialGuid || '') + '</span></div>'
          + '<em>' + priceParts.join(' · ') + '</em>';
        btn.addEventListener('click', () => selectSearchHit(item));
        results.appendChild(btn);
      });
    } catch {
      results.innerHTML = '<p class="pc-modal__empty">خطأ في الاتصال</p>';
    }
  }

  async function selectSearchHit(item) {
    closeSearchPanel();
    if (item?.materialGuid) {
      await loadByGuid(item.materialGuid, item.barcodeHint || item.materialCode || '');
      return;
    }
    if (item?.barcodeHint) submitBarcode(item.barcodeHint);
  }

  async function loadByGuid(guid, label) {
    if (!guid || isLoading) return;
    lastBarcode = label || guid;
    isLoading = true;
    showLookupPending(lastBarcode);
    setLookupLoading(true);
    try {
      const res = await fetch(LOOKUP_GUID_URL + encodeURIComponent(guid), {
        cache: 'no-store',
        priority: 'high',
        headers: { Accept: 'application/json' },
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok) {
        return showError(lastBarcode, 'غير موجود', data.message || 'لم يُعثر على المنتج');
      }
      updateProductUI(data, lastBarcode);
      showState('product');
      startProductCountdown(DISPLAY_SECONDS);
    } catch {
      showError(lastBarcode, 'خطأ في الاتصال', 'تحقق من الشبكة');
    } finally {
      isLoading = false;
      setLookupLoading(false);
    }
  }

  $('product-info-btn')?.addEventListener('click', (e) => {
    e.preventDefault();
    openWarehouseModal();
  });
  document.querySelectorAll('[data-close-warehouse-modal]').forEach((el) => {
    el.addEventListener('click', closeWarehouseModal);
  });
  $('open-search-btn')?.addEventListener('click', (e) => {
    e.preventDefault();
    openSearchPanel();
  });
  $('close-search-btn')?.addEventListener('click', closeSearchPanel);
  $('search-go-btn')?.addEventListener('click', runSearch);
  $('search-input')?.addEventListener('input', queueSearch);
  $('search-input')?.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') {
      e.preventDefault();
      runSearch();
    }
  });

  window.addEventListener('keydown', (e) => {
    if (isSearchOpen() || e.target === barcodeInput || e.target === $('search-input')) return;
    if (e.ctrlKey || e.altKey || e.metaKey) return;
    if (e.key === 'Escape') {
      closeWarehouseModal();
      closeSearchPanel();
      return;
    }
    if (e.key === 'Enter') {
      const code = scanBuffer.trim();
      scanBuffer = '';
      updateScanPreview('');
      if (code) submitBarcode(code);
      return;
    }
    if (/^[0-9A-Za-z-]$/.test(e.key)) {
      if (!scanBuffer && activeState === 'standby') pausePromo();
      scanBuffer += e.key;
      updateScanPreview(scanBuffer);
      clearTimeout(scanResetTimer);
      scanResetTimer = setTimeout(() => {
        scanBuffer = '';
        updateScanPreview('');
        if (activeState === 'standby' && promoPaused) resumePromo();
      }, 300);
    }
  });

  if (SLIDESHOW_ENABLED) {
    initPromo(false);
  }

  fetch(WARMUP_URL, { cache: 'no-store', priority: 'low' }).catch(() => {});

  const testBarcode = urlParams.get('barcode')?.trim();
  if (testBarcode) submitBarcode(testBarcode);
})();
