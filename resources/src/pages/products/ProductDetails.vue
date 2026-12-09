<template>
  <div class="page">
    <PageHeader :title="$t('ProductDetails')" :breadcrumb="[$t('Products'), $t('ProductDetails')]">
      <template #actions>
        <a-space wrap>
          <a-button @click="$router.push('/products')">
            <template #icon><ArrowLeftOutlined /></template>
            {{ $t('Back') }}
          </a-button>
          <a-button @click="printSheet">
            <template #icon><PrinterOutlined /></template>
            {{ $t('print') }}
          </a-button>
          <a-button :loading="pdfExporting" @click="exportPdfSheet">
            <template #icon><FilePdfOutlined /></template>
            {{ $t('PDF') }}
          </a-button>
          <a-button v-if="auth.can('products_edit')" type="primary" ghost @click="$router.push(`/products/${product.id}/edit`)">
            <template #icon><EditOutlined /></template>
            {{ $t('Edit') }}
          </a-button>
        </a-space>
      </template>
    </PageHeader>

    <div v-if="loading" style="display: flex; justify-content: center; padding: 96px 0">
      <a-spin size="large" />
    </div>

    <template v-else>
      <!-- ===== Hero ===== -->
      <a-card size="small" style="margin-bottom: 16px">
        <div class="pd-hero">
          <div class="pd-media">
            <a-carousel
              v-if="gallery.length > 1"
              ref="carouselRef" arrows class="pd-carousel"
              :after-change="i => (currentSlide = i)"
            >
              <template #prevArrow>
                <div class="pd-arrow pd-arrow-left"><LeftOutlined /></div>
              </template>
              <template #nextArrow>
                <div class="pd-arrow pd-arrow-right"><RightOutlined /></div>
              </template>
              <div v-for="(img, i) in gallery" :key="i">
                <div class="pd-img-wrap">
                  <img :src="img" :alt="product.name" class="pd-img" @error="onImgError" />
                </div>
              </div>
            </a-carousel>
            <div v-else class="pd-img-wrap">
              <img :src="mainImage" :alt="product.name" class="pd-img" @error="onImgError" />
            </div>
            <div v-if="gallery.length > 1" class="pd-thumbs">
              <img
                v-for="(img, i) in gallery" :key="i" :src="img" alt=""
                class="pd-thumb" :class="{ active: i === currentSlide }"
                @click="goToSlide(i)" @error="onImgError"
              />
            </div>
          </div>

          <div class="pd-info">
            <div class="pd-title">{{ product.name }}</div>
            <div class="pd-code">{{ product.code }}</div>

            <div class="pd-tags">
              <a-tag color="purple">{{ typeLabel }}</a-tag>
              <a-tag v-for="axis in product.axes || []" :key="axis.id" color="blue">{{ axis.name }}</a-tag>
              <a-tag v-if="product.category">{{ product.category }}</a-tag>
              <a-tag v-if="product.brand && product.brand !== 'N/D'">{{ product.brand }}</a-tag>
              <a-tag v-if="product.unit && product.unit !== '----'">{{ product.unit }}</a-tag>
              <a-tag v-if="product.is_batch_tracked" color="warning">{{ $t('Batches') }}</a-tag>
            </div>

            <div class="pd-stats">
              <div class="pd-stat">
                <div class="pd-stat-icon" style="background: rgba(82, 196, 26, 0.12); color: #52c41a"><DollarOutlined /></div>
                <div class="pd-stat-meta">
                  <div class="pd-stat-label">{{ $t('Price') }}</div>
                  <div class="pd-stat-value">{{ priceText }}</div>
                </div>
              </div>
              <div class="pd-stat">
                <div class="pd-stat-icon" style="background: rgba(22, 119, 255, 0.12); color: #1677ff"><TagOutlined /></div>
                <div class="pd-stat-meta">
                  <div class="pd-stat-label">{{ $t('Cost') }}</div>
                  <div class="pd-stat-value">{{ costText }}</div>
                </div>
              </div>
              <div v-if="product.wholesale_price" class="pd-stat">
                <div class="pd-stat-icon" style="background: rgba(33, 77, 53, 0.12); color: #214d35"><ShoppingOutlined /></div>
                <div class="pd-stat-meta">
                  <div class="pd-stat-label">{{ $t('Wholesale_Price') }}</div>
                  <div class="pd-stat-value">{{ money(product.wholesale_price) }}</div>
                </div>
              </div>
              <div v-if="showStock" class="pd-stat">
                <div class="pd-stat-icon" style="background: rgba(19, 194, 194, 0.12); color: #13c2c2"><InboxOutlined /></div>
                <div class="pd-stat-meta">
                  <div class="pd-stat-label">{{ $t('Stock') }}</div>
                  <div class="pd-stat-value" :style="{ color: lowStock ? '#faad14' : undefined }">{{ totalStock }}</div>
                </div>
              </div>
              <div class="pd-stat">
                <div class="pd-stat-icon" style="background: rgba(250, 173, 20, 0.14); color: #faad14"><WarningOutlined /></div>
                <div class="pd-stat-meta">
                  <div class="pd-stat-label">{{ $t('StockAlert') }}</div>
                  <div class="pd-stat-value">{{ product.stock_alert }}</div>
                </div>
              </div>
            </div>

            <div v-if="product.note" class="pd-note">{{ product.note }}</div>
          </div>
        </div>
      </a-card>

      <a-row :gutter="16">
        <!-- ===== All details ===== -->
        <a-col :xs="24" :lg="16">
          <a-card size="small" :title="$t('Details')" style="margin-bottom: 16px">
            <a-descriptions :column="{ xs: 1, sm: 2 }" size="small" bordered>
              <a-descriptions-item v-for="row in infoRows" :key="row.label" :label="row.label">
                {{ row.value }}
              </a-descriptions-item>
            </a-descriptions>
          </a-card>
        </a-col>

        <!-- ===== Barcode ===== -->
        <a-col :xs="24" :lg="8">
          <a-card size="small" :title="$t('Barcode')" style="margin-bottom: 16px">
            <div class="pd-barcode" ref="barcodeWrap">
              <BarcodeSvg
                :value="product.code"
                :format="product.Type_barcode || 'CODE128'"
                :height="56"
                :fontSize="14"
                textmargin="2"
                width="2"
              />
            </div>
            <div class="pd-barcode-meta">
              <a-tag style="margin: 0">{{ product.Type_barcode || 'CODE128' }}</a-tag>
              <span v-if="product.gtin" class="pd-gtin">{{ $t('Barcode_GTIN') }}: {{ product.gtin }}</span>
            </div>
          </a-card>
        </a-col>
      </a-row>

      <!-- Specs (the shop's own: الخامة، الحجم، بلد المنشأ…) -->
      <a-card v-if="(product.specs || []).length" size="small" :title="L.specs" style="margin-bottom: 16px" data-testid="pd-specs">
        <a-descriptions :column="{ xs: 1, sm: 2, lg: 3 }" size="small" bordered>
          <a-descriptions-item v-for="spec in product.specs" :key="spec.name" :label="spec.name">
            {{ specValue(spec) }}
          </a-descriptions-item>
        </a-descriptions>
      </a-card>

      <!-- Stock: the product or each variant × the branches, with totals -->
      <a-card
        v-if="stockTable"
        size="small" :title="$t('Warehouse_Stock')" style="margin-bottom: 16px" :body-style="{ padding: 0 }" data-testid="pd-stock"
      >
        <a-table
          :columns="stockTable.columns" :data-source="stockTable.rows" :pagination="false" size="middle"
          :row-key="r => r.key" :scroll="{ x: 'max-content' }" :row-class-name="r => (r.isTotal ? 'pd-total-row' : '')"
        >
          <template #bodyCell="{ column, record, text }">
            <template v-if="column.isQty">
              <span :class="{ 'pd-zero': !record.isTotal && Number(text) <= 0 }">{{ qty(text) }}</span>
            </template>
          </template>
        </a-table>
      </a-card>

      <!-- Variants -->
      <a-card
        v-if="variantsTable"
        size="small" :title="$t('Variants')" style="margin-bottom: 16px" :body-style="{ padding: 0 }" data-testid="pd-variants"
      >
        <a-table
          :columns="variantsTable.columns" :data-source="variantsTable.rows" :pagination="false" size="middle"
          :row-key="r => r.key" :scroll="{ x: 'max-content' }"
        />
      </a-card>

      <!-- Combined products (combos) -->
      <a-card
        v-if="(product.products_combo_data || []).length"
        size="small" :title="$t('Combined_Products')" style="margin-bottom: 16px" :body-style="{ padding: 0 }"
      >
        <a-table
          :columns="[
            { title: t('ProductName'), dataIndex: 'name', key: 'name' },
            { title: t('Quantity'), dataIndex: 'quantity', key: 'quantity', align: 'right' },
          ]"
          :data-source="product.products_combo_data" :pagination="false" size="middle" :row-key="(r, i) => i"
        />
      </a-card>

      <!-- Packs: box / carton (the piece itself sells under the item's code) -->
      <a-card
        v-if="packsTable"
        size="small" :title="$t('Multi_Pack_Selling')" style="margin-bottom: 16px" :body-style="{ padding: 0 }" data-testid="pd-packs"
      >
        <p class="pd-card-help">{{ L.packsHelp }}</p>
        <a-table
          :columns="packsTable.columns" :data-source="packsTable.rows" :pagination="false" size="middle"
          :row-key="r => r.key" :scroll="{ x: 'max-content' }"
        >
          <template #bodyCell="{ column, record }">
            <template v-if="column.key === 'barcode'">
              <code v-if="record.barcode" class="pd-code-chip">{{ record.barcode }}</code>
              <span v-else class="muted">—</span>
            </template>
            <template v-else-if="column.key === 'status'">
              <a-tag :color="record.is_active ? 'success' : 'default'">{{ record.is_active ? L.active : L.inactive }}</a-tag>
            </template>
          </template>
        </a-table>
      </a-card>

      <!-- Price levels: what each level pays (own price or the level's formula) -->
      <a-card
        v-if="levelsTable"
        size="small" :title="L.levels" style="margin-bottom: 16px" :body-style="{ padding: 0 }" data-testid="pd-levels"
      >
        <p class="pd-card-help">{{ L.levelsHelp }}</p>
        <a-table
          :columns="levelsTable.columns" :data-source="levelsTable.rows" :pagination="false" size="middle"
          :row-key="r => r.key" :scroll="{ x: 'max-content' }"
        >
          <template #headerCell="{ column }">
            <template v-if="column.level">
              <div>{{ column.level.name }}</div>
              <div class="pd-level-rule">{{ levelRule(column.level) }}</div>
            </template>
          </template>
          <template #bodyCell="{ column, record }">
            <template v-if="column.level">
              <span>{{ money(record.cells[column.level.id].price) }}</span>
              <a-tag v-if="record.cells[column.level.id].own" color="green" class="pd-own-tag">{{ L.own }}</a-tag>
            </template>
          </template>
        </a-table>
      </a-card>

      <!-- Batches -->
      <a-card
        v-if="product.is_batch_tracked"
        size="small" :title="$t('Batches')" :body-style="{ padding: 0 }"
      >
        <a-table
          :columns="batchColumns" :data-source="batches" :loading="batchesLoading"
          :pagination="false" size="middle" :row-key="r => r.id" :scroll="{ x: 'max-content' }"
        >
          <template #bodyCell="{ column, record }">
            <template v-if="column.key === 'expiry'">
              <span :style="{ color: expiryColor(record) }">{{ record.expiry_date || '—' }}</span>
              <div v-if="record.days_to_expiry !== null && record.days_to_expiry !== undefined" class="muted">
                {{ record.days_to_expiry < 0 ? $t('Expired') : `${$t('Expires_in')} ${record.days_to_expiry} ${$t('Days')}` }}
              </div>
            </template>
          </template>
          <template #emptyText>
            <a-empty :description="$t('No_Batches_Available')" style="padding: 24px 0" />
          </template>
        </a-table>
      </a-card>
    </template>
  </div>
</template>

<script setup>
/**
 * GET get_product_detail_api/{id} → flat product object incl. CountQTY
 * (single) / CountQTY_variants (rows {mag, variant?, qte}),
 * products_variants_data, products_combo_data, packs, warranty/guarantee
 * fields. Batch-tracked products also load GET product_batches
 * ?product_id&limit=200&SortField=expiry_date&SortType=asc → {batches,
 * expiry_warning_days}.
 *
 * Print + PDF render the same data as the page: `infoRows` (the Details
 * card) and `buildSections()` (every table below it). The barcode is the
 * on-screen BarcodeSvg — its rendered <svg> is cloned into the print popup
 * and rasterized to PNG for jsPDF.
 */
import { ref, computed, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { message } from 'ant-design-vue';
import { useI18n } from 'vue-i18n';
import {
  ArrowLeftOutlined, EditOutlined, DollarOutlined, TagOutlined,
  ShoppingOutlined, InboxOutlined, WarningOutlined, PrinterOutlined, FilePdfOutlined,
  LeftOutlined, RightOutlined,
} from '@ant-design/icons-vue';
import PageHeader from '../../components/PageHeader.vue';
import BarcodeSvg from '../../components/BarcodeSvg.vue';
import { useAuthStore } from '../../stores/auth';
import { useFormat } from '../../composables/useFormat';
import http from '../../lib/http';
import { apiError } from '../../lib/apiError';

const { t, locale } = useI18n();
const { money } = useFormat();
const auth = useAuthStore();
const route = useRoute();
const router = useRouter();

const loading = ref(true);
const product = ref({});
const barcodeWrap = ref(null);
const pdfExporting = ref(false);

// ---- image gallery ----
// All product images as one carousel: the gallery (API `images`, main image
// first), the legacy comma-joined `image` column as fallback, plus every
// variant's own image — deduped, `no-image.png` excluded.
const NO_IMAGE = '/images/products/no-image.png';
const gallery = computed(() => {
  const p = product.value;
  const files = [];
  const push = f => {
    const c = String(f || '').trim();
    if (c && c !== 'no-image.png' && !files.includes(c)) files.push(c);
  };
  const base = Array.isArray(p.images) && p.images.length
    ? p.images
    : String(p.image || '').split(',');
  base.forEach(push);
  (p.products_variants_data || []).forEach(v => push(v.image));
  return files.length ? files.map(f => `/images/products/${f}`) : [NO_IMAGE];
});
const carouselRef = ref(null);
const currentSlide = ref(0);
// The image currently in view — the print sheet and PDF reuse it.
const mainImage = computed(() => gallery.value[currentSlide.value] || gallery.value[0] || NO_IMAGE);
function goToSlide(i) {
  currentSlide.value = i;
  carouselRef.value?.goTo(i);
}
function onImgError(e) {
  if (e?.target) e.target.src = NO_IMAGE;
}

// ---- labels for the newer sections ----
const L = computed(() => locale.value === 'ar' ? {
  specs: 'المواصفات', levels: 'أسعار الشرائح', own: 'سعر خاص', total: 'الإجمالي', perPiece: 'سعر القطعة',
  pieces: 'عدد القطع', packBarcode: 'باركود العبوة', status: 'الحالة', active: 'شغالة', inactive: 'موقوفة',
  item: 'الصنف', wholesale: 'الجملة', min: 'أقل سعر', stock: 'المخزون',
  packsHelp: 'القطعة بتتباع بكود الصنف نفسه. العبوات دي ليها سعرها، ولو ليها باركود: مسحه في نقطة البيع بيبيع العبوة كلها.',
  levelsHelp: 'السعر اللي كل شريحة بتدفعه في القطعة. «سعر خاص» = متحدد للصنف ده؛ غير كده محسوب من قاعدة الشريحة. ميقلش عن أقل سعر بيع.',
  retail: 'القطاعي', wholesaleBase: 'الجملة',
  types: { is_single: 'صنف عادي', is_variant: 'بمتغيرات', is_service: 'خدمة', is_combo: 'مجموعة' },
} : {
  specs: 'Specs', levels: 'Price levels', own: 'Own price', total: 'Total', perPiece: 'Per piece',
  pieces: 'Pieces', packBarcode: 'Pack barcode', status: 'Status', active: 'Active', inactive: 'Stopped',
  item: 'Item', wholesale: 'Wholesale', min: 'Min. price', stock: 'Stock',
  packsHelp: 'The piece sells under the item\'s own code. These packs have their own price; with a barcode, scanning it at the till sells the whole pack.',
  levelsHelp: 'What each level pays per piece. «Own price» is set for this item; otherwise it follows the level\'s rule. Never below the minimum price.',
  retail: 'retail', wholesaleBase: 'wholesale',
  types: { is_single: 'Standard', is_variant: 'With variants', is_service: 'Service', is_combo: 'Combo' },
});
const typeLabel = computed(() => L.value.types[product.value.type] || product.value.type_name || product.value.type);
const num = v => Number(String(v ?? '').replace(/,/g, '')) || 0;
const qty = v => {
  const n = Number(v) || 0;
  return Number.isInteger(n) ? String(n) : n.toFixed(3).replace(/0+$/, '').replace(/\.$/, '');
};
const range = (lo, hi) => (Math.abs(lo - hi) < 0.005 ? money(lo) : `${money(lo)} – ${money(hi)}`);
const priceText = computed(() => {
  const r = product.value.price_range;
  return r ? range(r.price_min, r.price_max) : money(product.value.price);
});
const costText = computed(() => {
  const r = product.value.price_range;
  return r ? range(r.cost_min, r.cost_max) : money(product.value.cost);
});
const specValue = spec => [spec.value, spec.unit].filter(Boolean).join(' ');
function levelRule(level) {
  const base = level.price_type === 'wholesale' ? L.value.wholesaleBase : L.value.retail;
  return Number(level.discount_pct) > 0 ? `${base} − ${Number(level.discount_pct)}%` : base;
}

// ---- stock: rows = the product or each variant, columns = branches ----
const stockTable = computed(() => {
  const m = product.value.stock_matrix;
  if (!m || !(m.rows || []).length || !(m.warehouses || []).length) return null;
  const isVariant = product.value.type === 'is_variant';
  const columns = [
    { title: isVariant ? t('Variant') : L.value.item, dataIndex: 'name', key: 'name', fixed: 'left' },
    ...m.warehouses.map(w => ({ title: w.name, dataIndex: `w${w.id}`, key: `w${w.id}`, align: 'right', isQty: true })),
    ...(m.warehouses.length > 1 ? [{ title: L.value.total, dataIndex: 'total', key: 'total', align: 'right', isQty: true }] : []),
  ];
  const rows = m.rows.map(r => ({
    key: `v${r.id}`, name: isVariant ? r.name : (r.code || r.name), total: r.total,
    ...Object.fromEntries(m.warehouses.map(w => [`w${w.id}`, r.qty[w.id] ?? 0])),
  }));
  if (rows.length > 1) {
    rows.push({
      key: 'total', isTotal: true, name: L.value.total, total: m.total,
      ...Object.fromEntries(m.warehouses.map(w => [`w${w.id}`, m.totals[w.id] ?? 0])),
    });
  }
  return { columns, rows };
});
const showStock = computed(() => ['is_single', 'is_variant'].includes(product.value.type));
const totalStock = computed(() => {
  if (product.value.stock_matrix) return qty(product.value.stock_matrix.total);
  const rows = product.value.type === 'is_variant'
    ? (product.value.CountQTY_variants || [])
    : (product.value.CountQTY || []);
  return rows.reduce((s, r) => s + (Number(r.qte) || 0), 0);
});

// ---- variants: their axis values, prices and stock ----
const variantsTable = computed(() => {
  const list = product.value.products_variants_data || [];
  if (!list.length) return null;
  const axes = product.value.axes || [];
  const stock = Object.fromEntries(((product.value.stock_matrix || {}).rows || []).map(r => [r.id, r.total]));
  const showWholesale = list.some(v => num(v.wholesale) > 0);
  const showMin = list.some(v => num(v.min_price) > 0);
  const columns = [
    ...(axes.length
      ? axes.map(a => ({ title: a.name, dataIndex: `a${a.id}`, key: `a${a.id}` }))
      : [{ title: t('Name'), dataIndex: 'name', key: 'name' }]),
    { title: t('Code'), dataIndex: 'code', key: 'code' },
    { title: t('Cost'), dataIndex: 'cost', key: 'cost', align: 'right' },
    { title: t('Price'), dataIndex: 'price', key: 'price', align: 'right' },
    ...(showWholesale ? [{ title: L.value.wholesale, dataIndex: 'wholesale', key: 'wholesale', align: 'right' }] : []),
    ...(showMin ? [{ title: L.value.min, dataIndex: 'min_price', key: 'min_price', align: 'right' }] : []),
    ...(product.value.stock_matrix ? [{ title: L.value.stock, dataIndex: 'stock', key: 'stock', align: 'right' }] : []),
  ];
  const rows = list.map((v, i) => ({
    ...v, key: v.id || i, stock: qty(stock[v.id] ?? 0),
    wholesale: num(v.wholesale) > 0 ? v.wholesale : '—', min_price: num(v.min_price) > 0 ? v.min_price : '—',
    ...Object.fromEntries(axes.map(a => [`a${a.id}`, (a.values || {})[v.id] || '—'])),
  }));
  return { columns, rows };
});

// ---- packs: only real packs (box, carton); the default one is the piece itself ----
const packsTable = computed(() => {
  const list = (product.value.packs || []).filter(x => !x.is_default);
  if (!list.length) return null;
  const withVariant = list.some(x => x.variant_name);
  const columns = [
    ...(withVariant ? [{ title: t('Variant'), dataIndex: 'variant_name', key: 'variant_name' }] : []),
    { title: t('Pack_Name'), dataIndex: 'name', key: 'name' },
    { title: L.value.packBarcode, dataIndex: 'barcode', key: 'barcode' },
    { title: L.value.pieces, dataIndex: 'multiplier', key: 'multiplier', align: 'right' },
    { title: t('Selling_Price'), dataIndex: 'priceText', key: 'priceText', align: 'right' },
    { title: L.value.perPiece, dataIndex: 'perPiece', key: 'perPiece', align: 'right' },
    { title: L.value.status, key: 'status', align: 'center' },
  ];
  const rows = list.map((x, i) => ({
    ...x, key: x.id || i, priceText: money(num(x.price)),
    perPiece: Number(x.multiplier) > 0 ? money(num(x.price) / Number(x.multiplier)) : '—',
  }));
  return { columns, rows };
});

// ---- price levels: rows = the product or each variant, columns = levels ----
const levelsTable = computed(() => {
  const levels = product.value.price_levels || [];
  if (!levels.length || !(levels[0].items || []).length) return null;
  const isVariant = product.value.type === 'is_variant';
  const columns = [
    { title: isVariant ? t('Variant') : L.value.item, dataIndex: 'name', key: 'name', fixed: 'left' },
    ...levels.map(level => ({ title: level.name, key: `l${level.id}`, level, align: 'right' })),
  ];
  const rows = levels[0].items.map((item, i) => ({
    key: item.variant_id || `p${i}`,
    name: isVariant ? item.name : (product.value.code || product.value.name),
    cells: Object.fromEntries(levels.map(level => [level.id, level.items[i]])),
  }));
  return { columns, rows };
});
const lowStock = computed(() => showStock.value && totalStock.value <= Number(product.value.stock_alert || 0));
const batches = ref([]);
const batchesLoading = ref(false);
const expiryWarningDays = ref(30);

// ---- full details (drives the Details card, the print sheet and the PDF) ----
const infoRows = computed(() => {
  const p = product.value;
  const joinList = (list, single) => {
    const arr = Array.isArray(list)
      ? list.map(x => (x && typeof x === 'object' ? x.name : x)).filter(Boolean)
      : [];
    return arr.length ? arr.join(', ') : (single || '');
  };
  // API sends 'Exclusive'/'Inclusive' as strings; legacy rows may carry 1/2.
  const taxMethod = String(p.tax_method) === '1' ? 'Exclusive'
    : String(p.tax_method) === '2' ? 'Inclusive' : (p.tax_method || '');
  const rows = [
    { label: t('CodeProduct'), value: p.code },
    { label: t('Barcode_GTIN'), value: p.gtin },
    { label: t('Type'), value: typeLabel.value },
    { label: t('Brand'), value: p.brand === 'N/D' ? '' : p.brand },
    { label: t('Categories'), value: joinList(p.categories, p.category) },
    { label: t('SubCategorie'), value: joinList(p.subcategories, p.sub_category) },
    { label: t('Unit'), value: p.unit === '----' ? '' : p.unit },
    { label: t('Cost'), value: costText.value },
    { label: t('Price'), value: priceText.value },
    { label: t('Wholesale_Price'), value: p.wholesale_price ? money(p.wholesale_price) : '' },
    { label: t('Min_Selling_Price'), value: p.min_price ? money(p.min_price) : '' },
    { label: t('Discount'), value: parseFloat(p.discount) ? p.discount : '' },
    { label: t('Tax'), value: p.taxe !== undefined && p.taxe !== null ? `${p.taxe} (${taxMethod})` : '' },
    { label: t('StockAlert'), value: p.stock_alert },
    { label: t('Points'), value: Number(p.points) ? p.points : '' },
    { label: t('Weight'), value: p.weight },
    { label: t('BarcodeSymbology'), value: p.Type_barcode },
    { label: t('Size_Guide'), value: p.size_guide?.name },
    { label: t('Warranty'), value: p.warranty_period ? `${p.warranty_period} ${p.warranty_unit || ''}` : '' },
    { label: t('Guarantee_Period'), value: p.has_guarantee && p.guarantee_period ? `${p.guarantee_period} ${p.guarantee_unit || ''}` : '' },
    { label: t('WarrantyTerms'), value: p.warranty_terms },
    { label: t('Note'), value: p.note },
  ];
  return rows.filter(r => r.value !== undefined && r.value !== null && String(r.value).trim() !== '');
});

// Every table section below the Details card, as plain head/rows — shared by
// the print sheet and the PDF so they always match the page.
function buildSections() {
  const p = product.value;
  const secs = [];
  // A table section from one of the page's tables (same columns and rows).
  const fromTable = (title, table, cell = (col, row) => row[col.dataIndex]) => table && secs.push({
    title,
    head: table.columns.map(c => (c.level ? `${c.level.name} (${levelRule(c.level)})` : c.title)),
    rows: table.rows.map(row => table.columns.map(col => {
      const v = cell(col, row);
      return col.isQty ? qty(v) : (v ?? '');
    })),
  });
  if ((p.specs || []).length) {
    secs.push({ title: L.value.specs, head: [t('Name'), t('Value') || ''], rows: p.specs.map(s => [s.name, specValue(s)]) });
  }
  fromTable(t('Warehouse_Stock'), stockTable.value);
  fromTable(t('Variants'), variantsTable.value);
  if ((p.products_combo_data || []).length) {
    secs.push({
      title: t('Combined_Products'),
      head: [t('ProductName'), t('CodeProduct'), t('Quantity')],
      rows: p.products_combo_data.map(c => [c.name, c.code, c.quantity]),
    });
  }
  fromTable(t('Multi_Pack_Selling'), packsTable.value, (col, row) => (
    col.key === 'status' ? (row.is_active ? L.value.active : L.value.inactive) : (col.key === 'barcode' ? (row.barcode || '—') : row[col.dataIndex])
  ));
  fromTable(L.value.levels, levelsTable.value, (col, row) => (
    col.level ? `${money(row.cells[col.level.id].price)}${row.cells[col.level.id].own ? ` (${L.value.own})` : ''}` : row[col.dataIndex]
  ));
  if (p.is_batch_tracked && batches.value.length) {
    secs.push({
      title: t('Batches'),
      head: [t('Batch_No'), t('warehouse'), t('Quantity'), t('Mfg_Date'), t('Expiry_Date')],
      rows: batches.value.map(b => [b.batch_no, b.warehouse_name, b.qty, b.mfg_date || '', b.expiry_date || '']),
    });
  }
  return secs;
}

// ---- Print ----
function printSheet() {
  const w = window.open('', '_blank', 'height=700,width=900');
  if (!w) {
    message.warning(t('Popup_blocked_allow_printing'));
    return;
  }
  const esc = s => String(s ?? '').replace(/[&<>"]/g, c => (
    { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]
  ));
  const p = product.value;
  const svg = barcodeWrap.value?.querySelector('svg');
  const barcodeHtml = svg ? svg.outerHTML : '';
  const imgHtml = mainImage.value && !mainImage.value.endsWith('no-image.png')
    ? `<img class="photo" src="${window.location.origin}${mainImage.value}" alt="" />`
    : '';
  const infoHtml = infoRows.value
    .map(r => `<tr><th>${esc(r.label)}</th><td>${esc(r.value)}</td></tr>`)
    .join('');
  const sectionsHtml = buildSections().map(s => `
    <div class="section-title">${esc(s.title)}</div>
    <table class="data">
      <thead><tr>${s.head.map(h => `<th>${esc(h)}</th>`).join('')}</tr></thead>
      <tbody>${s.rows.map(r => `<tr>${r.map(v => `<td>${esc(v)}</td>`).join('')}</tr>`).join('')}</tbody>
    </table>`).join('');

  w.document.write(`<!doctype html><html><head>
    <title>${esc(p.name)}</title>
    <style>
      @page { size: A4 portrait; margin: 12mm; }
      * { box-sizing: border-box; }
      body { margin: 0; font-family: Arial, Helvetica, sans-serif; color: #1f2937; font-size: 12px; }
      .head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px;
              border-bottom: 3px solid #214d35; padding-bottom: 12px; margin-bottom: 14px; }
      .title { font-size: 22px; font-weight: 700; margin: 0; }
      .code { color: #6b7280; margin-top: 2px; font-size: 13px; }
      .barcode-box { text-align: center; flex: none; }
      .media { display: flex; gap: 16px; align-items: flex-start; margin-bottom: 14px; }
      .photo { width: 110px; height: 110px; object-fit: contain; border: 1px solid #e5e7eb; border-radius: 8px; }
      table.info { border-collapse: collapse; width: 100%; }
      table.info th, table.info td { border: 1px solid #e5e7eb; padding: 5px 8px; text-align: left; }
      table.info th { background: #f5f3ff; width: 32%; font-weight: 600; }
      .section-title { font-size: 13px; font-weight: 700; color: #214d35; margin: 16px 0 6px; }
      table.data { border-collapse: collapse; width: 100%; }
      table.data th, table.data td { border: 1px solid #e5e7eb; padding: 5px 8px; text-align: left; }
      table.data th { background: #214d35; color: #fff; font-weight: 600; }
      table.data tr:nth-child(even) td { background: #fafafa; }
    </style></head><body>
    <div class="head">
      <div>
        <div class="title">${esc(p.name)}</div>
        <div class="code">${esc(p.code)}${p.gtin ? ' &nbsp;·&nbsp; ' + esc(p.gtin) : ''}</div>
      </div>
      <div class="barcode-box">${barcodeHtml}</div>
    </div>
    <div class="media">
      ${imgHtml}
      <table class="info"><tbody>${infoHtml}</tbody></table>
    </div>
    ${sectionsHtml}
    </body></html>`);
  w.document.close();
  w.focus();
  // Give the product image time to load before the dialog opens.
  setTimeout(() => { w.print(); }, 600);
}

// ---- PDF export ----
function svgToPng(svg) {
  return new Promise((resolve) => {
    try {
      const xml = new XMLSerializer().serializeToString(svg);
      const img = new Image();
      img.onload = () => {
        const wPx = img.width || 300;
        const hPx = img.height || 100;
        const canvas = document.createElement('canvas');
        canvas.width = wPx * 2;
        canvas.height = hPx * 2;
        const ctx = canvas.getContext('2d');
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
        resolve({ url: canvas.toDataURL('image/png'), w: wPx, h: hPx });
      };
      img.onerror = () => resolve(null);
      img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(xml);
    } catch (e) {
      resolve(null);
    }
  });
}

function imageToPng(src) {
  return new Promise((resolve) => {
    if (!src || src.endsWith('no-image.png')) return resolve(null);
    const img = new Image();
    img.onload = () => {
      try {
        const canvas = document.createElement('canvas');
        canvas.width = img.naturalWidth;
        canvas.height = img.naturalHeight;
        const ctx = canvas.getContext('2d');
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        ctx.drawImage(img, 0, 0);
        resolve({ url: canvas.toDataURL('image/jpeg', 0.9), w: img.naturalWidth, h: img.naturalHeight });
      } catch (e) {
        resolve(null);
      }
    };
    img.onerror = () => resolve(null);
    img.src = src;
  });
}

async function exportPdfSheet() {
  if (pdfExporting.value) return;
  pdfExporting.value = true;
  try {
    const [{ jsPDF }, autoTableMod] = await Promise.all([
      import('jspdf'),
      import('jspdf-autotable'),
    ]);
    const autoTable = autoTableMod.default || autoTableMod.autoTable;
    const p = product.value;
    const doc = new jsPDF({ orientation: 'portrait' });
    const pageW = doc.internal.pageSize.getWidth();
    const pageH = doc.internal.pageSize.getHeight();
    const BRAND = [33, 77, 53]; // brand green

    doc.setFontSize(16);
    doc.text(String(p.name || ''), 14, 18);
    doc.setFontSize(10);
    doc.setTextColor(120);
    doc.text(String(p.code || '') + (p.gtin ? `  ·  ${p.gtin}` : ''), 14, 24);
    doc.setTextColor(0);
    doc.setDrawColor(...BRAND);
    doc.setLineWidth(0.8);
    doc.line(14, 27, pageW - 14, 27);

    let y = 32;
    const [photo, bc] = await Promise.all([
      imageToPng(mainImage.value),
      barcodeWrap.value?.querySelector('svg') ? svgToPng(barcodeWrap.value.querySelector('svg')) : Promise.resolve(null),
    ]);
    let mediaBottom = y;
    if (photo) {
      const box = 42;
      const ratio = Math.min(box / photo.w, box / photo.h);
      doc.addImage(photo.url, 'JPEG', 14, y, photo.w * ratio, photo.h * ratio);
      mediaBottom = Math.max(mediaBottom, y + photo.h * ratio);
    }
    if (bc) {
      const bw = 70;
      const bh = Math.min(bw * (bc.h / bc.w), 35);
      doc.addImage(bc.url, 'PNG', pageW - 14 - bw, y, bw, bh);
      mediaBottom = Math.max(mediaBottom, y + bh);
    }
    y = (photo || bc) ? mediaBottom + 6 : y;

    autoTable(doc, {
      body: infoRows.value.map(r => [r.label, String(r.value)]),
      startY: y,
      styles: { fontSize: 9 },
      columnStyles: { 0: { fontStyle: 'bold', cellWidth: 60, fillColor: [245, 243, 255] } },
    });

    for (const s of buildSections()) {
      let sy = (doc.lastAutoTable?.finalY || y) + 9;
      if (sy > pageH - 25) {
        doc.addPage();
        sy = 18;
      }
      doc.setFontSize(11);
      doc.setTextColor(...BRAND);
      doc.text(String(s.title), 14, sy);
      doc.setTextColor(0);
      autoTable(doc, {
        head: [s.head.map(h => String(h))],
        body: s.rows.map(r => r.map(v => String(v ?? ''))),
        startY: sy + 2,
        styles: { fontSize: 8 },
        headStyles: { fillColor: BRAND },
      });
    }

    doc.save(`${String(p.code || 'product').replace(/[^\w-]+/g, '_')}_details.pdf`);
  } catch (e) {
    message.error(t('Error'));
  } finally {
    pdfExporting.value = false;
  }
}

const batchColumns = computed(() => [
  { title: t('Batch_No'), dataIndex: 'batch_no', key: 'batch_no' },
  { title: t('warehouse'), dataIndex: 'warehouse_name', key: 'warehouse_name' },
  { title: t('Quantity'), dataIndex: 'qty', key: 'qty', align: 'right' },
  { title: t('Mfg_Date'), dataIndex: 'mfg_date', key: 'mfg_date' },
  { title: t('Expiry_Date'), key: 'expiry' },
]);

function expiryColor(b) {
  const d = Number(b.days_to_expiry);
  if (!Number.isFinite(d)) return undefined;
  if (d < 0) return '#ff4d4f';
  if (d <= expiryWarningDays.value) return '#faad14';
  return undefined;
}

async function loadBatches() {
  batchesLoading.value = true;
  try {
    const data = await http.get('product_batches', {
      product_id: route.params.id,
      limit: 200,
      SortField: 'expiry_date',
      SortType: 'asc',
    });
    batches.value = data.batches || [];
    if (Number.isFinite(Number(data.expiry_warning_days))) {
      expiryWarningDays.value = Number(data.expiry_warning_days);
    }
  } catch (e) {
    batches.value = [];
  } finally {
    batchesLoading.value = false;
  }
}

onMounted(async () => {
  try {
    product.value = await http.get(`get_product_detail_api/${route.params.id}`);
    if (product.value.is_batch_tracked) loadBatches();
  } catch (e) {
    message.error(apiError(e));
    router.push('/products');
  } finally {
    loading.value = false;
  }
});
</script>

<style scoped>
.muted {
  color: rgba(0, 0, 0, 0.45);
  font-size: 12px;
}

/* ---------------- Hero ---------------- */
.pd-hero {
  display: grid;
  grid-template-columns: 280px 1fr;
  gap: 24px;
}
.pd-media {
  min-width: 0;
}
.pd-img-wrap {
  border: 1px solid rgba(128, 128, 128, 0.18);
  border-radius: 12px;
  background: rgba(128, 128, 128, 0.05);
  aspect-ratio: 1 / 1;
  display: flex;
  align-items: center;
  justify-content: center;
  overflow: hidden;
}
.pd-img {
  max-width: 100%;
  max-height: 100%;
  object-fit: contain;
}
/* ---------------- Carousel ---------------- */
.pd-carousel :deep(.slick-slide) {
  pointer-events: auto; /* keep image right-click/drag behavior sane */
}
.pd-carousel :deep(.slick-dots li button) {
  background: #214d35;
}
.pd-carousel :deep(.slick-dots-bottom) {
  bottom: 8px;
}
.pd-arrow {
  position: absolute;
  top: 50%;
  transform: translateY(-50%);
  z-index: 2;
  width: 30px;
  height: 30px;
  border-radius: 50%;
  display: flex !important;
  align-items: center;
  justify-content: center;
  background: rgba(31, 31, 44, 0.45);
  color: #fff !important;
  font-size: 13px;
  cursor: pointer;
  transition: background 0.15s;
}
.pd-arrow:hover {
  background: rgba(31, 31, 44, 0.7);
}
.pd-arrow-left {
  left: 8px;
}
.pd-arrow-right {
  right: 8px;
}
/* Hide slick's default ::before arrow glyphs; our icons replace them. */
.pd-arrow::before {
  content: none;
}

.pd-thumbs {
  display: flex;
  gap: 8px;
  margin-top: 10px;
  flex-wrap: wrap;
}
.pd-thumb {
  width: 52px;
  height: 52px;
  object-fit: cover;
  border-radius: 8px;
  border: 2px solid transparent;
  cursor: pointer;
  opacity: 0.7;
  transition: opacity 0.15s, border-color 0.15s;
}
.pd-thumb:hover {
  opacity: 1;
}
.pd-thumb.active {
  border-color: #214d35;
  opacity: 1;
}
.pd-info {
  min-width: 0;
}
.pd-title {
  font-size: 22px;
  font-weight: 700;
  line-height: 1.2;
}
.pd-code {
  opacity: 0.55;
  font-size: 13px;
  margin-top: 2px;
}
.pd-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin: 14px 0 4px;
}

/* ---------------- Stat tiles ---------------- */
.pd-stats {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
  gap: 12px;
  margin-top: 18px;
}
.pd-stat {
  display: flex;
  align-items: center;
  gap: 10px;
  border: 1px solid rgba(128, 128, 128, 0.18);
  border-radius: 10px;
  padding: 10px 12px;
}
.pd-stat-icon {
  width: 38px;
  height: 38px;
  border-radius: 9px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 18px;
  flex: none;
}
.pd-stat-meta {
  min-width: 0;
}
.pd-stat-label {
  opacity: 0.6;
  font-size: 12px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.pd-stat-value {
  font-size: 18px;
  font-weight: 700;
  white-space: nowrap;
}
.pd-note {
  margin-top: 16px;
  padding: 10px 12px;
  border-radius: 8px;
  background: rgba(128, 128, 128, 0.08);
  opacity: 0.85;
  font-size: 13px;
}

/* ---------------- Barcode card ---------------- */
/* The barcode stays on a white chip in both themes — it is a print artifact,
   and dark-mode-inverted bars would not scan. */
.pd-barcode {
  display: flex;
  justify-content: center;
  background: #fff;
  border: 1px solid rgba(128, 128, 128, 0.18);
  border-radius: 10px;
  padding: 14px 10px;
  overflow-x: auto;
}
.pd-barcode-meta {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  flex-wrap: wrap;
  margin-top: 10px;
}
.pd-gtin {
  font-size: 12px;
  opacity: 0.65;
}

@media (max-width: 767px) {
  .pd-hero {
    grid-template-columns: 1fr;
    gap: 16px;
  }
  .pd-img-wrap {
    max-width: 260px;
    margin: 0 auto;
  }
  .pd-title {
    font-size: 19px;
  }
}
.pd-card-help { margin: 0; padding: 10px 16px; color: rgba(0, 0, 0, 0.55); font-size: 13px; border-bottom: 1px solid #f0f0f0; }
.pd-level-rule { font-size: 11px; font-weight: 400; color: rgba(0, 0, 0, 0.45); }
.pd-own-tag { margin-inline-start: 6px; margin-inline-end: 0; }
.pd-code-chip { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; padding: 1px 6px; border-radius: 4px; background: rgba(0, 0, 0, 0.04); }
.pd-zero { color: rgba(0, 0, 0, 0.3); }
:deep(.pd-total-row) td { font-weight: 600; background: #fafafa; }
</style>
