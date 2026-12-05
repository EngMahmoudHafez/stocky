<template>
  <a-layout
    class="admin-shell" :class="{ 'admin-shell--dark': ui.dark }"
    :style="shellVars" style="min-height: 100vh"
  >
    <!-- ================= Sider ================= -->
    <!-- trigger:null — the topbar hamburger is the only collapse control,
         as in the legacy layout; Ant's built-in bottom trigger would double up. -->
    <!-- Sidebar layout is chosen in the customizer. Only the "dark" layout is
         forced dark (with a right border); the rest follow the app theme. -->
    <!-- Backdrop behind the off-canvas sidebar on mobile. -->
    <div v-if="isMobile && mobileOpen" class="sidebar-backdrop" @click="mobileOpen = false"></div>

    <a-layout-sider
      :collapsed="effectiveCollapsed"
      collapsible
      :trigger="null"
      :width="siderWidth"
      :collapsed-width="collapsedWidth"
      :theme="siderTheme"
      class="sider"
      :class="{
        'sider--dark': siderTheme === 'dark',
        'sidebar-right-border': ui.sidebarLayout === 'dark',
        'sider--mobile': isMobile,
        'sider--mobile-open': isMobile && mobileOpen,
      }"
    >
      <!-- Real branding from settings, like the legacy sidebar: uploaded logo
           or a company-initial placeholder, plus the company name (hidden when
           the admin set hide_site_name). Clicking returns to the dashboard. -->
      <div class="brand" @click="goHome">
        <template v-if="auth.showSidebarLogo">
          <img v-if="auth.logoUrl" :src="auth.logoUrl" alt="logo" class="brand-logo" :style="auth.sidebarLogoStyle" />
          <span v-else class="brand-initial">{{ auth.brandInitial }}</span>
        </template>
        <span v-if="!effectiveCollapsed && auth.companyName" class="brand-name">{{ auth.companyName }}</span>
      </div>
      <!-- Navigation style: two-pane rail + submenu panel (large), flat
           sectioned list with no submenus (flat), or the Ant inline accordion
           (default and dark, which differ only in theme). -->
      <SidebarLarge
        v-if="ui.sidebarLayout === 'large'"
        :theme="siderTheme" :collapsed="effectiveCollapsed"
      />
      <SidebarFlat
        v-else-if="ui.sidebarLayout === 'flat'"
        :theme="siderTheme" :collapsed="effectiveCollapsed"
      />
      <SidebarMenu v-else :theme="siderTheme" :collapsed="effectiveCollapsed" />
    </a-layout-sider>

    <a-layout>
      <!-- ================= Header ================= -->
      <a-layout-header class="topbar" :class="{ 'topbar--dark': ui.dark }">
        <AppTopbar
          :collapsed="collapsed"
          @toggle-sidebar="onToggleSidebar"
          @logout="logout"
        />
      </a-layout-header>

      <!-- ================= Content ================= -->
      <a-layout-content class="content">
        <!-- Loader over the content only (sidebar + header stay put) while a
             route's chunk/guard resolves. Opaque so the previous page is hidden
             — only the spinner shows — until the new one is ready. -->
        <div v-if="navLoading" class="content-loader">
          <a-spin size="large" />
        </div>
        <!-- Keyed by path: pages resolve their endpoint/filters at setup, so
             sibling routes sharing a component (the payment reports) must
             remount rather than reuse the previous one's state. -->
        <router-view :key="$route.path" />
      </a-layout-content>

      <a-layout-footer class="footer">
        <span v-if="version" class="footer-version">v{{ version }}</span>
        © {{ year }} M.H · {{ isRtl ? 'تنفيذ' : 'Implemented by' }} M.H
      </a-layout-footer>
    </a-layout>

    <!-- Theme customizer (left drawer + floating handle), like legacy. -->
    <Customizer />
  </a-layout>
</template>

<script setup>
import { ref, computed, watch, watchEffect, onMounted, onBeforeUnmount } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { theme as antTheme } from 'ant-design-vue';
import SidebarMenu from '../components/SidebarMenu.vue';
import SidebarLarge from '../components/SidebarLarge.vue';
import SidebarFlat from '../components/SidebarFlat.vue';
import AppTopbar from '../components/AppTopbar.vue';
import Customizer from '../components/Customizer.vue';
import { useUiStore } from '../stores/ui';
import { useAuthStore } from '../stores/auth';
import { i18n } from '../i18n';
import { navLoading } from '../lib/progress';

const ui = useUiStore();
const auth = useAuthStore();
const route = useRoute();
const router = useRouter();

// Shell colours come from the active Ant theme (light or dark, and the
// customizer's primary colour), exposed as CSS variables so the scoped styles
// below — and the sidebars/topbar inside the shell — never hard-code a palette.
const { token } = antTheme.useToken();
const shellVars = computed(() => ({
  '--admin-bg': token.value.colorBgLayout,
  '--admin-surface': token.value.colorBgContainer,
  '--admin-border': token.value.colorBorderSecondary,
  '--admin-text': token.value.colorText,
  '--admin-text-2': token.value.colorTextSecondary,
  '--admin-primary': token.value.colorPrimary,
  '--admin-primary-soft': token.value.colorPrimaryBg,
  '--admin-hover': token.value.colorFillTertiary,
}));
// Dropdown panels (account, notifications) teleport to <body>, outside the
// shell, so the primary colour is also published on <html> for them.
watchEffect(() => {
  document.documentElement.style.setProperty('--admin-primary', token.value.colorPrimary);
});

// Sidebar layout lives in the ui store so the customizer and the topbar
// hamburger drive the same state and it persists. Writable so Ant's own
// v-model:collapsed (e.g. keyboard) stays consistent.
const collapsed = computed({
  get: () => ui.sidebarCollapsed,
  set: v => ui.setSidebarCollapsed(v),
});

// ---- Responsive: below 992px the sidebar becomes an off-canvas overlay ----
// Read the breakpoint synchronously so the FIRST paint is already the phone
// layout; starting from false drew the full desktop sidebar over the page and
// then slid it away once mounted — a visible flash on every load.
const MOBILE_QUERY = '(max-width: 991px)';
const isMobile = ref(typeof window !== 'undefined' && window.matchMedia(MOBILE_QUERY).matches);
const mobileOpen = ref(false);
let mq = null;
function syncMq(e) {
  isMobile.value = e.matches;
  if (!e.matches) mobileOpen.value = false; // leaving mobile: close the drawer
}

// On mobile the sidebar is always full-width (never the icon rail); the
// hamburger controls visibility (mobileOpen) instead of collapse.
const effectiveCollapsed = computed(() => (isMobile.value ? false : collapsed.value));

function onToggleSidebar() {
  if (isMobile.value) mobileOpen.value = !mobileOpen.value;
  else ui.toggleSidebar();
}
function goHome() {
  router.push('/dashboard');
  mobileOpen.value = false;
}
// Any navigation closes the mobile drawer.
watch(() => route.path, () => { mobileOpen.value = false; });

onMounted(() => {
  mq = window.matchMedia(MOBILE_QUERY);
  syncMq(mq);
  mq.addEventListener('change', syncMq);
});
onBeforeUnmount(() => mq && mq.removeEventListener('change', syncMq));

// The large layout needs room for the rail + submenu panel; collapsed it drops
// to the rail only. The default layout keeps the familiar 240 / 72 icon rail.
const isLarge = computed(() => ui.sidebarLayout === 'large');
const siderWidth = computed(() => (isLarge.value ? 300 : 240));
const collapsedWidth = computed(() => (isLarge.value ? 88 : 72));
// The "dark" layout is always dark; every other layout follows the app theme.
const siderTheme = computed(() =>
  ui.sidebarLayout === 'dark' || ui.dark ? 'dark' : 'light'
);
const year = computed(() => new Date().getFullYear());
const isRtl = computed(() => i18n.global.locale.value === 'ar');
// System version injected as a meta tag by next.blade.php (from version.txt).
const version = document.querySelector('meta[name="app-version"]')?.getAttribute('content') || '';

async function logout() {
  try {
    await fetch('/logout', {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',
        'X-Requested-With': 'XMLHttpRequest',
      },
    });
  } finally {
    window.location.href = '/login';
  }
}
</script>

<style scoped>
/* 32 modules — far taller than any viewport, and Reports is the last one.
   The sider is pinned full-height and its inner container is a flex column so
   the menu itself scrolls (Ant renders the menu inside .ant-layout-sider-children,
   so overflow on the sider alone does not reliably scroll it). */
.sider {
  height: 100vh;
  position: sticky;
  top: 0;
}
/* Light sidebar: white surface with one soft divider toward the content (on
   the logical end edge, so it flips in RTL). */
.sider:not(.sider--dark) {
  background: var(--admin-surface);
  border-inline-end: 1px solid var(--admin-border);
}
/* Subtle divider between the dark rail and the light content. */
.sidebar-right-border {
  border-inline-end: 1px solid rgba(255, 255, 255, 0.08);
  box-shadow: 2px 0 8px rgba(0, 0, 0, 0.12);
}
.sider :deep(.ant-layout-sider-children) {
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

/* Show the scrollbar only while the pointer is over the sidebar. The gutter
   stays reserved (thin / fixed width) so nothing shifts when it appears — only
   the thumb's colour toggles.

   Scoped to the ACTUAL scroll containers (one per sidebar layout) instead of a
   universal `*`: a `:deep(*)` rule forces the browser to match + restyle every
   node in the sidebar (1000+ with 250+ menu items) on each layout change — the
   submenu open/close animation then recalculated styles across the whole tree
   every frame, which was the lag. Targeting the ~4 scroll wrappers removes it. */
.sider :deep(.sidebar-menu),
.sider :deep(.flat),
.sider :deep(.rail),
.sider :deep(.panel) {
  scrollbar-width: thin;
  scrollbar-color: transparent transparent;
}
.sider:hover :deep(.sidebar-menu),
.sider:hover :deep(.flat),
.sider:hover :deep(.rail),
.sider:hover :deep(.panel) {
  scrollbar-color: rgba(0, 0, 0, 0.22) transparent;
}
.sider--dark:hover :deep(.sidebar-menu),
.sider--dark:hover :deep(.flat),
.sider--dark:hover :deep(.rail),
.sider--dark:hover :deep(.panel) {
  scrollbar-color: rgba(255, 255, 255, 0.28) transparent;
}
.sider :deep(.sidebar-menu)::-webkit-scrollbar,
.sider :deep(.flat)::-webkit-scrollbar,
.sider :deep(.rail)::-webkit-scrollbar,
.sider :deep(.panel)::-webkit-scrollbar {
  width: 6px;
  height: 6px;
}
.sider :deep(.sidebar-menu)::-webkit-scrollbar-track,
.sider :deep(.flat)::-webkit-scrollbar-track,
.sider :deep(.rail)::-webkit-scrollbar-track,
.sider :deep(.panel)::-webkit-scrollbar-track {
  background: transparent;
}
.sider :deep(.sidebar-menu)::-webkit-scrollbar-thumb,
.sider :deep(.flat)::-webkit-scrollbar-thumb,
.sider :deep(.rail)::-webkit-scrollbar-thumb,
.sider :deep(.panel)::-webkit-scrollbar-thumb {
  background: transparent;
  border-radius: 3px;
}
.sider:hover :deep(.sidebar-menu)::-webkit-scrollbar-thumb,
.sider:hover :deep(.flat)::-webkit-scrollbar-thumb,
.sider:hover :deep(.rail)::-webkit-scrollbar-thumb,
.sider:hover :deep(.panel)::-webkit-scrollbar-thumb {
  background: rgba(0, 0, 0, 0.22);
}
.sider--dark:hover :deep(.sidebar-menu)::-webkit-scrollbar-thumb,
.sider--dark:hover :deep(.flat)::-webkit-scrollbar-thumb,
.sider--dark:hover :deep(.rail)::-webkit-scrollbar-thumb,
.sider--dark:hover :deep(.panel)::-webkit-scrollbar-thumb {
  background: rgba(255, 255, 255, 0.28);
}
/* Brand row is exactly the topbar's height so the two line up into one
   continuous header band across the top of the screen. */
.brand {
  display: flex;
  align-items: center;
  gap: 10px;
  /* min-height: the logo size is configurable and may be taller. */
  min-height: 64px;
  flex: none;
  padding: 8px 20px;
  cursor: pointer;
  border-bottom: 1px solid var(--admin-border);
}
.sider.ant-layout-sider-collapsed .brand {
  justify-content: center;
  padding-inline: 0;
}
/* Same tint as .topbar--dark's border; covers app dark mode AND the "dark
   sidebar in a light app" layout, both of which set sider--dark. */
.sider--dark .brand {
  border-bottom-color: rgba(253, 253, 253, 0.12);
}
.brand-logo {
  width: 32px;
  height: 32px;
  object-fit: contain;
  border-radius: 6px;
  flex: none;
}
.brand-initial {
  width: 34px;
  height: 34px;
  border-radius: 10px;
  background: var(--admin-primary);
  color: #fff;
  font-weight: 700;
  font-size: 16px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex: none;
}
.brand-name {
  font-size: 16px;
  font-weight: 700;
  letter-spacing: -0.01em;
  color: var(--admin-text);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
/* Light text only when the sider is dark; otherwise it inherits dark text. */
.sider--dark .brand-name {
  color: rgba(255, 255, 255, 0.92);
}
/* Slim top bar: white surface, one soft divider, same height as the brand
   row. Not sticky on purpose — several pages pin their own side panels at
   top: 12–16px and would slide under a sticky bar. */
.topbar {
  background: var(--admin-surface);
  display: flex;
  align-items: center;
  justify-content: space-between;
  height: 64px;
  padding: 0 20px;
  border-bottom: 1px solid var(--admin-border);
}
.topbar--dark {
  background: #141414;
  border-bottom-color: rgba(253, 253, 253, 0.12);
}
.content {
  position: relative;
  margin: 24px;
}
/* Covers only the content area (not the sidebar/header) during navigation.
   Extends past the content margins so no stale page peeks around the edges. */
.content-loader {
  position: absolute;
  inset: -24px;
  background: var(--admin-bg);
  display: flex;
  align-items: flex-start;
  justify-content: center;
  padding-top: 18vh;
  z-index: 50;
}
.footer {
  position: relative;
  text-align: center;
  /* Ant's footer text color (light and dark) at reduced emphasis — the old
     fixed #999 failed WCAG contrast (~2.6:1 on the light layout). */
  opacity: 0.78;
  background: transparent;
  /* Override Ant's default 24px 50px — one line needs far less height. */
  padding: 10px 50px;
  font-size: 12px;
  line-height: 1.4;
}
.footer-version {
  position: absolute;
  top: 10px;
  inset-inline-end: 16px;
  font-size: 11px;
}

/* ============================ Responsive ============================ */
/* Below 992px the sider slides in over the content instead of pushing it,
   from the same side the hamburger sits on: the start edge (right in Arabic). */
.sidebar-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(0, 0, 0, 0.45);
  z-index: 190;
}
.sider--mobile {
  position: fixed !important;
  inset-inline-start: 0;
  top: 0;
  bottom: 0;
  z-index: 200;
  height: 100vh;
  height: 100dvh;
  transform: translateX(-100%);
  transition: transform 0.25s ease;
  /* No shadow while closed — it leaked a grey strip along the screen edge. */
  box-shadow: none;
}
/* Keyed on Ant's RTL layout class — the same direction that resolves
   inset-inline-start above (html[dir] follows the language, but a manual RTL
   toggle in the customizer can differ from it). Whole selector inside
   :global(): `:global(x) .y` compiles to a bare `x` rule. */
:global(.ant-layout-rtl > .sider--mobile) {
  transform: translateX(100%);
}
.sider--mobile.sider--mobile-open {
  transform: translateX(0);
  box-shadow: 0 0 16px rgba(0, 0, 0, 0.25);
}

@media (max-width: 767px) {
  .content {
    margin: 16px 12px;
  }
  .content-loader {
    inset: -16px -12px;
  }
  .topbar {
    padding: 0 8px;
  }
  .footer {
    padding: 10px 16px;
  }
  .footer-version {
    position: static;
    display: block;
    margin-bottom: 2px;
  }
}
</style>
