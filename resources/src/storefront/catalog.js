// Product-card behaviour for pages that include store.partials.home-modals-scripts
// (home, shop, product, wishlist, compare): quick view, variant picker, the
// newsletter form and the wishlist toggle. Moved out of the partial's inline
// <script> so it is cached with the bundle. Per-request data (translated
// strings, URLs, currency, no-image URL) comes from window.__STORE_CATALOG__,
// printed by the partial. The bundle is deferred, so the DOM is complete here.

function safeParse(str) { try { return JSON.parse(str || '[]'); } catch (e) { return []; } }
const html = (s) => String(s || '').replace(/[&<>"']/g, (m) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]));

function initQuickViewAndPicker(cfg) {
  const T = cfg.t || {};
  const NOIMG = cfg.noImage;
  const CURRENCY = cfg.currency;
  const PRICE_DECIMALS = parseInt(document.querySelector('meta[name="price-decimals"]')?.content, 10) || 2;
  const ALLOW_OVERSELLING = window.__ALLOW_OVERSELLING__ !== false;
  const OUT_OF_STOCK_MSG = T.outOfStock;
  const PREORDER_MSG = T.preorderNow;
  const ADD_MSG = T.addToCart;
  const SELECT_VARIANT_MSG = T.selectVariant;
  const HIDE_PRICES = !!window.__HIDE_PRICES__;
  const SHOW_STOCK = window.__SHOW_STOCK__ !== false;

  function formatPrice(amount, currency) {
    const sym = currency || CURRENCY;
    const num = Number(amount || 0);
    return sym + num.toLocaleString('en-US', { minimumFractionDigits: PRICE_DECIMALS, maximumFractionDigits: PRICE_DECIMALS });
  }
  const money = (v, c) => formatPrice(v, c);

  // ---------- Quick View ----------
  const qvEl = document.getElementById('quickViewModal');
  const imgEl = document.getElementById('qvImg');
  const titleEl = document.getElementById('qvTitle');
  const priceEl = document.getElementById('qvPrice');
  const descEl = document.getElementById('qvDesc');
  const wrapEl = document.getElementById('qvVariantWrap');
  const listEl = document.getElementById('qvVariantList');
  const infoEl = document.getElementById('qvSelectedInfo');
  const addBtn = document.getElementById('qvAddBtn');
  const statusEl = document.getElementById('qvStatus');
  const qvThumbsEl = document.getElementById('qvGalleryThumbs');
  if (!qvEl || !imgEl || !addBtn || !listEl) return;
  let qvProduct = null, qvSelected = null;
  let zoom = 1;
  const maxZoom = 2.2;

  function setupQuickViewGallery(trigger, primaryUrl) {
    if (!qvThumbsEl) return;
    qvThumbsEl.innerHTML = '';
    const parsed = safeParse(trigger.dataset.gallery);
    const urls = (Array.isArray(parsed) && parsed.length) ? parsed : (primaryUrl ? [primaryUrl] : [NOIMG]);
    const clean = urls.map((u) => ((u && String(u).trim()) ? String(u).trim() : NOIMG));
    imgEl.src = clean[0] || NOIMG;
    if (clean.length > 1) {
      qvThumbsEl.classList.remove('hidden');
      qvThumbsEl.classList.add('flex');
      clean.forEach((u, i) => {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'w-12 h-12 rounded-xl overflow-hidden border-2 border-transparent opacity-60 bg-bg-surface cursor-pointer transition-all hover:opacity-100' + (i === 0 ? ' !opacity-100 !border-accent-500' : '');
        const im = document.createElement('img');
        im.src = u;
        im.alt = '';
        im.className = 'w-full h-full object-cover';
        b.appendChild(im);
        b.addEventListener('click', (ev) => {
          ev.preventDefault();
          Array.prototype.forEach.call(qvThumbsEl.querySelectorAll('button'), (x, j) => {
            x.classList.toggle('!opacity-100', j === i);
            x.classList.toggle('!border-accent-500', j === i);
          });
          imgEl.src = u || NOIMG;
          zoom = 1;
          imgEl.style.transform = 'scale(1)';
          imgEl.style.transformOrigin = 'center center';
          imgEl.style.cursor = 'zoom-in';
        });
        qvThumbsEl.appendChild(b);
      });
    } else {
      qvThumbsEl.classList.add('hidden');
      qvThumbsEl.classList.remove('flex');
    }
  }

  const qvRatingEl = document.getElementById('qvRating');
  const qvReviewsEl = document.getElementById('qvReviews');
  function starStr(n) { n = Math.round(n); return '★★★★★☆☆☆☆☆'.slice(5 - n, 10 - n); }

  async function loadQvReviews(pid) {
    if (!qvRatingEl || !qvReviewsEl) return;
    qvRatingEl.classList.add('hidden'); qvReviewsEl.classList.add('hidden');
    qvRatingEl.innerHTML = ''; qvReviewsEl.innerHTML = '';
    try {
      const res = await fetch(`/online_store/products/${pid}/reviews`, { headers: { 'Accept': 'application/json' } });
      if (!res.ok) return;
      const d = await res.json();
      if (d.count > 0) {
        qvRatingEl.innerHTML = '<span class="text-warning tracking-[1px]">' + starStr(d.average) + '</span>'
          + '<span class="text-fg-muted">' + d.average + ' · ' + d.count + ' ' + html(T.reviews) + '</span>';
        qvRatingEl.classList.remove('hidden'); qvRatingEl.classList.add('flex');
        qvReviewsEl.innerHTML = d.reviews.map((r) => '<div class="mb-3">'
            + '<div class="flex items-center gap-2"><span class="text-warning tracking-[1px]">' + starStr(r.rating) + '</span>'
            + '<span class="text-xs font-medium">' + html(r.name) + '</span>'
            + '<span class="text-xs text-fg-muted">' + html(r.date || '') + '</span></div>'
            + (r.comment ? '<div class="text-sm text-fg-secondary mt-1">' + html(r.comment) + '</div>' : '')
            + '</div>').join('');
        qvReviewsEl.classList.remove('hidden');
      }
    } catch (e) { /* reviews are optional */ }
  }

  function variantRow(v, currency, radioName) {
    const priceShow = (typeof v.display_price !== 'undefined') ? v.display_price : v.price;
    const vStock = (typeof v.stock !== 'undefined' && v.stock !== null) ? Number(v.stock) : null;
    const outOfStock = !ALLOW_OVERSELLING && vStock !== null && vStock <= 0;
    const stockLabel = (SHOW_STOCK && outOfStock) ? ' <span class="text-danger text-xs">— ' + html(OUT_OF_STOCK_MSG) + '</span>' : '';
    const li = document.createElement('li');
    li.className = (outOfStock ? 'opacity-60' : '');
    li.innerHTML =
      '<label class="flex items-center justify-between gap-3 px-4 py-3.5 cursor-pointer transition-colors hover:bg-bg-muted/60 has-[:checked]:bg-accent-500/5">' +
      '<div><div class="font-semibold text-sm text-fg-primary">' + html(v.name || '') + stockLabel + '</div>' +
      '<div class="text-xs text-fg-muted font-mono mt-0.5">' + (HIDE_PRICES ? '' : money(priceShow, currency)) + '</div></div>' +
      '<input class="radio w-5 h-5 shrink-0" type="radio" name="' + radioName + '" value="' + v.id + '"></label>';
    return li;
  }

  document.addEventListener('click', (e) => {
    const trigger = e.target.closest('.js-quick-view');
    if (!trigger) return;
    e.preventDefault();
    const variants = safeParse(trigger.dataset.variants);
    const simpleStock = (trigger.dataset.stock !== undefined && trigger.dataset.stock !== '')
      ? parseInt(trigger.dataset.stock, 10) : null;
    const cardBtn = trigger.closest('.product-card')
      ? trigger.closest('.product-card').querySelector('.js-add-to-cart') : null;
    const isPreorder = cardBtn ? (cardBtn.dataset.isPreorder === '1') : false;
    const primaryImg = trigger.dataset.image || NOIMG;

    setupQuickViewGallery(trigger, primaryImg);
    qvProduct = {
      id: Number(trigger.dataset.id),
      slug: trigger.dataset.slug,
      name: trigger.dataset.name || '',
      price: parseFloat(trigger.dataset.price || '0'),
      image: primaryImg,
      currency: trigger.dataset.currency || CURRENCY,
      description: trigger.dataset.description || '',
      variants: Array.isArray(variants) ? variants : [],
      stock: simpleStock,
      is_preorder: isPreorder,
    };
    titleEl.textContent = qvProduct.name || '—';
    descEl.innerHTML = (qvProduct.description || '').split('\n').map(html).join('<br>');
    listEl.innerHTML = '';
    qvSelected = null;

    // Estimated delivery / availability date (from the product form).
    const qvDeliveryEl = document.getElementById('qvDelivery');
    const deliveryDate = trigger.dataset.deliveryDate || '';
    if (qvDeliveryEl) {
      if (deliveryDate) {
        qvDeliveryEl.innerHTML = '<span>' + T.estimatedDelivery + ': <strong>' + html(deliveryDate) + '</strong></span>';
        qvDeliveryEl.classList.remove('hidden'); qvDeliveryEl.classList.add('flex');
      } else {
        qvDeliveryEl.classList.add('hidden');
      }
    }

    // Quote-only products (service / classified): show Request-a-Quotation instead of add/price/variants.
    const quoteOnly = trigger.dataset.quoteOnly === '1';
    const qvQuoteBtn = document.getElementById('qvQuoteBtn');
    if (qvQuoteBtn) {
      qvQuoteBtn.dataset.id = qvProduct.id;
      qvQuoteBtn.dataset.name = qvProduct.name;
      qvQuoteBtn.classList.toggle('hidden', !quoteOnly);
    }
    addBtn.classList.toggle('hidden', quoteOnly);

    // Wishlist button inside quick view — point it at this product and reflect saved state.
    const qvWishlistBtn = document.getElementById('qvWishlistBtn');
    if (qvWishlistBtn) {
      qvWishlistBtn.dataset.productId = qvProduct.id;
      qvWishlistBtn.classList.toggle('hidden', quoteOnly);
      const wlOn = window.__WISHLIST_SET__ && window.__WISHLIST_SET__.has(String(qvProduct.id));
      qvWishlistBtn.classList.toggle('is-wishlisted', !!wlOn);
      qvWishlistBtn.setAttribute('aria-pressed', wlOn ? 'true' : 'false');
      const wlSpan = qvWishlistBtn.querySelector('span');
      if (wlSpan) { wlSpan.textContent = wlOn ? T.inWishlist : T.addToWishlist; }
    }

    loadQvReviews(qvProduct.id);

    if ((qvProduct.variants || []).length) {
      wrapEl.classList.remove('hidden');
      (qvProduct.variants || []).forEach((v) => listEl.appendChild(variantRow(v, qvProduct.currency, 'qvChoice')));
      infoEl.textContent = SELECT_VARIANT_MSG;
      addBtn.disabled = true;
      listEl.addEventListener('change', onQVChange, { once: true });
      priceEl.textContent = HIDE_PRICES ? '' : money(qvProduct.price, qvProduct.currency);
    } else {
      wrapEl.classList.add('hidden');
      infoEl.textContent = '—';
      const simpleOut = !ALLOW_OVERSELLING && qvProduct.stock != null && Number(qvProduct.stock) <= 0;
      const canPreorder = qvProduct.is_preorder && simpleOut;
      addBtn.disabled = (simpleOut && !canPreorder) || HIDE_PRICES;
      if (canPreorder) {
        addBtn.innerHTML = '<svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg><span>' + PREORDER_MSG + '</span>';
        addBtn.classList.remove('btn-primary'); addBtn.classList.add('btn-warning');
      } else {
        addBtn.innerHTML = '<svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="8" cy="21" r="1"/><circle cx="19" cy="21" r="1"/><path d="M2 3h2l2.66 12.42a2 2 0 0 0 2 1.58h9.78a2 2 0 0 0 1.95-1.57L21 6H5"/></svg><span>' + ADD_MSG + '</span>';
        addBtn.classList.remove('btn-warning'); addBtn.classList.add('btn-primary');
      }
      priceEl.textContent = HIDE_PRICES ? '' : money(qvProduct.price, qvProduct.currency);
    }
    statusEl.textContent = '';
    window.StoreUI.open('quickViewModal');
  });

  function onQVChange() {
    const chosen = listEl.querySelector('input[name="qvChoice"]:checked');
    if (!chosen) {
      qvSelected = null;
      infoEl.textContent = SELECT_VARIANT_MSG;
      addBtn.disabled = true;
      statusEl.textContent = '';
    } else {
      const id = Number(chosen.value);
      qvSelected = (qvProduct.variants || []).find((v) => Number(v.id) === id) || null;
      if (qvSelected) {
        const priceShow = (typeof qvSelected.display_price !== 'undefined') ? qvSelected.display_price : qvSelected.price;
        const vStock = (typeof qvSelected.stock !== 'undefined' && qvSelected.stock !== null) ? Number(qvSelected.stock) : null;
        const outOfStock = !ALLOW_OVERSELLING && vStock !== null && vStock <= 0;
        infoEl.textContent = (qvSelected.name || '')
          + (HIDE_PRICES ? '' : ' — ' + money(priceShow, qvProduct.currency))
          + (SHOW_STOCK && outOfStock ? ' (' + OUT_OF_STOCK_MSG + ')' : '');
        priceEl.textContent = HIDE_PRICES ? '' : money(priceShow, qvProduct.currency);
        addBtn.disabled = outOfStock || HIDE_PRICES;
        statusEl.textContent = (SHOW_STOCK && outOfStock) ? OUT_OF_STOCK_MSG : '';
      }
    }
    listEl.addEventListener('change', onQVChange, { once: true });
  }

  addBtn.addEventListener('click', () => {
    if (!qvProduct || addBtn.disabled) return;
    const isPreorder = !!qvProduct.is_preorder;
    if (!isPreorder && !ALLOW_OVERSELLING && (qvProduct.variants || []).length && qvSelected
        && (qvSelected.stock == null ? false : Number(qvSelected.stock) <= 0)) return;
    if (!isPreorder && !ALLOW_OVERSELLING && !(qvProduct.variants || []).length
        && qvProduct.stock != null && Number(qvProduct.stock) <= 0) return;
    let item;
    if ((qvProduct.variants || []).length) {
      if (!qvSelected) { statusEl.textContent = SELECT_VARIANT_MSG; return; }
      const priceUse = (typeof qvSelected.display_price !== 'undefined') ? qvSelected.display_price : qvSelected.price;
      const stock = (typeof qvSelected.stock !== 'undefined' && qvSelected.stock !== null) ? Number(qvSelected.stock) : null;
      item = {
        id: String(qvProduct.id) + ':' + String(qvSelected.id),
        product_id: qvProduct.id,
        product_variant_id: Number(qvSelected.id),
        name: (qvProduct.name || 'Item') + ' — ' + (qvSelected.name || ''),
        variant_name: qvSelected.name || '',
        price: Number(priceUse || 0),
        qty: 1,
        image: qvProduct.image || NOIMG,
        slug: qvProduct.slug || '',
        currency: qvProduct.currency || CURRENCY,
        stock,
        is_preorder: isPreorder,
      };
    } else {
      item = {
        id: String(qvProduct.id),
        product_id: qvProduct.id,
        name: qvProduct.name || 'Item',
        price: Number(qvProduct.price || 0),
        qty: 1,
        image: qvProduct.image || NOIMG,
        slug: qvProduct.slug || '',
        currency: qvProduct.currency || CURRENCY,
        stock: qvProduct.stock != null ? Number(qvProduct.stock) : null,
        is_preorder: isPreorder,
      };
    }
    try { window.CartLS.add(item, 1); } catch (e) { console.error(e); }
    window.StoreUI.close('quickViewModal');
  });

  imgEl.addEventListener('click', () => {
    zoom = (zoom === 1 ? maxZoom : 1);
    imgEl.style.transform = 'scale(' + zoom + ')';
    imgEl.style.cursor = (zoom > 1 ? 'zoom-out' : 'zoom-in');
  });
  imgEl.addEventListener('mousemove', (e) => {
    if (zoom === 1) return;
    const rect = imgEl.getBoundingClientRect();
    const x = ((e.clientX - rect.left) / rect.width) * 100;
    const y = ((e.clientY - rect.top) / rect.height) * 100;
    imgEl.style.transformOrigin = x + '% ' + y + '%';
  });
  qvEl.addEventListener('dialog-closed', () => {
    zoom = 1;
    imgEl.style.transform = 'scale(1)';
    imgEl.style.transformOrigin = 'center center';
    if (qvThumbsEl) { qvThumbsEl.innerHTML = ''; qvThumbsEl.classList.add('hidden'); qvThumbsEl.classList.remove('flex'); }
  });

  // ---------- Variant Picker ----------
  const vpTitle = document.getElementById('vpProductTitle');
  const vpList = document.getElementById('vpVariantList');
  const vpInfo = document.getElementById('vpSelectedInfo');
  const vpBtn = document.getElementById('vpConfirmBtn');
  if (!vpList || !vpBtn) return;
  let vpProduct = null, vpSelected = null;

  function openVariantPicker(source) {
    const variants = safeParse(source.dataset.variants);
    vpProduct = {
      id: Number(source.dataset.productId || source.dataset.id),
      name: source.dataset.name || source.getAttribute('data-name') || '',
      image: source.dataset.productImage || source.dataset.image || NOIMG,
      currency: source.dataset.currency || CURRENCY,
      slug: source.dataset.slug || '',
      variants: Array.isArray(variants) ? variants : [],
    };
    vpSelected = null;
    vpTitle.textContent = vpProduct.name || '';
    vpList.innerHTML = '';
    (vpProduct.variants || []).forEach((v) => vpList.appendChild(variantRow(v, vpProduct.currency, 'vpChoice')));
    vpInfo.textContent = SELECT_VARIANT_MSG;
    vpBtn.disabled = true;
    vpList.addEventListener('change', onVPChange, { once: true, passive: false });
    window.StoreUI.open('variantPickerModal');
  }

  function onVPChange() {
    const chosen = vpList.querySelector('input[name="vpChoice"]:checked');
    if (!chosen) {
      vpSelected = null;
      vpBtn.disabled = true;
      vpInfo.textContent = SELECT_VARIANT_MSG;
    } else {
      const id = Number(chosen.value);
      vpSelected = (vpProduct.variants || []).find((v) => Number(v.id) === id) || null;
      if (vpSelected) {
        const priceShow = (typeof vpSelected.display_price !== 'undefined') ? vpSelected.display_price : vpSelected.price;
        vpInfo.textContent = (vpSelected.name || '') + (HIDE_PRICES ? '' : ' — ' + money(priceShow, vpProduct.currency));
        vpBtn.disabled = HIDE_PRICES;
      }
    }
    vpList.addEventListener('change', onVPChange, { once: true, passive: false });
  }

  vpBtn.addEventListener('click', () => {
    if (!vpProduct || !vpSelected || vpBtn.disabled) return;
    if (!ALLOW_OVERSELLING && vpSelected.stock != null && Number(vpSelected.stock) <= 0) return;
    const priceUse = (typeof vpSelected.display_price !== 'undefined') ? vpSelected.display_price : vpSelected.price;
    const stock = (typeof vpSelected.stock !== 'undefined' && vpSelected.stock !== null) ? Number(vpSelected.stock) : null;
    const item = {
      id: String(vpProduct.id) + ':' + String(vpSelected.id),
      product_id: vpProduct.id,
      product_variant_id: Number(vpSelected.id),
      name: (vpProduct.name || 'Item') + ' — ' + (vpSelected.name || ''),
      variant_name: vpSelected.name || '',
      price: Number(priceUse || 0),
      qty: 1,
      image: vpProduct.image || NOIMG,
      slug: vpProduct.slug || '',
      currency: vpProduct.currency || CURRENCY,
      stock,
    };
    try { window.CartLS.add(item, 1); } catch (e) { console.error(e); }
    window.StoreUI.close('variantPickerModal');
  });

  // Intercept .js-add-to-cart for products that have variants — open the picker
  // first. Capture phase + stopImmediatePropagation so the bundle's generic
  // add-to-cart delegate (bubble phase) never sees it.
  document.addEventListener('click', (e) => {
    const btn = e.target.closest('.js-add-to-cart');
    if (!btn) return;
    const variants = safeParse(btn.dataset.variants);
    if (Array.isArray(variants) && variants.length) {
      e.preventDefault(); e.stopPropagation(); e.stopImmediatePropagation();
      if (!btn.dataset.productId) btn.dataset.productId = btn.dataset.id || '';
      if (!btn.dataset.productImage) btn.dataset.productImage = btn.dataset.image || NOIMG;
      openVariantPicker(btn);
    }
  }, true);
}

function initNewsletter(cfg) {
  const T = cfg.t || {};
  const form = document.getElementById('newsletterForm');
  const emailInput = document.getElementById('newsletterEmail');
  const btn = document.getElementById('newsletterBtn');
  const msg = document.getElementById('newsletterMsg');
  if (!form || !btn || !msg) return;
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    msg.textContent = '';
    btn.disabled = true;
    const originalHTML = btn.innerHTML;
    btn.innerHTML = '<span class="spinner spinner-sm"></span>';
    try {
      const resp = await fetch(cfg.newsletterUrl, {
        method: 'POST',
        headers: {
          'X-CSRF-TOKEN': document.querySelector('input[name="_token"]').value,
          'Accept': 'application/json',
        },
        body: new FormData(form),
      });
      const data = await resp.json().catch(() => ({}));
      if (resp.ok) {
        msg.className = 'text-success text-sm mt-2';
        msg.textContent = T.newsletterThanks;
        if (emailInput) emailInput.value = '';
      } else {
        msg.className = 'text-danger text-sm mt-2';
        msg.textContent = data.message || T.newsletterFailed;
      }
    } catch (err) {
      msg.className = 'text-danger text-sm mt-2';
      msg.textContent = T.networkErrorTryAgain;
    } finally {
      btn.disabled = false;
      btn.innerHTML = originalHTML;
    }
  });
}

// Wishlist (works on any page that includes the partial / renders product cards).
function initWishlist(cfg) {
  const T = cfg.t || {};
  const CSRF = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
  window.__WISHLIST_SET__ = window.__WISHLIST_SET__ || new Set();

  function paint(btn, on) {
    btn.classList.toggle('is-wishlisted', on);
    btn.setAttribute('aria-pressed', on ? 'true' : 'false');
    const lbl = btn.querySelector('span:not(.sr-only)') || btn.querySelector('span');
    if (lbl) { lbl.textContent = on ? T.inWishlist : T.addToWishlist; }
  }
  function paintAll(pid, on) {
    const s = String(pid);
    document.querySelectorAll('.js-wishlist-toggle[data-product-id="' + s + '"]').forEach((b) => paint(b, on));
  }
  function syncAll() {
    document.querySelectorAll('.js-wishlist-toggle').forEach((btn) => {
      const pid = String(btn.getAttribute('data-product-id') || '');
      if (pid) paint(btn, window.__WISHLIST_SET__.has(pid));
    });
  }
  function updateCounts(n) {
    document.querySelectorAll('.wishlist-count').forEach((el) => { el.textContent = n; });
  }
  window.__wishlistSync = syncAll;

  // Reflect saved state on load for logged-in customers.
  if (window.__LOGGED_IN__) {
    fetch('/online_store/wishlist/ids', { headers: { 'Accept': 'application/json' } })
      .then((r) => (r.ok ? r.json() : null))
      .then((d) => {
        if (!d || !d.ids) return;
        window.__WISHLIST_SET__ = new Set(d.ids.map(String));
        syncAll();
        updateCounts(d.count);
      }).catch(() => {});
  }

  document.addEventListener('click', (e) => {
    const btn = e.target.closest('.js-wishlist-toggle');
    if (!btn) return;
    e.preventDefault();
    if (!window.__LOGGED_IN__) { if (window.StoreUI) { window.StoreUI.open('authModal'); } return; }
    const pid = btn.getAttribute('data-product-id');
    if (!pid || btn.dataset.busy === '1') return;
    btn.dataset.busy = '1';
    fetch('/online_store/wishlist/toggle', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': CSRF, 'Accept': 'application/json' },
      body: JSON.stringify({ product_id: Number(pid) }),
    }).then((r) => (r.ok ? r.json() : null))
      .then((d) => {
        if (!d) return;
        if (d.in_wishlist) { window.__WISHLIST_SET__.add(String(pid)); } else { window.__WISHLIST_SET__.delete(String(pid)); }
        paintAll(pid, !!d.in_wishlist);
        updateCounts(d.count);
      }).catch(() => {})
      .finally(() => { btn.dataset.busy = '0'; });
  });
}

export function initCatalog() {
  const cfg = window.__STORE_CATALOG__;
  if (!cfg) return; // page does not include the product-card modals partial
  initQuickViewAndPicker(cfg);
  initNewsletter(cfg);
  initWishlist(cfg);
}
