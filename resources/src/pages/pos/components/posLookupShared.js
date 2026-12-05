/**
 * Small helpers shared by the POS lookup modals (variant matrix, price check).
 */
import { watch, onBeforeUnmount } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatPriceDisplay, getPriceDecimals } from '../../../pos-compat/priceFormat';

/**
 * While the modal is open, mark <body> with `modal-open` — the flag the POS
 * already checks so that (a) its scanner redirect does not send keystrokes
 * typed outside a field to the catalog search (and add to the cart behind the
 * modal), and (b) its keyboard shortcuts (Esc = clear cart…) stay quiet.
 * Ant modals don't set it (only the legacy Bootstrap ones did).
 */
export function useBodyModalFlag(isOpen) {
  let added = false;
  const sync = (open) => {
    if (typeof document === 'undefined' || !document.body) return;
    const cls = document.body.classList;
    if (open && !cls.contains('modal-open')) {
      cls.add('modal-open');
      added = true;
    } else if (!open && added) {
      cls.remove('modal-open');
      added = false;
    }
  };
  watch(isOpen, sync, { immediate: true });
  onBeforeUnmount(() => sync(false));
}

/** $t with a readable fallback when the key is missing (vue-i18n echoes the key). */
export function useTf() {
  const { t } = useI18n();
  return (key, fallback, params) => {
    const out = params ? t(key, params) : t(key);
    if (out !== key) return out;
    if (!params) return fallback;
    return String(fallback).replace(/\{(\w+)\}/g, (m, k) => (params[k] !== undefined ? params[k] : m));
  };
}

/** Money in the shop's price format (2 or 3 decimals, thousands separator). */
export function money(value) {
  let fmt = null;
  try { fmt = window.localStorage.getItem('app_price_format'); } catch (e) { /* ignore */ }
  return formatPriceDisplay(value, getPriceDecimals(), fmt);
}

/** Quantities: integers as-is, fractions up to 3 decimals. */
export function qtyText(value) {
  if (value === null || value === undefined || value === '---') return '—';
  const n = Number(value);
  if (!Number.isFinite(n)) return String(value);
  return Number.isInteger(n) ? String(n) : String(Math.round(n * 1000) / 1000);
}

/** Same URL the POS cart uses for product images. */
export function productImage(path) {
  if (!path) return '';
  if (/^https?:\/\//i.test(path)) return path;
  const clean = String(path).replace(/^\/+/, '');
  const encoded = clean.split('/').map(seg =>
    encodeURIComponent(seg).replace(/[()'"!*]/g, c => '%' + c.charCodeAt(0).toString(16).toUpperCase())
  ).join('/');
  return `/images/products/${encoded}`;
}

/** Arabic-Indic / Persian digits → 0-9 (an Arabic keypad types them). */
export function normalizeDigits(value) {
  return String(value ?? '').replace(/[٠-٩۰-۹]/g, ch => String((ch.charCodeAt(0) & 0xF) % 10));
}
