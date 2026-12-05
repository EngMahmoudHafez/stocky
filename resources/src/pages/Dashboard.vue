<template>
  <div class="overview" :style="themeColors">
    <header class="overview-header">
      <div>
        <h1>{{ t('title') }}</h1>
        <p>{{ t('description') }}</p>
      </div>
      <div class="overview-filters">
        <label>
          <span>{{ t('location') }}</span>
          <select v-model="warehouseId" :disabled="loading" @change="load">
            <option value="">{{ t('allLocations') }}</option>
            <option v-for="warehouse in warehouses" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }}</option>
          </select>
        </label>
        <label>
          <span>{{ t('period') }}</span>
          <select v-model="period" :disabled="loading" @change="load">
            <option value="week">{{ t('week') }}</option>
            <option value="month">{{ t('month') }}</option>
          </select>
        </label>
        <a-button :loading="loading" @click="load">
          <template #icon><ReloadOutlined aria-hidden="true" /></template>
          {{ t('refresh') }}
        </a-button>
      </div>
    </header>

    <nav v-if="quickActions.length" class="quick-actions" :aria-label="t('quickActions')">
      <router-link v-for="action in quickActions" :key="action.key" :to="action.to" class="quick-action">
        <span class="action-icon"><component :is="action.icon" aria-hidden="true" /></span>
        <span>{{ t(action.key) }}</span>
        <ArrowRightOutlined class="action-arrow" :class="{ 'action-arrow-rtl': locale === 'ar' }" aria-hidden="true" />
      </router-link>
    </nav>

    <a-alert v-if="loadFailed" type="error" show-icon :message="t('loadFailed')" />
    <a-spin v-else :spinning="loading">
      <div v-if="snapshot" class="overview-sections">
        <section aria-labelledby="overview-period">
          <div class="section-heading">
            <h2 id="overview-period">{{ t('periodSummary') }}</h2>
            <span>{{ periodLabel }}</span>
          </div>
          <div class="summary-grid period-grid">
            <a-card v-for="metric in periodMetrics" :key="metric.key" size="small" class="summary-card period-card" :class="`tone-${metric.tone}`">
              <div class="kpi-top">
                <span class="kpi-label">{{ t(metric.key) }}</span>
                <span class="summary-icon"><component :is="metric.icon" aria-hidden="true" /></span>
              </div>
              <strong dir="auto" class="kpi-value">{{ metric.key === 'invoices' ? number(snapshot.period_summary[metric.key]) : money(snapshot.period_summary[metric.key]) }}</strong>
              <small>{{ t(metric.hint) }}</small>
            </a-card>
          </div>
        </section>

        <section aria-labelledby="overview-today">
          <div class="section-heading">
            <h2 id="overview-today">{{ t('today') }}</h2>
            <span>{{ t('updated', { time: updatedTime }) }}</span>
          </div>
          <div class="summary-grid">
            <a-card v-for="metric in dailyMetrics" :key="metric.key" size="small" class="summary-card today-card" :class="`tone-${metric.tone}`">
              <span class="summary-icon"><component :is="metric.icon" aria-hidden="true" /></span>
              <div class="today-text">
                <span class="kpi-label">{{ t(metric.key) }}</span>
                <strong dir="auto" class="kpi-value">{{ money(snapshot.today[metric.key]) }}</strong>
              </div>
            </a-card>
          </div>
        </section>

        <a-card :title="t('branches')">
          <template #extra><span class="section-date">{{ periodLabel }}</span></template>
          <template v-if="snapshot.branches.length">
            <div class="branch-row branch-header" aria-hidden="true">
              <span>{{ t('location') }}</span>
              <span>{{ t('sales') }}</span>
              <span>{{ t('purchases') }}</span>
              <span>{{ t('currentStock') }}</span>
            </div>
            <ul class="overview-list">
              <li v-for="branch in snapshot.branches" :key="branch.id" class="branch-row">
                <strong class="branch-name">{{ branch.name }}</strong>
                <span><small class="compact-label">{{ t('sales') }}</small>{{ money(branch.sales) }}</span>
                <span><small class="compact-label">{{ t('purchases') }}</small>{{ money(branch.purchases) }}</span>
                <span><small class="compact-label">{{ t('currentStock') }}</small>{{ t('units', { count: number(branch.stock_units) }) }}</span>
              </li>
            </ul>
          </template>
          <a-empty v-else :description="t('empty')" />
        </a-card>

        <div class="overview-grid trend-grid">
          <a-card :title="t('trend')">
            <template #extra><span class="section-date">{{ periodLabel }}</span></template>
            <div class="view-filters" role="group" :aria-label="t('trend')">
              <a-button
                v-for="key in trendKeys"
                :key="key"
                size="small"
                :type="trendBy === key ? 'primary' : 'default'"
                :aria-pressed="trendBy === key"
                @click="trendBy = key"
              >{{ t(key) }}</a-button>
            </div>
            <apexchart
              v-if="hasTradingActivity"
              :key="`${period}-${warehouseId}-${trendBy}`"
              type="area"
              height="265"
              :options="chartOptions"
              :series="chartSeries"
            />
            <a-empty v-else :description="t('empty')" />
          </a-card>

          <a-card :title="t('payments')">
            <p class="card-description">{{ t('paymentScope') }}</p>
            <dl class="payment-list">
              <div class="payment-item tone-green">
                <span class="payment-icon"><ArrowDownOutlined aria-hidden="true" /></span>
                <div>
                  <dt>{{ t('received') }}</dt>
                  <dd dir="auto">{{ money(snapshot.payments.received) }}</dd>
                </div>
              </div>
              <div class="payment-item tone-red">
                <span class="payment-icon"><ArrowUpOutlined aria-hidden="true" /></span>
                <div>
                  <dt>{{ t('sent') }}</dt>
                  <dd dir="auto">{{ money(snapshot.payments.sent) }}</dd>
                </div>
              </div>
            </dl>
          </a-card>
        </div>

        <div class="overview-grid">
          <a-card :title="t('rankings')">
            <div class="view-filters" role="group" :aria-label="t('rankings')">
              <a-button
                v-for="key in rankingKeys"
                :key="key"
                size="small"
                :type="rankBy === key ? 'primary' : 'default'"
                :aria-pressed="rankBy === key"
                @click="rankBy = key"
              >{{ t(key) }}</a-button>
            </div>
            <p v-if="rankBy === 'customers'" class="card-description">{{ t('customerRevenue') }}</p>
            <ol v-if="ranking.length" class="overview-list ranking-list">
              <li v-for="(entry, index) in ranking" :key="index">
                <span class="rank-number" aria-hidden="true">{{ index + 1 }}</span>
                <div class="rank-body">
                  <div class="rank-line">
                    <span class="rank-name">{{ entry.name }}</span>
                    <strong>{{ rankBy === 'customers' ? money(entry.value) : t('units', { count: number(entry.value) }) }}</strong>
                  </div>
                  <span class="rank-bar" aria-hidden="true"><span :style="{ inlineSize: rankShare(entry.value) }"></span></span>
                </div>
              </li>
            </ol>
            <a-empty v-else :description="t('empty')" />
          </a-card>

          <a-card :title="t('recent')">
            <ul v-if="snapshot.recent_sales.length" class="overview-list recent-list">
              <li v-for="sale in snapshot.recent_sales" :key="sale.id">
                <span class="recent-icon" aria-hidden="true"><FileTextOutlined /></span>
                <div class="recent-body">
                  <router-link v-if="auth.can('Sales_view')" :to="{ name: 'sale-details', params: { id: sale.id } }">{{ sale.reference }}</router-link>
                  <strong v-else>{{ sale.reference }}</strong>
                  <small>{{ [sale.customer, sale.warehouse, date(sale.date)].filter(Boolean).join(' · ') }}</small>
                </div>
                <strong class="recent-amount">{{ money(sale.total) }}</strong>
              </li>
            </ul>
            <a-empty v-else :description="t('empty')" />
          </a-card>
        </div>

        <a-card v-if="snapshot.low_stock !== null" :title="t('lowStock')">
          <template #extra>
            <router-link v-if="stockReportAllowed" to="/reports/quantity-alerts">{{ t('viewStockReport') }}</router-link>
          </template>
          <p class="card-description">{{ t('stockScope') }}</p>
          <ul v-if="snapshot.low_stock.length" class="overview-list stock-list">
            <li v-for="item in snapshot.low_stock" :key="item.id">
              <span class="stock-warning"><WarningOutlined aria-hidden="true" /></span>
              <div class="stock-description">
                <strong>{{ item.name }}</strong>
                <small>{{ [item.variant, item.warehouse].filter(Boolean).join(' · ') }}</small>
              </div>
              <div class="stock-quantity">
                <strong>{{ t('units', { count: number(item.quantity) }) }}</strong>
                <small>{{ t('stockThreshold', { count: number(item.threshold) }) }}</small>
              </div>
            </li>
          </ul>
          <a-empty v-else :description="t('stockHealthy')" />
        </a-card>
      </div>
      <div v-else class="initial-loading" aria-hidden="true" />
    </a-spin>
  </div>
</template>

<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { theme } from 'ant-design-vue';
import { ReloadOutlined, ShoppingCartOutlined, ShoppingOutlined, RollbackOutlined, UndoOutlined, ArrowRightOutlined, ArrowDownOutlined, ArrowUpOutlined, FileTextOutlined, CalculatorOutlined, WalletOutlined, SwapOutlined, WarningOutlined, ShopOutlined } from '@ant-design/icons-vue';
import { useI18n } from 'vue-i18n';
import http from '../lib/http';
import { useAuthStore } from '../stores/auth';
import { useFormat } from '../composables/useFormat';
import { isEntryAllowed } from '../lib/saasAccess';
import { moduleKeyForPath } from '../config/modules';

const { t, locale } = useI18n({
  useScope: 'local',
  fallbackLocale: 'en',
  messages: {
    ar: {
      title: 'نظرة عامة على التشغيل',
      description: 'تابع مبيعات اليوم وقارن أداء الفروع والمخازن.',
      location: 'الفرع أو المخزن',
      allLocations: 'كل الفروع والمخازن',
      period: 'فترة المقارنة',
      week: 'آخر ٧ أيام',
      month: 'آخر ٣٠ يومًا',
      refresh: 'تحديث',
      loadFailed: 'تعذر تحميل لوحة التحكم. اضغط تحديث للمحاولة مرة أخرى.',
      today: 'ملخص اليوم',
      updated: 'آخر تحديث {time}',
      sales: 'المبيعات',
      purchases: 'المشتريات',
      sale_returns: 'مرتجعات المبيعات',
      purchase_returns: 'مرتجعات المشتريات',
      branches: 'مقارنة الفروع والمخازن',
      currentStock: 'المخزون الحالي',
      units: '{count} وحدة',
      trend: 'اتجاه المبيعات والمشتريات',
      payments: 'حركة المدفوعات',
      paymentScope: 'مدفوعات البيع والشراء والمرتجعات خلال الفترة.',
      received: 'المدفوعات الداخلة',
      sent: 'المدفوعات الخارجة',
      rankings: 'الأكثر مبيعًا وأفضل العملاء',
      products: 'المنتجات',
      categories: 'التصنيفات',
      sizes: 'المقاسات',
      colors: 'الألوان',
      materials: 'الخامات',
      seasons: 'المواسم',
      customers: 'العملاء',
      customerRevenue: 'ترتيب العملاء حسب إجمالي قيمة المبيعات.',
      recent: 'أحدث عمليات البيع',
      empty: 'لا توجد بيانات لهذا الاختيار.',
      cashierTreasury: 'يومية الكاشير والتوريد',
      quickActions: 'اختصارات العمل',
      newSale: 'فاتورة بيع جديدة',
      pointOfSale: 'نقطة البيع',
      onlineOrders: 'طلبات المتجر',
      stockTransfers: 'تحويلات المخزون',
      finance: 'الحسابات والتقارير',
      viewStockReport: 'تقرير نواقص المخزون',
      periodSummary: 'أداء الفترة المختارة',
      invoices: 'فواتير البيع',
      average_sale: 'متوسط الفاتورة',
      unpaid: 'متبقي للتحصيل',
      completedSalesHint: 'قيمة المبيعات المكتملة',
      invoicesHint: 'عدد الفواتير المكتملة',
      averageHint: 'المبيعات ÷ عدد الفواتير',
      unpaidHint: 'المتبقي من فواتير الفترة',
      lowStock: 'أصناف تحتاج متابعة',
      stockScope: 'أقل خمسة أرصدة وصلت لحد التنبيه في الفروع المختارة. الأرصدة الحالية لا ترتبط بفترة المبيعات.',
      stockThreshold: 'حد التنبيه: {count}',
      stockHealthy: 'لا توجد أصناف عند حد التنبيه في الفروع المختارة.',
    },
    en: {
      title: 'Business overview',
      description: 'Track today’s sales and compare branches and warehouses.',
      location: 'Branch or warehouse',
      allLocations: 'All branches and warehouses',
      period: 'Comparison period',
      week: 'Last 7 days',
      month: 'Last 30 days',
      refresh: 'Refresh',
      loadFailed: 'Could not load the dashboard. Select Refresh to try again.',
      today: 'Today at a glance',
      updated: 'Last updated {time}',
      sales: 'Sales',
      purchases: 'Purchases',
      sale_returns: 'Sales returns',
      purchase_returns: 'Purchase returns',
      branches: 'Branch and warehouse comparison',
      currentStock: 'Current stock',
      units: '{count} units',
      trend: 'Sales and purchase trend',
      payments: 'Payment activity',
      paymentScope: 'Payments for sales, purchases and returns in this period.',
      received: 'Payments received',
      sent: 'Payments sent',
      rankings: 'Sales rankings',
      products: 'Products',
      categories: 'Categories',
      sizes: 'Sizes',
      colors: 'Colors',
      materials: 'Materials',
      seasons: 'Seasons',
      customers: 'Customers',
      customerRevenue: 'Customers ranked by total sales value.',
      recent: 'Latest sales',
      empty: 'No data for this selection.',
      cashierTreasury: 'Cashier shifts and treasury',
      quickActions: 'Quick actions',
      newSale: 'New sales invoice',
      pointOfSale: 'Point of sale',
      onlineOrders: 'Online orders',
      stockTransfers: 'Stock transfers',
      finance: 'Accounts and reports',
      viewStockReport: 'Low stock report',
      periodSummary: 'Selected period at a glance',
      invoices: 'Sales invoices',
      average_sale: 'Average invoice',
      unpaid: 'Awaiting collection',
      completedSalesHint: 'Completed sales value',
      invoicesHint: 'Completed invoices',
      averageHint: 'Sales divided by invoice count',
      unpaidHint: 'Unpaid balance on period invoices',
      lowStock: 'Stock to follow up',
      stockScope: 'Five lowest balances at or below their alert threshold in selected locations. Current stock is independent of the sales period.',
      stockThreshold: 'Alert threshold: {count}',
      stockHealthy: 'No items at the alert threshold in selected locations.',
    },
  },
});

const auth = useAuthStore();
const { date, money } = useFormat();
const { token } = theme.useToken();
const themeColors = computed(() => ({
  '--overview-muted': token.value.colorTextSecondary,
  '--overview-line': token.value.colorBorderSecondary,
  '--overview-accent': token.value.colorPrimary,
  '--overview-control-bg': token.value.colorBgContainer,
  '--overview-control-border': token.value.colorBorder,
  '--overview-text': token.value.colorText,
  '--overview-surface': token.value.colorBgContainer,
  '--overview-soft': token.value.colorFillQuaternary,
  '--overview-radius': `${token.value.borderRadiusLG}px`,
}));

// `tone` only picks the icon chip colour.
const dailyMetrics = [
  { key: 'sales', icon: ShoppingCartOutlined, tone: 'primary' },
  { key: 'purchases', icon: ShoppingOutlined, tone: 'green' },
  { key: 'sale_returns', icon: RollbackOutlined, tone: 'amber' },
  { key: 'purchase_returns', icon: UndoOutlined, tone: 'blue' },
];
const periodMetrics = [
  { key: 'sales', icon: ShoppingCartOutlined, hint: 'completedSalesHint', tone: 'primary' },
  { key: 'invoices', icon: FileTextOutlined, hint: 'invoicesHint', tone: 'blue' },
  { key: 'average_sale', icon: CalculatorOutlined, hint: 'averageHint', tone: 'green' },
  { key: 'unpaid', icon: WalletOutlined, hint: 'unpaidHint', tone: 'amber' },
];
const actionEntries = [
  { key: 'cashierTreasury', to: '/cashier-treasury', permissions: ['Pos_view', 'account', 'transfer_money', 'accounting_dashboard'], icon: WalletOutlined },
  { key: 'newSale', to: '/sales/create', permissions: ['Sales_add'], icon: FileTextOutlined },
  { key: 'pointOfSale', to: '/pos', permissions: ['Pos_view'], icon: ShoppingCartOutlined },
  { key: 'onlineOrders', to: '/store/orders', permissions: ['Orders_view'], icon: ShopOutlined },
  { key: 'stockTransfers', to: '/transfers', permissions: ['transfer_view'], icon: SwapOutlined },
  { key: 'finance', to: '/accounting-v2/dashboard', permissions: ['accounting_dashboard'], icon: WalletOutlined },
  { key: 'viewStockReport', to: '/reports/quantity-alerts', permissions: ['Reports_quantity_alerts'], icon: WarningOutlined },
];
function actionAllowed(action) {
  return isEntryAllowed(action, auth)
    && auth.moduleEnabled(moduleKeyForPath(action.to))
    && auth.adminPathEnabled(action.to);
}
const quickActions = computed(() => actionEntries.filter(actionAllowed));
const stockReportAllowed = computed(() => actionAllowed(actionEntries.find(action => action.key === 'viewStockReport')));
const rankingKeys = ['products', 'categories', 'sizes', 'colors', 'materials', 'seasons', 'customers'];
const trendKeys = ['sales', 'purchases'];
const period = ref('month');
const warehouseId = ref('');
const warehouses = ref([]);
const rankBy = ref('products');
const trendBy = ref('sales');
const snapshot = ref(null);
const loading = ref(false);
const loadFailed = ref(false);
let refreshTimer;

const periodLabel = computed(() => t(period.value));
const ranking = computed(() => snapshot.value?.rankings[rankBy.value] ?? []);
// Bar length relative to the top entry (visual only; the figure is shown).
const rankMax = computed(() => Math.max(0, ...ranking.value.map(entry => Number(entry.value) || 0)));
function rankShare(value) {
  if (!rankMax.value) return '0%';
  return `${Math.max(3, Math.round(((Number(value) || 0) / rankMax.value) * 100))}%`;
}
const updatedTime = computed(() => new Intl.DateTimeFormat(locale.value, {
  hour: 'numeric', minute: '2-digit', timeZone: auth.user?.timezone || undefined,
}).format(new Date(snapshot.value.updated_at)));
const quantityFormat = computed(() => new Intl.NumberFormat(locale.value, { maximumFractionDigits: 3 }));

function number(value) {
  return quantityFormat.value.format(Number(value));
}

const trendValues = computed(() => snapshot.value?.trend.map(day => day[trendBy.value]) ?? []);
const hasTradingActivity = computed(() => trendValues.value.some(value => value !== 0));
const chartSeries = computed(() => [{ name: t(trendBy.value), data: trendValues.value }]);
const chartOptions = computed(() => ({
  chart: {
    foreColor: token.value.colorTextSecondary,
    fontFamily: 'inherit',
    toolbar: { show: false },
    zoom: { enabled: false },
    animations: { enabled: false },
  },
  colors: [trendBy.value === 'sales' ? token.value.colorPrimary : '#23866d'],
  dataLabels: { enabled: false },
  stroke: { curve: 'smooth', width: 2.5 },
  fill: {
    type: 'gradient',
    gradient: { shadeIntensity: 0, opacityFrom: 0.28, opacityTo: 0.02, stops: [0, 95] },
  },
  markers: { size: 0, hover: { size: 5 } },
  legend: { show: false },
  grid: {
    borderColor: token.value.colorBorderSecondary,
    strokeDashArray: 4,
    xaxis: { lines: { show: false } },
    padding: { left: 8, right: 8 },
  },
  xaxis: {
    categories: snapshot.value.trend.map(day => date(day.date, 'DD/MM')),
    tickAmount: 6,
    axisBorder: { show: false },
    axisTicks: { show: false },
  },
  yaxis: { labels: { formatter: number } },
  tooltip: { y: { formatter: money } },
}));

async function load() {
  if (loading.value) return;
  loading.value = true;
  loadFailed.value = false;
  try {
    snapshot.value = await http.get('dashboard/overview', {
      period: period.value,
      warehouse_id: warehouseId.value || undefined,
    });
    warehouses.value = snapshot.value.warehouses;
  } catch (error) {
    console.error('Could not load the dashboard overview', error);
    snapshot.value = null;
    loadFailed.value = true;
  } finally {
    loading.value = false;
  }
}

onMounted(() => {
  load();
  refreshTimer = window.setInterval(() => {
    if (!document.hidden && !loadFailed.value) load();
  }, 60000);
});
onUnmounted(() => window.clearInterval(refreshTimer));
</script>

<style scoped>
.overview {
  max-width: 1440px;
  margin-inline: auto;
  /* Icon-chip tones (light/dark safe: tinted backgrounds, saturated icons). */
  --tone-green: #16a34a;
  --tone-amber: #ca8a04;
  --tone-blue: #0284c7;
  --tone-red: #dc2626;
}
.tone-primary { --tone: var(--overview-accent); }
.tone-green { --tone: var(--tone-green); }
.tone-amber { --tone: var(--tone-amber); }
.tone-blue { --tone: var(--tone-blue); }
.tone-red { --tone: var(--tone-red); }

/* ---------- header ---------- */
.overview-header, .section-heading {
  display: flex;
  justify-content: space-between;
  align-items: end;
  gap: 12px;
}
.overview-header { margin-bottom: 20px; flex-wrap: wrap; }
.overview-header h1 {
  font-size: clamp(22px, 2.4vw, 28px);
  font-weight: 700;
  letter-spacing: -0.01em;
  margin: 0 0 4px;
  color: var(--overview-text);
}
.overview-header p, .section-heading span, .section-date, .card-description {
  color: var(--overview-muted);
}
.overview-header p { margin: 0; }
.overview-filters {
  display: flex;
  gap: 10px;
  flex-wrap: wrap;
  align-items: end;
}
.overview-filters label { display: grid; gap: 4px; color: var(--overview-muted); font-size: 12px; }
.overview-filters select {
  min-height: 36px;
  padding-inline: 12px 28px;
  border: 1px solid var(--overview-control-border);
  border-radius: 10px;
  background-color: var(--overview-control-bg);
  color: var(--overview-text);
  font: inherit;
  font-size: 14px;
  cursor: pointer;
  transition: border-color 150ms;
}
.overview-filters select:hover { border-color: var(--overview-accent); }
.overview-filters select:focus-visible { outline: 2px solid var(--overview-accent); outline-offset: 2px; }
.overview-filters :deep(.ant-btn) { height: 36px; }

/* ---------- quick actions ---------- */
.quick-actions { display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 22px; }
.quick-action {
  display: flex;
  align-items: center;
  gap: 10px;
  padding-block: 7px;
  padding-inline: 7px 14px;
  border: 1px solid var(--overview-line);
  border-radius: 999px;
  background: var(--overview-control-bg);
  color: var(--overview-text);
  font-weight: 500;
  transition: border-color 150ms, color 150ms, box-shadow 150ms;
}
.quick-action:hover {
  border-color: color-mix(in srgb, var(--overview-accent) 45%, transparent);
  color: var(--overview-accent);
  box-shadow: 0 4px 14px -8px color-mix(in srgb, var(--overview-accent) 60%, transparent);
}
.action-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 30px;
  height: 30px;
  flex: none;
  border-radius: 50%;
  color: var(--overview-accent);
  background: color-mix(in srgb, var(--overview-accent) 11%, transparent);
}
.action-arrow { font-size: 11px; opacity: .5; margin-inline-start: 6px; }
.action-arrow-rtl { transform: rotate(180deg); }

/* ---------- sections ---------- */
.overview-sections { display: grid; gap: 20px; }
.initial-loading { min-height: 140px; }
.section-heading { margin-bottom: 10px; }
.section-heading h2 { font-size: 16px; font-weight: 700; margin: 0; color: var(--overview-text); }
.section-heading span, .section-date { font-size: 12px; white-space: nowrap; }

/* ---------- KPI cards ---------- */
.summary-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; }
.summary-card { min-width: 0; }
.summary-card :deep(.ant-card-body) { display: grid; gap: 6px; padding: 16px 18px; }
.kpi-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 10px; }
.kpi-label { color: var(--overview-muted); font-size: 13px; font-weight: 500; }
.kpi-value {
  font-size: clamp(18px, 1.9vw, 26px);
  font-weight: 700;
  letter-spacing: -0.01em;
  line-height: 1.25;
  color: var(--overview-text);
  overflow-wrap: anywhere;
  font-variant-numeric: tabular-nums;
}
.period-card small { color: var(--overview-muted); font-size: 12px; }
.summary-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 38px;
  height: 38px;
  flex: none;
  border-radius: 12px;
  font-size: 17px;
  color: var(--tone);
  background: color-mix(in srgb, var(--tone) 12%, transparent);
}
/* Today: compact horizontal tiles (icon + label/value). */
.today-card :deep(.ant-card-body) { display: flex; align-items: center; gap: 12px; padding: 14px 16px; }
.today-text { display: grid; gap: 2px; min-width: 0; }
.today-card .kpi-value { font-size: clamp(16px, 1.5vw, 20px); }

/* ---------- cards & lists ---------- */
.overview-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 20px; }
.trend-grid { grid-template-columns: minmax(0, 2fr) minmax(0, 1fr); }
.overview-list { list-style: none; margin: 0; padding: 0; }
.branch-row {
  display: grid;
  grid-template-columns: minmax(0, 1.4fr) repeat(3, minmax(0, 1fr));
  align-items: center;
  gap: 10px;
  padding: 12px 4px;
}
.branch-header {
  padding: 8px 12px;
  margin-bottom: 2px;
  border-radius: 10px;
  background: var(--overview-soft);
  color: var(--overview-muted);
  font-size: 12px;
  font-weight: 600;
}
.overview-list > .branch-row { padding-inline: 12px; }
.branch-row + .branch-row, .recent-list li + li, .ranking-list li + li {
  border-top: 1px solid var(--overview-line);
}
.branch-row span { overflow-wrap: anywhere; font-variant-numeric: tabular-nums; }
.compact-label {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
}
.card-description { margin: 0 0 12px; font-size: 13px; }

.payment-list { display: grid; gap: 12px; margin: 0; }
.payment-item {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 12px;
  border-radius: 12px;
  background: var(--overview-soft);
}
.payment-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 36px;
  height: 36px;
  flex: none;
  border-radius: 50%;
  color: var(--tone);
  background: color-mix(in srgb, var(--tone) 13%, transparent);
}
.payment-list dt { color: var(--overview-muted); font-size: 13px; }
.payment-list dd {
  font-size: 20px;
  font-weight: 700;
  margin: 2px 0 0;
  color: var(--overview-text);
  overflow-wrap: anywhere;
  font-variant-numeric: tabular-nums;
}

.view-filters { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 14px; }
.view-filters :deep(.ant-btn) { border-radius: 999px; }

.ranking-list li { display: flex; align-items: center; gap: 12px; padding: 10px 0; }
.rank-number {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 26px;
  height: 26px;
  flex: none;
  border-radius: 8px;
  font-size: 12px;
  font-weight: 700;
  color: var(--overview-accent);
  background: color-mix(in srgb, var(--overview-accent) 10%, transparent);
}
.rank-body { flex: 1; min-width: 0; display: grid; gap: 6px; }
.rank-line { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; }
.rank-name { min-width: 0; overflow-wrap: anywhere; }
.rank-line strong { white-space: nowrap; font-variant-numeric: tabular-nums; }
.rank-bar { display: block; height: 4px; border-radius: 999px; background: var(--overview-soft); overflow: hidden; }
.rank-bar > span { display: block; height: 100%; border-radius: inherit; background: color-mix(in srgb, var(--overview-accent) 70%, transparent); }

.recent-list li { display: flex; align-items: center; gap: 12px; padding: 10px 0; }
.recent-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 34px;
  height: 34px;
  flex: none;
  border-radius: 10px;
  color: var(--overview-accent);
  background: color-mix(in srgb, var(--overview-accent) 10%, transparent);
}
.recent-body { flex: 1; min-width: 0; }
.recent-body a { font-weight: 600; }
.recent-list small { display: block; margin-top: 2px; color: var(--overview-muted); overflow-wrap: anywhere; }
.recent-amount { white-space: nowrap; font-variant-numeric: tabular-nums; }

.stock-list li { display: flex; align-items: center; gap: 12px; padding: 12px 0; }
.stock-list li + li { border-top: 1px solid var(--overview-line); }
.stock-warning {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 36px;
  height: 36px;
  flex: none;
  border-radius: 10px;
  color: #b77616;
  background: rgba(202, 138, 4, 0.13);
  font-size: 17px;
}
.stock-description { flex: 1; min-width: 0; }
.stock-list small { display: block; color: var(--overview-muted); margin-top: 3px; }
.stock-quantity { text-align: end; }
.stock-quantity strong { color: #b45309; font-variant-numeric: tabular-nums; }

@media (max-width: 1100px) {
  .summary-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 950px) {
  .overview-grid, .trend-grid { grid-template-columns: minmax(0, 1fr); }
}
@media (max-width: 580px) {
  .overview-header { align-items: stretch; }
  .overview-filters { width: 100%; }
  .overview-filters label { flex: 1 1 40%; min-width: 0; }
  .overview-filters select { width: 100%; min-width: 0; }
  .quick-actions { gap: 8px; }
  .quick-action { flex: 1 1 42%; min-width: 0; padding-inline: 5px 10px; font-size: 12px; gap: 8px; }
  .action-icon { width: 28px; height: 28px; }
  .action-arrow { margin-inline-start: auto; }
  .summary-grid { gap: 10px; }
  .summary-card :deep(.ant-card-body) { padding: 12px; }
  .today-card :deep(.ant-card-body) { flex-direction: column; align-items: flex-start; gap: 8px; }
  .summary-icon { width: 32px; height: 32px; border-radius: 10px; font-size: 15px; }
  .branch-row { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 6px; font-size: 13px; }
  .overview-list > .branch-row { padding-inline: 0; }
  .branch-header { display: none; }
  .branch-name { grid-column: 1 / -1; }
  .compact-label { position: static; width: auto; height: auto; clip-path: none; display: block; margin-bottom: 3px; color: var(--overview-muted); }
  .overview :deep(.ant-card-body) { padding: 12px; }
  .overview :deep(.ant-card-head) { padding-inline: 12px; }
  .overview :deep(.ant-card-head-title) { white-space: normal; }
}
</style>
