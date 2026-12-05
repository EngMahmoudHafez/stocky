<template>
  <a-config-provider :theme="theme" :direction="ui.direction" :locale="antLocale">
    <router-view />
  </a-config-provider>
</template>

<script setup>
import { computed } from 'vue';
import { theme as antTheme } from 'ant-design-vue';
import enUS from 'ant-design-vue/es/locale/en_US';
import frFR from 'ant-design-vue/es/locale/fr_FR';
import esES from 'ant-design-vue/es/locale/es_ES';
import arEG from 'ant-design-vue/es/locale/ar_EG';
import { useUiStore } from './stores/ui';

const ui = useUiStore();
ui.initTheme();

const ANT_LOCALES = { en: enUS, fr: frFR, es: esES, ar: arEG };
const antLocale = computed(() => ANT_LOCALES[ui.locale] || enUS);

// "Light & clean" palette shared with the storefront redesign: warm off-white
// page, white surfaces, soft warm borders and soft shadows. Light theme only —
// dark mode keeps Ant's own dark algorithm values untouched.
const LIGHT_TOKENS = {
  colorBgLayout: '#faf9f7',
  colorBorder: '#e2ded8',
  colorBorderSecondary: '#eeebe6',
  colorText: 'rgba(23, 23, 26, 0.9)',
  colorTextSecondary: 'rgba(23, 23, 26, 0.6)',
  colorFillAlter: '#faf9f7',
  boxShadowTertiary: '0 1px 2px rgba(23, 23, 26, 0.04), 0 2px 8px -2px rgba(23, 23, 26, 0.06)',
};

// Ant builds the light primary shades (selected menu item, tag, alert and
// button-hover backgrounds) by only raising brightness 5% a step, so a dark
// primary like the brand green #214d35 gives muddy grey tints. Mix with the
// page surface instead, the way the brand palette is meant to look.
function mixHex(a, b, t) {
  const p = (h) => {
    const x = String(h || '').replace('#', '');
    const f = x.length === 3 ? x.split('').map((c) => c + c).join('') : x;
    return [0, 2, 4].map((i) => parseInt(f.slice(i, i + 2), 16));
  };
  const ca = p(a);
  const cb = p(b);
  if (ca.some(Number.isNaN) || cb.some(Number.isNaN)) return null;
  return '#' + ca.map((v, i) => Math.round(v + (cb[i] - v) * t).toString(16).padStart(2, '0')).join('');
}
function primaryShades(primary, dark) {
  const surface = dark ? '#141414' : '#ffffff';
  const shades = {
    colorPrimaryBg: mixHex(primary, surface, dark ? 0.82 : 0.9),
    colorPrimaryBgHover: mixHex(primary, surface, dark ? 0.75 : 0.84),
    colorPrimaryBorder: mixHex(primary, surface, dark ? 0.6 : 0.72),
    colorPrimaryBorderHover: mixHex(primary, surface, dark ? 0.45 : 0.55),
    colorPrimaryHover: mixHex(primary, '#ffffff', dark ? 0.25 : 0.15),
    colorPrimaryActive: mixHex(primary, '#000000', 0.18),
  };
  return Object.values(shades).every(Boolean) ? shades : {};
}

// On a dark surface a deep primary (the brand green) is unreadable as link /
// selected-item text, so dark mode lifts its lightness, keeping the hue.
function liftForDark(hex) {
  const x = String(hex || '').replace('#', '');
  if (!/^[0-9a-f]{6}$/i.test(x)) return hex;
  let [r, g, b] = [0, 2, 4].map((i) => parseInt(x.slice(i, i + 2), 16) / 255);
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
  return '#' + [r1, g1, b1].map((v) => Math.round((v + m) * 255).toString(16).padStart(2, '0')).join('');
}
const primary = computed(() => (ui.dark ? liftForDark(ui.primaryColor) : ui.primaryColor));

// Ant's own dark algorithm drives every component; no custom dark CSS needed.
// Only colour, radius and shadow change here: control heights and font sizes
// stay Ant's defaults because POS (also mounted by this provider) is tuned to
// them. Admin-only component tokens live in AdminLayout's nested provider.
const theme = computed(() => ({
  algorithm: ui.dark ? antTheme.darkAlgorithm : antTheme.defaultAlgorithm,
  token: {
    // Driven by the customizer (persisted in the ui store); defaults to brand.
    colorPrimary: primary.value,
    ...primaryShades(primary.value, ui.dark),
    borderRadius: 10,
    borderRadiusLG: 14,
    borderRadiusSM: 8,
    wireframe: false,
    ...(ui.dark ? {} : LIGHT_TOKENS),
    // No fontFamily override: `inherit` made every component (tables included)
    // pick up the page font instead of Ant's own stack. Leaving the token unset
    // means tables/forms/menus use Ant Design's default typography; Arabic gets
    // Cairo from theme.css.
  },
  components: {
    // Sidebar items read as rounded "pills" inset from the edges.
    Menu: { itemMarginInline: 8, radiusItem: 10, radiusSubMenuItem: 8 },
    // Quieter table header text on the warm off-white header row (light only;
    // the DataTable header-colour preference still overrides it).
    ...(ui.dark ? {} : { Table: { colorTextHeading: 'rgba(23, 23, 26, 0.62)' } }),
  },
}));
</script>
