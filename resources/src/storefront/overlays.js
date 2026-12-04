// Site-wide overlays rendered by the store layout: the "Request a Quotation"
// modal, the cookie-consent banner and the admin-managed marketing popups.
// Moved out of their partials' inline <script>s so they are cached with the
// bundle; each partial prints only its markup plus a small config object.

const esc = (s) => String(s || '').replace(/[&<>"']/g, (m) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]));
const csrf = () => (document.querySelector('meta[name="csrf-token"]') || {}).content || '';

/* ---------------------------------------------------------------------------
 * Request a Quotation (store.partials.quote-request) — window.__STORE_QUOTE__
 * Opened via window.openQuoteRequest({id, name}) or any .js-request-quote.
 * ------------------------------------------------------------------------- */
export function initQuoteRequest() {
  const root = document.getElementById('quote-request');
  const cfg = window.__STORE_QUOTE__;
  if (!root || !cfg) return;
  const T = cfg.t || {};
  const form = document.getElementById('qr-form');
  const pidEl = document.getElementById('qr-product-id');
  const prodEl = document.getElementById('qr-product');
  const msgEl = document.getElementById('qr-msg');
  if (!form) return;

  function open() { root.classList.remove('hidden'); }
  function close() { root.classList.add('hidden'); }

  window.openQuoteRequest = function (product) {
    product = product || {};
    pidEl.value = product.id || '';
    prodEl.innerHTML = product.name ? (esc(T.product) + ': <strong>' + esc(product.name) + '</strong>') : '';
    msgEl.textContent = '';
    open();
  };

  root.querySelectorAll('[data-qr-close]').forEach((el) => el.addEventListener('click', close));
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !root.classList.contains('hidden')) close(); });

  // Any "Request a Quotation" button on the page (cards / quick-view) opens this modal.
  document.addEventListener('click', (e) => {
    const b = e.target.closest('.js-request-quote');
    if (!b) return;
    e.preventDefault();
    window.openQuoteRequest({ id: b.dataset.id, name: b.dataset.name });
  });

  form.addEventListener('submit', (e) => {
    e.preventDefault();
    const payload = {
      product_id: pidEl.value || null,
      name: document.getElementById('qr-name').value.trim(),
      email: document.getElementById('qr-email').value.trim(),
      phone: document.getElementById('qr-phone').value.trim(),
      quantity: document.getElementById('qr-qty').value || null,
      message: document.getElementById('qr-message').value.trim(),
    };
    if (!payload.name || !payload.email) { return; }
    const btn = form.querySelector('button[type=submit]');
    btn.disabled = true;
    fetch(cfg.url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf() },
      body: JSON.stringify(payload),
    })
      .then((r) => r.json().then((d) => ({ ok: r.ok, d })))
      .then((res) => {
        if (res.ok) {
          msgEl.textContent = res.d.message || 'OK';
          msgEl.className = 'text-xs text-center text-success';
          form.reset();
          setTimeout(close, 1400);
        } else {
          msgEl.textContent = res.d.error || (res.d.message) || T.networkError;
          msgEl.className = 'text-xs text-center text-danger';
        }
      })
      .catch(() => { msgEl.textContent = T.networkError; msgEl.className = 'text-xs text-center text-danger'; })
      .finally(() => { btn.disabled = false; });
  });
}

/* ---------------------------------------------------------------------------
 * Cookie consent (store.partials.cookie-consent). The partial sets
 * window.cookieConsent inline at parse time (other scripts gate on it before
 * the bundle runs); the banner behaviour and window.openCookieSettings (footer
 * "Cookie settings" link) live here.
 * ------------------------------------------------------------------------- */
export function initCookieConsent() {
  const KEY = 'cookie_consent';
  const root = document.getElementById('cookie-consent');
  if (!root) return;

  const prefs = document.getElementById('cc-prefs');
  const analyticsEl = document.getElementById('cc-analytics');
  const marketingEl = document.getElementById('cc-marketing');
  const saveBtn = document.getElementById('cc-save');

  function readCookie(name) {
    const m = document.cookie.match('(?:^|; )' + name.replace(/([.$?*|{}()\[\]\\\/\+^])/g, '\\$1') + '=([^;]*)');
    return m ? decodeURIComponent(m[1]) : null;
  }
  function writeCookie(name, value, days) {
    const d = new Date(); d.setTime(d.getTime() + days * 24 * 60 * 60 * 1000);
    const secure = location.protocol === 'https:' ? '; Secure' : '';
    document.cookie = name + '=' + encodeURIComponent(value) + '; expires=' + d.toUTCString() + '; path=/; SameSite=Lax' + secure;
  }

  function getConsent() {
    try { const raw = readCookie(KEY); return raw ? JSON.parse(raw) : null; } catch (e) { return null; }
  }
  function show() { root.classList.remove('hidden'); }
  function hide() { root.classList.add('hidden'); }
  function save(consent) {
    consent.necessary = true;
    consent.ts = Date.now();
    writeCookie(KEY, JSON.stringify(consent), 365);
    window.cookieConsent = consent;
    document.dispatchEvent(new CustomEvent('cookie-consent:updated', { detail: consent }));
    hide();
  }
  function open(existing) {
    if (existing) {
      analyticsEl.checked = !!existing.analytics;
      marketingEl.checked = !!existing.marketing;
      prefs.classList.remove('hidden');
      saveBtn.classList.remove('hidden');
    }
    show();
  }

  // Expose current consent + a way to reopen (e.g. from a footer link).
  window.cookieConsent = getConsent();
  window.openCookieSettings = function () { open(getConsent() || {}); };

  document.getElementById('cc-accept').addEventListener('click', () => save({ analytics: true, marketing: true }));
  document.getElementById('cc-reject').addEventListener('click', () => save({ analytics: false, marketing: false }));
  document.getElementById('cc-customize').addEventListener('click', () => {
    prefs.classList.remove('hidden');
    saveBtn.classList.remove('hidden');
  });
  saveBtn.addEventListener('click', () => save({ analytics: analyticsEl.checked, marketing: marketingEl.checked }));

  // First visit (no cookie yet) → show the banner.
  if (!getConsent()) { show(); }
}

/* ---------------------------------------------------------------------------
 * Marketing popups (store.partials.popups) — window.__STORE_POPUPS__
 * Shows the first running popup the visitor hasn't dismissed (per its
 * frequency) using its trigger (immediate / exit intent / delay).
 * ------------------------------------------------------------------------- */
export function initPopups() {
  const root = document.getElementById('store-popup');
  const cfg = window.__STORE_POPUPS__;
  const POPUPS = (cfg && Array.isArray(cfg.popups)) ? cfg.popups : [];
  if (!root || !POPUPS.length) return;
  const T = cfg.t || {};

  const imgEl = document.getElementById('sp-image');
  const titleEl = document.getElementById('sp-title');
  const msgEl = document.getElementById('sp-message');
  const subForm = document.getElementById('sp-sub-form');
  const subEmail = document.getElementById('sp-sub-email');
  const subMsg = document.getElementById('sp-sub-msg');
  const ctaEl = document.getElementById('sp-cta');
  let current = null;

  function seenKey(id) { return 'store_popup_seen_' + id; }
  function wasSeen(p) {
    if (p.frequency === 'always') return false;
    try {
      const store = p.frequency === 'session' ? sessionStorage : localStorage;
      return !!store.getItem(seenKey(p.id));
    } catch (e) { return false; }
  }
  function markSeen(p) {
    if (p.frequency === 'always') return;
    try {
      const store = p.frequency === 'session' ? sessionStorage : localStorage;
      store.setItem(seenKey(p.id), '1');
    } catch (e) { /* storage blocked */ }
  }

  function render(p) {
    current = p;
    titleEl.textContent = p.title || '';
    titleEl.style.display = p.title ? '' : 'none';
    msgEl.textContent = p.message || '';
    msgEl.style.display = p.message ? '' : 'none';
    if (p.image_url) { imgEl.src = p.image_url; imgEl.classList.remove('hidden'); } else { imgEl.classList.add('hidden'); }

    subForm.classList.add('hidden'); ctaEl.classList.add('hidden'); subMsg.textContent = '';
    if (p.type === 'subscription') {
      subForm.classList.remove('hidden');
    } else if (p.cta_label && p.cta_url) {
      ctaEl.textContent = p.cta_label;
      ctaEl.setAttribute('href', p.cta_url);
      ctaEl.classList.remove('hidden');
    }
  }

  function open(p) { render(p); root.classList.remove('hidden'); }
  function close() { root.classList.add('hidden'); if (current) markSeen(current); }

  root.querySelectorAll('[data-sp-close]').forEach((el) => el.addEventListener('click', close));
  ctaEl.addEventListener('click', () => { if (current) markSeen(current); });
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !root.classList.contains('hidden')) close(); });

  subForm.addEventListener('submit', (e) => {
    e.preventDefault();
    const email = (subEmail.value || '').trim();
    if (!email) return;
    fetch(cfg.subscribeUrl, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf() },
      body: JSON.stringify({ email }),
    })
      .then((r) => r.json().then((d) => ({ ok: r.ok, d })))
      .then((res) => {
        subMsg.textContent = res.ok ? T.subscribed : (res.d.message || T.networkError);
        subMsg.className = 'text-xs mt-1 ' + (res.ok ? 'text-success' : 'text-danger');
        if (res.ok) { markSeen(current); setTimeout(close, 1200); }
      })
      .catch(() => { subMsg.textContent = T.networkError; subMsg.className = 'text-xs mt-1 text-danger'; });
  });

  // Pick the first not-yet-dismissed popup and schedule it by its trigger.
  const candidate = POPUPS.filter((p) => !wasSeen(p))[0];
  if (!candidate) return;

  if (candidate.trigger === 'immediate') {
    open(candidate);
  } else if (candidate.trigger === 'exit') {
    let armed = true;
    document.addEventListener('mouseout', (e) => {
      if (armed && !e.relatedTarget && e.clientY <= 0) { armed = false; open(candidate); }
    });
  } else { // delay (default)
    setTimeout(() => open(candidate), Math.max(0, (candidate.delay_seconds || 3) * 1000));
  }
}
