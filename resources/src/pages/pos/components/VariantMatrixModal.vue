<template>
  <a-modal
    :open="open"
    :width="modalWidth"
    :footer="null"
    :closable="false"
    :get-container="getContainer"
    centered
    wrap-class-name="pos-lookup-wrap"
    @update:open="close"
  >
    <div class="vmx">
      <!-- Header -->
      <header class="vmx-head">
        <div class="vmx-thumb">
          <img v-if="thumb && !thumbFailed" :src="thumb" alt="" @error="thumbFailed = true" />
          <span v-else>{{ initials }}</span>
        </div>
        <div class="vmx-head-text">
          <div class="vmx-eyebrow">{{ tf('Pos_matrix_title', 'Pick size & colour') }}</div>
          <h2 class="vmx-title">{{ data ? data.product.name : '' }}</h2>
          <div class="vmx-meta">
            <span v-if="data && data.product.code" class="vmx-code">{{ data.product.code }}</span>
            <span v-if="uniformPrice !== null" class="vmx-price-chip">
              {{ money(uniformPrice) }} <small>{{ currency }}</small>
            </span>
            <span v-if="data && data.tier" class="vmx-tier-chip">
              {{ tf('Pos_matrix_tier_note', '{name} tier prices', { name: data.tier.name }) }}
            </span>
            <span v-if="data && data.allow_overselling" class="vmx-note">
              {{ tf('Pos_matrix_oversell_note', 'Selling without stock is allowed') }}
            </span>
          </div>
        </div>
        <button type="button" class="vmx-icon-btn" :aria-label="tf('Close', 'Close')" @click="close(false)">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12" /></svg>
        </button>
      </header>

      <!-- Body -->
      <div class="vmx-body">
        <div v-if="loading" class="vmx-state"><a-spin size="large" /></div>

        <div v-else-if="error" class="vmx-state">
          <a-alert type="error" show-icon :message="error" />
          <a-button class="vmx-retry" @click="load">{{ tf('Pos_lookup_retry', 'Try again') }}</a-button>
        </div>

        <template v-else-if="data">
          <!-- size × colour grid -->
          <div v-if="data.layout === 'matrix'" class="vmx-grid-scroll">
            <div class="vmx-grid" :style="{ gridTemplateColumns: `minmax(96px, auto) repeat(${data.sizes.length}, minmax(124px, 1fr))` }">
              <div class="vmx-corner">
                <span>{{ data.row_label || tf('Pos_matrix_color', 'Colour') }}</span>
                <span class="vmx-corner-sep">/</span>
                <span>{{ data.col_label || tf('Pos_matrix_size', 'Size') }}</span>
              </div>
              <div v-for="size in data.sizes" :key="'h-' + size" class="vmx-col-head">{{ size }}</div>

              <template v-for="color in data.colors" :key="'r-' + color">
                <div class="vmx-row-head">{{ color }}</div>
                <div
                  v-for="size in data.sizes"
                  :key="color + '|' + size"
                  class="vmx-cell"
                  :class="cellClass(cellAt(color, size))"
                >
                  <template v-if="cellAt(color, size)">
                    <div class="vmx-cell-top">
                      <span class="vmx-stock">{{ stockLabel(cellAt(color, size)) }}</span>
                      <span v-if="uniformPrice === null" class="vmx-cell-price">{{ money(cellAt(color, size).price) }}</span>
                    </div>
                    <div class="vmx-stepper">
                      <button type="button" class="vmx-step" :disabled="!canEdit(cellAt(color, size)) || !qtyOf(cellAt(color, size))" @click="step(cellAt(color, size), -1)">−</button>
                      <a-input-number
                        :value="qtyOf(cellAt(color, size)) || null"
                        :min="0"
                        :max="maxOf(cellAt(color, size))"
                        :controls="false"
                        :disabled="!canEdit(cellAt(color, size))"
                        :placeholder="'0'"
                        inputmode="decimal"
                        class="vmx-qty"
                        @update:value="v => setQty(cellAt(color, size), v)"
                        @focus="selectAll"
                      />
                      <button type="button" class="vmx-step" :disabled="!canEdit(cellAt(color, size)) || atMax(cellAt(color, size))" @click="step(cellAt(color, size), 1)">+</button>
                    </div>
                  </template>
                  <span v-else class="vmx-none">—</span>
                </div>
              </template>
            </div>
          </div>

          <!-- flat list -->
          <div v-else-if="data.variants.length" class="vmx-list">
            <div class="vmx-list-head">
              <span>{{ tf('Pos_matrix_variant', 'Variant') }}</span>
              <span class="vmx-num">{{ tf('Pos_matrix_stock', 'In stock') }}</span>
              <span class="vmx-num">{{ tf('Price', 'Price') }}</span>
              <span class="vmx-num">{{ tf('Pos_matrix_qty', 'Qty') }}</span>
            </div>
            <div v-for="cell in data.variants" :key="keyOf(cell)" class="vmx-list-row" :class="cellClass(cell)">
              <span class="vmx-list-name">
                <strong>{{ cell.name }}</strong>
                <small v-if="cell.code">{{ cell.code }}</small>
              </span>
              <span class="vmx-num vmx-stock">{{ stockLabel(cell) }}</span>
              <span class="vmx-num">{{ money(cell.price) }}</span>
              <span class="vmx-stepper">
                <button type="button" class="vmx-step" :disabled="!canEdit(cell) || !qtyOf(cell)" @click="step(cell, -1)">−</button>
                <a-input-number
                  :value="qtyOf(cell) || null"
                  :min="0"
                  :max="maxOf(cell)"
                  :controls="false"
                  :disabled="!canEdit(cell)"
                  :placeholder="'0'"
                  inputmode="decimal"
                  class="vmx-qty"
                  @update:value="v => setQty(cell, v)"
                  @focus="selectAll"
                />
                <button type="button" class="vmx-step" :disabled="!canEdit(cell) || atMax(cell)" @click="step(cell, 1)">+</button>
              </span>
            </div>
          </div>

          <a-empty v-else :description="tf('Pos_matrix_empty', 'This product has no variants')" />
        </template>
      </div>

      <!-- Footer -->
      <footer class="vmx-foot">
        <div class="vmx-summary">
          <span class="vmx-summary-pieces">{{ tf('Pos_matrix_pieces', '{count} pcs', { count: qtyText(totalQty) }) }}</span>
          <span class="vmx-summary-total">{{ tf('Pos_matrix_total', 'Total') }}: <strong>{{ money(totalAmount) }}</strong> {{ currency }}</span>
        </div>
        <div class="vmx-actions">
          <a-button v-if="totalQty > 0" size="large" class="vmx-btn-ghost" @click="clearAll">{{ tf('Pos_matrix_clear', 'Clear') }}</a-button>
          <a-button size="large" class="vmx-btn-ghost" @click="close(false)">{{ tf('Cancel', 'Cancel') }}</a-button>
          <a-button type="primary" size="large" class="vmx-btn-primary" :disabled="totalQty <= 0" @click="submit">
            {{ totalQty > 0 ? tf('Pos_matrix_add_count', 'Add {count} pcs', { count: qtyText(totalQty) }) : tf('Pos_matrix_add', 'Add to cart') }}
          </a-button>
        </div>
      </footer>
    </div>
  </a-modal>
</template>

<script setup>
/**
 * Size × colour picker for one product (GET pos/variant-matrix/{id}).
 *
 * Rows / columns = the product's two attributes (colour × size, flavour × volume…);
 * a flat list for one or three attributes, or when the variants can't be split.
 * Each cell shows the branch stock and takes a quantity; sold-out pieces are
 * disabled unless the POS allows selling without stock. "Add" emits
 * `add` with one entry per picked variant:
 *   { ...get_products_pos row (exact shape the cart adds), variant_id, product_id, qty }
 * The parent adds them through its normal card path (see report / PosPage
 * Get_Product_Details), so prices, packs and the customer tier stay identical.
 */
import { ref, computed, watch, toRef, nextTick } from 'vue';
import axios from '../../../pos-compat/axios';
import { useBodyModalFlag, useTf, money, qtyText, productImage } from './posLookupShared';

const props = defineProps({
  open: { type: Boolean, default: false },
  productId: { type: [Number, String], default: null },
  warehouseId: { type: [Number, String], default: null },
  clientId: { type: [Number, String], default: null },
  currency: { type: String, default: '' },
  /** Optional mount node for the modal (e.g. the POS root, to inherit its --pos-* variables). */
  getContainer: { type: [Function, String, Boolean], default: undefined },
});
const emit = defineEmits(['update:open', 'add']);

const tf = useTf();
useBodyModalFlag(toRef(props, 'open'));

const data = ref(null);
const loading = ref(false);
const error = ref('');
const qty = ref({});
const thumbFailed = ref(false);
let seq = 0;

const modalWidth = 'min(1040px, 96vw)';

const thumb = computed(() => {
  const img = data.value && data.value.product.image;
  return img && img !== 'no-image.png' ? productImage(img) : '';
});
const initials = computed(() => {
  const name = (data.value && data.value.product.name) || '';
  return name.trim().split(/\s+/).slice(0, 2).map(w => w[0] || '').join('');
});

const cellIndex = computed(() => {
  const map = new Map();
  for (const cell of (data.value && data.value.variants) || []) {
    if (cell.color !== null && cell.size !== null) map.set(cell.color + '\u0000' + cell.size, cell);
  }
  return map;
});
function cellAt(color, size) {
  return cellIndex.value.get(color + '\u0000' + size) || null;
}

/** One price for the whole grid when every sellable piece costs the same. */
const uniformPrice = computed(() => {
  const cells = ((data.value && data.value.variants) || []).filter(c => c.sellable);
  if (!cells.length) return null;
  const first = Number(cells[0].price);
  return cells.every(c => Math.abs(Number(c.price) - first) < 0.005) ? first : null;
});

const keyOf = cell => (cell.id === null || cell.id === undefined ? 'p' : String(cell.id));
const qtyOf = cell => (cell ? Number(qty.value[keyOf(cell)]) || 0 : 0);
const isService = computed(() => !!(data.value && data.value.product.type === 'is_service'));
const canEdit = cell => !!(cell && cell.sellable);
function maxOf(cell) {
  if (!cell || isService.value || (data.value && data.value.allow_overselling)) return undefined;
  return Math.max(0, Number(cell.stock) || 0);
}
const atMax = cell => {
  const max = maxOf(cell);
  return max !== undefined && qtyOf(cell) >= max;
};

function setQty(cell, value) {
  if (!canEdit(cell)) return;
  let n = Number(value);
  if (!Number.isFinite(n) || n < 0) n = 0;
  const max = maxOf(cell);
  if (max !== undefined && n > max) n = max;
  qty.value = { ...qty.value, [keyOf(cell)]: n };
}
function step(cell, delta) {
  setQty(cell, Math.max(0, Math.floor(qtyOf(cell)) + delta));
}
function selectAll(e) {
  try { e.target.select(); } catch (err) { /* ignore */ }
}

function stockLabel(cell) {
  if (isService.value || cell.stock === null) return '—';
  if (!cell.sellable) return tf('Pos_matrix_sold_out', 'Sold out');
  return qtyText(cell.stock);
}
function cellClass(cell) {
  if (!cell) return 'is-empty';
  return {
    'is-off': !cell.sellable,
    'is-low': cell.sellable && !isService.value && Number(cell.stock) > 0 && Number(cell.stock) <= 2,
    'is-zero': cell.sellable && !isService.value && Number(cell.stock) <= 0,
    'is-picked': qtyOf(cell) > 0,
  };
}

const picked = computed(() => ((data.value && data.value.variants) || []).filter(c => c.sellable && qtyOf(c) > 0));
const totalQty = computed(() => picked.value.reduce((s, c) => s + qtyOf(c), 0));
const totalAmount = computed(() => picked.value.reduce((s, c) => s + qtyOf(c) * Number(c.price || 0), 0));

function clearAll() {
  qty.value = {};
}

async function load() {
  if (!props.productId || !props.warehouseId) return;
  const mine = ++seq;
  loading.value = true;
  error.value = '';
  try {
    const res = await axios.get(`pos/variant-matrix/${props.productId}`, {
      params: { warehouse_id: props.warehouseId, client_id: props.clientId || undefined },
    });
    if (mine !== seq) return;
    data.value = res.data;
    thumbFailed.value = false;
    focusFirstQty();
  } catch (e) {
    if (mine !== seq) return;
    data.value = null;
    const msg = e && e.response && e.response.data && e.response.data.message;
    error.value = msg || tf('Pos_matrix_load_failed', 'Could not load sizes and colours');
  } finally {
    if (mine === seq) loading.value = false;
  }
}

watch(
  () => [props.open, props.productId, props.warehouseId, props.clientId],
  ([open], old) => {
    if (!open) return;
    const productChanged = !old || old[1] !== props.productId || !old[0];
    if (productChanged) {
      qty.value = {};
      data.value = null;
    }
    load();
  },
  { immediate: true },
);

// Take focus into the grid: otherwise it stays in the POS search box behind
// the modal, so Esc clears the search instead of closing, and a scan adds to
// the cart behind the grid.
function focusFirstQty() {
  nextTick(() => {
    const root = document.querySelector('.pos-lookup-wrap .vmx');
    const input = root && root.querySelector('.vmx-qty input:not([disabled])');
    if (input) input.focus();
    else if (root) { root.setAttribute('tabindex', '-1'); root.focus(); }
  });
}

function close(value = false) {
  if (!value) emit('update:open', false);
}

function submit() {
  const rows = picked.value.map(cell => ({
    ...cell.row,
    variant_id: cell.id,
    product_id: cell.product_id,
    qty: qtyOf(cell),
  }));
  if (!rows.length) return;
  emit('add', rows);
  qty.value = {};
  emit('update:open', false);
}
</script>

<style>
/* Unscoped: the modal is teleported to <body>; every rule is under .vmx. */
.pos-lookup-wrap .ant-modal-content { padding: 0; border-radius: var(--pos-radius, 10px); overflow: hidden; background: var(--pos-surface, #fff); }
.pos-lookup-wrap .ant-modal-body { padding: 0; }

.vmx { display: flex; flex-direction: column; max-height: 88vh; color: var(--pos-text, rgba(23,23,26,.9)); font-variant-numeric: tabular-nums; }
.vmx-head { display: flex; align-items: center; gap: 14px; padding-block: 16px; padding-inline: 20px; border-block-end: 1px solid var(--pos-border, #e2ded8); }
.vmx-thumb { inline-size: 52px; block-size: 52px; flex: none; border-radius: var(--pos-radius, 10px); background: var(--pos-primary-soft, #e9edeb); color: var(--pos-primary, #214d35); display: flex; align-items: center; justify-content: center; font-weight: 700; overflow: hidden; }
.vmx-thumb img { inline-size: 100%; block-size: 100%; object-fit: cover; }
.vmx-head-text { flex: 1; min-inline-size: 0; }
.vmx-eyebrow { font-size: 12px; font-weight: 600; color: var(--pos-text-2, rgba(23,23,26,.6)); }
.vmx-title { margin: 2px 0 6px; font-size: 18px; font-weight: 700; color: var(--pos-text, rgba(23,23,26,.9)); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.vmx-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; font-size: 13px; }
.vmx-code { color: var(--pos-text-2, rgba(23,23,26,.6)); direction: ltr; unicode-bidi: isolate; }
.vmx-price-chip { padding-block: 2px; padding-inline: 10px; border-radius: 999px; background: var(--pos-primary-soft, #e9edeb); color: var(--pos-primary, #214d35); font-weight: 700; }
.vmx-tier-chip { padding-block: 2px; padding-inline: 10px; border-radius: 999px; background: color-mix(in srgb, var(--pos-accent, #ae8d53) 16%, transparent); color: var(--pos-accent, #ae8d53); font-weight: 600; }
.vmx-note { color: var(--pos-text-2, rgba(23,23,26,.6)); }
.vmx-icon-btn { inline-size: 40px; block-size: 40px; flex: none; border-radius: var(--pos-radius, 10px); border: 1px solid var(--pos-border, #e2ded8); background: var(--pos-surface, #fff); color: var(--pos-text-2, rgba(23,23,26,.6)); display: inline-flex; align-items: center; justify-content: center; cursor: pointer; }
.vmx-icon-btn:hover { color: var(--pos-text, rgba(23,23,26,.9)); }

.vmx-body { flex: 1; overflow: auto; padding-block: 16px; padding-inline: 20px; min-block-size: 160px; }
.vmx-state { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 12px; min-block-size: 160px; }
.vmx-retry { min-block-size: 44px; }

.vmx-grid-scroll { overflow-x: auto; }
.vmx-grid { display: grid; gap: 8px; align-items: stretch; min-inline-size: max-content; }
.vmx-corner, .vmx-col-head, .vmx-row-head { display: flex; align-items: center; font-weight: 700; color: var(--pos-text-2, rgba(23,23,26,.6)); }
.vmx-corner { gap: 4px; font-size: 12px; }
.vmx-corner-sep { opacity: .5; }
.vmx-col-head { justify-content: center; font-size: 15px; color: var(--pos-text, rgba(23,23,26,.9)); padding-block: 4px; }
.vmx-row-head { font-size: 15px; color: var(--pos-text, rgba(23,23,26,.9)); padding-inline-end: 6px; }

.vmx-cell { display: flex; flex-direction: column; gap: 8px; padding: 10px; border: 1px solid var(--pos-border, #e2ded8); border-radius: var(--pos-radius, 10px); background: var(--pos-surface, #fff); transition: border-color .15s, background-color .15s; }
.vmx-cell.is-picked { border-color: var(--pos-primary, #214d35); background: var(--pos-primary-soft, #e9edeb); }
.vmx-cell.is-off { background: repeating-linear-gradient(135deg, transparent 0 6px, rgba(0,0,0,.025) 6px 12px); opacity: .6; }
.vmx-cell.is-empty { border-style: dashed; align-items: center; justify-content: center; opacity: .5; }
.vmx-cell-top { display: flex; justify-content: space-between; align-items: baseline; gap: 6px; font-size: 12px; }
.vmx-stock { font-weight: 700; color: var(--pos-text-2, rgba(23,23,26,.6)); }
.is-low .vmx-stock { color: var(--pos-accent, #ae8d53); }
.is-zero .vmx-stock, .is-off .vmx-stock { color: #b4232c; }
.vmx-cell-price { color: var(--pos-text-2, rgba(23,23,26,.6)); }
.vmx-none { color: var(--pos-text-2, rgba(23,23,26,.6)); }

.vmx-stepper { display: flex; align-items: center; gap: 4px; }
.vmx-step { inline-size: 40px; block-size: 44px; flex: none; border-radius: 8px; border: 1px solid var(--pos-border, #e2ded8); background: var(--pos-surface, #fff); color: var(--pos-text, rgba(23,23,26,.9)); font-size: 20px; line-height: 1; cursor: pointer; touch-action: manipulation; }
.vmx-step:hover:not(:disabled) { border-color: var(--pos-primary, #214d35); color: var(--pos-primary, #214d35); }
.vmx-step:disabled { opacity: .4; cursor: not-allowed; }
.vmx .vmx-qty.ant-input-number { flex: 1; min-inline-size: 48px; block-size: 44px; border-radius: 8px; }
.vmx .vmx-qty .ant-input-number-input { block-size: 42px; text-align: center; font-size: 17px; font-weight: 700; font-variant-numeric: tabular-nums; }

.vmx-list { display: flex; flex-direction: column; gap: 6px; }
.vmx-list-head, .vmx-list-row { display: grid; grid-template-columns: minmax(160px, 1fr) 90px 110px 180px; align-items: center; gap: 12px; }
.vmx-list-head { font-size: 12px; font-weight: 700; color: var(--pos-text-2, rgba(23,23,26,.6)); padding-inline: 12px; }
.vmx-list-row { padding-block: 8px; padding-inline: 12px; border: 1px solid var(--pos-border, #e2ded8); border-radius: var(--pos-radius, 10px); }
.vmx-list-row.is-picked { border-color: var(--pos-primary, #214d35); background: var(--pos-primary-soft, #e9edeb); }
.vmx-list-row.is-off { opacity: .6; }
.vmx-list-name { display: flex; flex-direction: column; min-inline-size: 0; }
.vmx-list-name strong { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.vmx-list-name small { color: var(--pos-text-2, rgba(23,23,26,.6)); direction: ltr; unicode-bidi: isolate; text-align: start; }
.vmx-num { text-align: end; }

.vmx-foot { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; padding-block: 14px; padding-inline: 20px; border-block-start: 1px solid var(--pos-border, #e2ded8); background: var(--pos-surface, #fff); }
.vmx-summary { display: flex; flex-direction: column; gap: 2px; font-size: 13px; color: var(--pos-text-2, rgba(23,23,26,.6)); }
.vmx-summary-pieces { font-weight: 700; color: var(--pos-text, rgba(23,23,26,.9)); font-size: 15px; }
.vmx-summary-total strong { color: var(--pos-primary, #214d35); font-size: 16px; }
.vmx-actions { display: flex; gap: 8px; flex-wrap: wrap; }
.vmx .vmx-btn-ghost { min-block-size: 48px; border-radius: var(--pos-radius, 10px); }
.vmx .vmx-btn-primary { min-block-size: 48px; min-inline-size: 160px; border-radius: var(--pos-radius, 10px); background: var(--pos-primary, #214d35); border-color: var(--pos-primary, #214d35); font-weight: 700; }
.vmx .vmx-btn-primary:disabled { background: var(--pos-primary-soft, #e9edeb); border-color: var(--pos-border, #e2ded8); color: var(--pos-text-2, rgba(23,23,26,.6)); }

@media (max-width: 640px) {
  .vmx-list-head { display: none; }
  .vmx-list-row { grid-template-columns: 1fr auto; }
  .vmx-list-row .vmx-stepper { grid-column: 1 / -1; }
}
</style>
