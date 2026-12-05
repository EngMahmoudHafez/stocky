/**
 * POS design tokens (styling only).
 *
 * The POS route is mounted outside AdminLayout, so the admin's CSS vars are
 * not reliably there. PosPage binds the object returned by posThemeVars() as
 * inline custom properties on its root (.pos-scope); every POS rule — scoped
 * styles, inline styles, the in-place b-modals and the POS sub-modals — reads
 * the --pos-* vars from there. Primary comes from the ui store (customizer
 * colour, brand green #214d35 by default) and is lifted for dark mode the same
 * way App.vue does it.
 *
 * liftForDark / mixHex are local copies of the helpers in App.vue (they are not
 * exported from there); keep them in step if App.vue changes.
 */

const BRAND_PRIMARY = '#214d35';
const BRAND_GOLD = '#ae8d53';

function parseHex(hex) {
  const x = String(hex || '').trim().replace('#', '');
  const full = x.length === 3 ? x.split('').map((c) => c + c).join('') : x;
  if (!/^[0-9a-f]{6}$/i.test(full)) return null;
  return [0, 2, 4].map((i) => parseInt(full.slice(i, i + 2), 16));
}

function toHex(rgb) {
  return '#' + rgb.map((v) => Math.max(0, Math.min(255, Math.round(v))).toString(16).padStart(2, '0')).join('');
}

/** Mix `a` toward `b` by `amount` (0 = a, 1 = b). */
export function mixHex(a, b, amount) {
  const x = parseHex(a);
  const y = parseHex(b);
  if (!x || !y) return a;
  return toHex(x.map((v, i) => v + (y[i] - v) * amount));
}

/** Same lift App.vue applies to the primary in dark mode. */
export function liftForDark(hex) {
  const x = String(hex || '').replace('#', '');
  if (!/^[0-9a-f]{6}$/i.test(x)) return hex;
  const [r, g, b] = [0, 2, 4].map((i) => parseInt(x.slice(i, i + 2), 16) / 255);
  const max = Math.max(r, g, b);
  const min = Math.min(r, g, b);
  const l = (max + min) / 2;
  if (l >= 0.38) return hex;
  const d = max - min;
  const s = d === 0 ? 0 : d / (1 - Math.abs(2 * l - 1));
  let h = 0;
  if (d) {
    if (max === r) h = ((g - b) / d) % 6;
    else if (max === g) h = (b - r) / d + 2;
    else h = (r - g) / d + 4;
  }
  h *= 60;
  const L = 0.42;
  const c = (1 - Math.abs(2 * L - 1)) * s;
  const xx = c * (1 - Math.abs(((h / 60) % 2) - 1));
  const m = L - c / 2;
  const [r1, g1, b1] = h < 60 ? [c, xx, 0] : h < 120 ? [xx, c, 0] : h < 180 ? [0, c, xx]
    : h < 240 ? [0, xx, c] : h < 300 ? [xx, 0, c] : [c, 0, xx];
  return toHex([r1, g1, b1].map((v) => (v + m) * 255));
}

const LIGHT = {
  '--pos-bg': '#faf9f7',
  '--pos-surface': '#ffffff',
  '--pos-surface-2': '#f5f3ef',
  '--pos-surface-3': '#efece7',
  '--pos-border': '#e2ded8',
  '--pos-border-soft': '#eeebe6',
  '--pos-border-strong': '#d3cec6',
  '--pos-text': 'rgba(23, 23, 26, 0.9)',
  '--pos-text-2': 'rgba(23, 23, 26, 0.62)',
  '--pos-text-3': 'rgba(23, 23, 26, 0.45)',
  '--pos-ink-rgb': '23, 23, 26',
  '--pos-inverse': '#1f2420',
  '--pos-on-primary': '#ffffff',
  '--pos-accent': BRAND_GOLD,
  '--pos-accent-rgb': '174, 141, 83',
  '--pos-accent-strong': '#8a6d3b',
  '--pos-accent-soft': '#f7f1e6',
  '--pos-danger': '#c0392b',
  '--pos-danger-strong': '#9b2c22',
  '--pos-danger-soft': '#fcefed',
  '--pos-danger-border': '#f2cfca',
  '--pos-success': '#2f8a55',
  '--pos-success-strong': '#1f6b40',
  '--pos-success-soft': '#eaf5ee',
  '--pos-success-rgb': '47, 138, 85',
  '--pos-warning': '#b7791f',
  '--pos-warning-soft': '#fdf5e6',
  '--pos-shadow': '0 1px 2px rgba(23, 23, 26, 0.04), 0 2px 8px -2px rgba(23, 23, 26, 0.06)',
  '--pos-shadow-lg': '0 12px 32px -8px rgba(23, 23, 26, 0.18), 0 2px 6px rgba(23, 23, 26, 0.05)',
};

const DARK = {
  '--pos-bg': '#141414',
  '--pos-surface': '#1f1f1f',
  '--pos-surface-2': '#262626',
  '--pos-surface-3': '#2e2e2e',
  '--pos-border': '#363636',
  '--pos-border-soft': '#2b2b2b',
  '--pos-border-strong': '#454545',
  '--pos-text': 'rgba(255, 255, 255, 0.88)',
  '--pos-text-2': 'rgba(255, 255, 255, 0.64)',
  '--pos-text-3': 'rgba(255, 255, 255, 0.45)',
  '--pos-ink-rgb': '255, 255, 255',
  '--pos-inverse': '#0e0e0e',
  '--pos-on-primary': '#ffffff',
  '--pos-accent': '#c9a86c',
  '--pos-accent-rgb': '201, 168, 108',
  '--pos-accent-strong': '#d8bb85',
  '--pos-accent-soft': 'rgba(201, 168, 108, 0.14)',
  '--pos-danger': '#e5675b',
  '--pos-danger-strong': '#f08a80',
  '--pos-danger-soft': 'rgba(229, 103, 91, 0.14)',
  '--pos-danger-border': 'rgba(229, 103, 91, 0.35)',
  '--pos-success': '#4cb37a',
  '--pos-success-strong': '#6cc995',
  '--pos-success-soft': 'rgba(76, 179, 122, 0.14)',
  '--pos-success-rgb': '76, 179, 122',
  '--pos-warning': '#d9a441',
  '--pos-warning-soft': 'rgba(217, 164, 65, 0.14)',
  '--pos-shadow': '0 1px 2px rgba(0, 0, 0, 0.3), 0 2px 8px -2px rgba(0, 0, 0, 0.4)',
  '--pos-shadow-lg': '0 12px 32px -8px rgba(0, 0, 0, 0.6), 0 2px 6px rgba(0, 0, 0, 0.3)',
};

const SHARED = {
  '--pos-radius': '10px',
  '--pos-radius-lg': '14px',
  '--pos-radius-sm': '8px',
  '--pos-font-num': "'Inter', 'Cairo', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif",
};

/** Inline custom properties for the POS root. */
export function posThemeVars(primaryColor, dark) {
  const base = parseHex(primaryColor) ? primaryColor : BRAND_PRIMARY;
  const primary = dark ? liftForDark(base) : base;
  const palette = dark ? DARK : LIGHT;
  const surface = palette['--pos-surface'];
  const rgb = parseHex(primary) || parseHex(BRAND_PRIMARY);
  return {
    ...SHARED,
    ...palette,
    '--pos-primary': primary,
    '--pos-primary-rgb': rgb.join(', '),
    '--pos-primary-hover': mixHex(primary, '#ffffff', dark ? 0.18 : 0.12),
    '--pos-primary-strong': mixHex(primary, '#000000', 0.2),
    '--pos-primary-soft': mixHex(primary, surface, dark ? 0.84 : 0.92),
    '--pos-primary-soft-2': mixHex(primary, surface, dark ? 0.76 : 0.85),
    '--pos-primary-border': mixHex(primary, surface, dark ? 0.6 : 0.7),
    '--pos-primary-text': dark ? mixHex(primary, '#ffffff', 0.35) : primary,
  };
}
