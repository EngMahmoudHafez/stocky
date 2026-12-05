<template>
  <a-modal
    :open="open"
    :width="'min(1080px, 96vw)'"
    :footer="null"
    :closable="false"
    :get-container="getContainer"
    centered
    wrap-class-name="pos-lookup-wrap"
    @update:open="v => !v && emit('update:open', false)"
  >
    <div ref="rootEl" class="pck">
      <!-- Header + search -->
      <header class="pck-head">
        <div class="pck-head-row">
          <div class="pck-head-title">
            <span class="pck-head-icon">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M20.59 13.41 13.42 20.58a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z" /><circle cx="7" cy="7" r="1.5" /></svg>
            </span>
            <div>
              <h2>{{ tf('Pos_price_check', 'Price check') }}</h2>
              <small>{{ tf('Pos_price_check_read_only', 'Lookup only; nothing is added to the cart') }}</small>
            </div>
          </div>
          <button type="button" class="pck-icon-btn" :aria-label="tf('Close', 'Close')" @click="emit('update:open', false)">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12" /></svg>
          </button>
        </div>
        <div class="pck-search">
          <svg class="pck-search-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><circle cx="11" cy="11" r="7" /><path d="m20 20-3.5-3.5" /></svg>
          <input
            ref="searchEl"
            v-model="query"
            type="search"
            class="pck-search-input"
            autocomplete="off"
            spellcheck="false"
            enterkeyhint="search"
            :placeholder="tf('Pos_price_check_placeholder', 'Type a name or code, or scan a barcode')"
            @input="onInput"
            @keydown.enter.prevent="onEnter"
            @keydown.down.prevent="move(1)"
            @keydown.up.prevent="move(-1)"
          />
          <a-spin v-if="searching" size="small" class="pck-search-spin" />
        </div>
      </header>

      <div class="pck-body">
        <!-- Results -->
        <aside class="pck-results" :class="{ 'is-collapsed': !!detail && results.length <= 1 }">
          <div v-if="!results.length && !searching" class="pck-hint">
            {{ searchedFor ? tf('Pos_price_check_no_results', 'No results') : tf('Pos_price_check_hint', 'Search for an item to see its prices and stock in each branch') }}
          </div>
          <button
            v-for="(r, i) in results"
            :key="r.product_id + ':' + (r.variant_id ?? 'p')"
            type="button"
            class="pck-result"
            :class="{ 'is-active': isSelected(r), 'is-cursor': i === cursor }"
            @click="select(r)"
          >
            <span class="pck-result-thumb">
              <img v-if="r.image && r.image !== 'no-image.png'" :src="productImage(r.image)" alt="" loading="lazy" @error="e => (e.target.style.display = 'none')" />
            </span>
            <span class="pck-result-text">
              <strong>{{ r.name }}</strong>
              <small>{{ r.code }}</small>
            </span>
            <span class="pck-result-price">{{ rangeText(r.price, r.price_max) }}</span>
          </button>
        </aside>

        <!-- Detail -->
        <section class="pck-detail">
          <div v-if="loadingDetail && !detail" class="pck-state"><a-spin size="large" /></div>
          <div v-else-if="detailError" class="pck-state">
            <a-alert type="error" show-icon :message="detailError" />
            <a-button class="pck-retry" @click="loadDetail(selected)">{{ tf('Pos_lookup_retry', 'Try again') }}</a-button>
          </div>
          <div v-else-if="!detail" class="pck-state pck-empty">
            <svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"><path d="M3 5v14M7 5v14M11 5v14M15 5v14M19 5v14" /></svg>
            <span>{{ tf('Pos_price_check_hint', 'Search for an item to see its prices and stock in each branch') }}</span>
          </div>

          <a-spin v-else :spinning="loadingDetail">
            <div class="pck-card">
              <div class="pck-prod">
                <div class="pck-prod-thumb">
                  <img v-if="detail.product.image && detail.product.image !== 'no-image.png'" :src="productImage(detail.product.image)" alt="" @error="e => (e.target.style.display = 'none')" />
                </div>
                <div class="pck-prod-text">
                  <h3>{{ detail.product.name }}</h3>
                  <div class="pck-prod-meta">
                    <span class="pck-ltr">{{ detail.product.code }}</span>
                    <span v-if="detail.product.barcode && detail.product.barcode !== detail.product.code" class="pck-ltr">{{ detail.product.barcode }}</span>
                    <span v-if="detail.product.category">{{ detail.product.category }}</span>
                    <span v-if="detail.product.brand">{{ detail.product.brand }}</span>
                    <span v-if="detail.product.unit">{{ detail.product.unit }}</span>
                  </div>
                </div>
              </div>

              <!-- Variants of the product: pick one to see its own price / stock -->
              <div v-if="detail.variants.length" class="pck-variants">
                <button type="button" class="pck-chip" :class="{ 'is-active': !detail.product.variant_id }" @click="pickVariant(null)">
                  {{ tf('Pos_price_check_all_variants', 'All variants') }}
                </button>
                <button
                  v-for="v in detail.variants"
                  :key="v.id"
                  type="button"
                  class="pck-chip"
                  :class="{ 'is-active': detail.product.variant_id === v.id }"
                  @click="pickVariant(v.id)"
                >{{ v.name }}</button>
              </div>

              <!-- Prices -->
              <div class="pck-prices">
                <div class="pck-price is-main">
                  <span class="pck-price-label">{{ tf('Pos_price_check_retail', 'Retail price') }}</span>
                  <span v-if="showRange" class="pck-price-value">{{ money(detail.prices.retail_range.min) }} – {{ money(detail.prices.retail_range.max) }}</span>
                  <span v-else class="pck-price-value">{{ money(detail.prices.retail) }}</span>
                  <small>{{ currency }}</small>
                  <span v-if="detail.product.discount > 0" class="pck-discount">{{ discountText }}</span>
                </div>
                <div v-if="detail.prices.wholesale !== null" class="pck-price">
                  <span class="pck-price-label">{{ tf('Pos_price_check_wholesale', 'Wholesale price') }}</span>
                  <span class="pck-price-value">{{ rangeText(detail.prices.wholesale, detail.prices.wholesale_max) }}</span>
                  <small>{{ currency }}</small>
                </div>
                <div v-if="detail.prices.min_price !== null" class="pck-price">
                  <span class="pck-price-label">{{ tf('Pos_price_check_min', 'Minimum price') }}</span>
                  <span class="pck-price-value">{{ money(detail.prices.min_price) }}</span>
                  <small>{{ currency }}</small>
                </div>
              </div>

              <div v-if="detail.prices.tiers.length" class="pck-section">
                <h4>{{ tf('Pos_price_check_tiers', 'Tier prices') }}</h4>
                <div class="pck-tiers">
                  <div v-for="t in detail.prices.tiers" :key="t.id" class="pck-tier">
                    <span>{{ t.name }}</span>
                    <strong>{{ rangeText(t.price, t.price_max) }}</strong>
                  </div>
                </div>
              </div>

              <!-- Stock per branch -->
              <div class="pck-section">
                <h4>{{ tf('Pos_price_check_stock_by_branch', 'Stock by branch') }}</h4>
                <table class="pck-table">
                  <thead>
                    <tr>
                      <th>{{ tf('Pos_price_check_branch', 'Branch') }}</th>
                      <th class="pck-num">{{ tf('Pos_price_check_qty', 'Stock') }}</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="w in detail.stock" :key="w.warehouse_id" :class="stockClass(w)">
                      <td>{{ w.name }}</td>
                      <td class="pck-num">
                        <span v-if="!w.listed && w.qty !== null" class="pck-muted">{{ tf('Pos_price_check_not_stocked', 'Not stocked') }}</span>
                        <span v-else>{{ qtyText(w.qty) }}</span>
                      </td>
                    </tr>
                  </tbody>
                  <tfoot v-if="detail.stock.length > 1 && detail.total_stock !== null">
                    <tr>
                      <td>{{ tf('Pos_price_check_total', 'Total') }}</td>
                      <td class="pck-num">{{ qtyText(detail.total_stock) }}</td>
                    </tr>
                  </tfoot>
                </table>
              </div>
            </div>
          </a-spin>
        </section>
      </div>
    </div>
  </a-modal>
</template>

<script setup>
/**
 * Price check (read-only): search by name / code / barcode (a scanner types
 * the code + Enter), then prices (retail, wholesale, minimum, every tier) and
 * stock in each branch the user may see. Never touches the cart.
 *
 *   GET pos/price-check?q=
 *   GET pos/price-check/{product_id}?variant_id=
 */
import { ref, computed, watch, nextTick, toRef, onBeforeUnmount } from 'vue';
import axios from '../../../pos-compat/axios';
import { useBodyModalFlag, useTf, money, qtyText, productImage, normalizeDigits } from './posLookupShared';

const props = defineProps({
  open: { type: Boolean, default: false },
  currency: { type: String, default: '' },
  /** Optional mount node for the modal (e.g. the POS root, to inherit its --pos-* variables). */
  getContainer: { type: [Function, String, Boolean], default: undefined },
});
const emit = defineEmits(['update:open']);

const tf = useTf();
useBodyModalFlag(toRef(props, 'open'));

const DEBOUNCE_MS = 300;

const rootEl = ref(null);
const searchEl = ref(null);
const query = ref('');
const searchedFor = ref('');
const results = ref([]);
const searching = ref(false);
const cursor = ref(-1);
const selected = ref(null);
const detail = ref(null);
const loadingDetail = ref(false);
const detailError = ref('');
let timer = null;
let searchSeq = 0;
let detailSeq = 0;

const showRange = computed(() => {
  const d = detail.value;
  const r = d && !d.product.variant_id && d.prices.retail_range;
  return !!(r && Math.abs(r.max - r.min) > 0.005);
});
const discountText = computed(() => {
  const p = detail.value && detail.value.product;
  if (!p) return '';
  const value = String(p.discount_method) === '1' ? `${qtyText(p.discount)}%` : money(p.discount);
  return tf('Pos_price_check_discount', '{value} off', { value });
});

/** "200.00" or "200.00 – 220.00" when the variants are priced differently. */
function rangeText(low, high) {
  if (low === null || low === undefined) return '—';
  return high !== null && high !== undefined && Number(high) - Number(low) > 0.005 ? `${money(low)} – ${money(high)}` : money(low);
}

function isSelected(r) {
  return !!(selected.value && selected.value.product_id === r.product_id && (selected.value.variant_id ?? null) === (r.variant_id ?? null));
}
function stockClass(w) {
  if (w.qty === null) return '';
  return { 'is-zero': Number(w.qty) <= 0, 'is-low': Number(w.qty) > 0 && Number(w.qty) <= 2 };
}

function cancelPending() {
  if (timer) clearTimeout(timer);
  timer = null;
}

function onInput() {
  cancelPending();
  const term = normalizeDigits(query.value).trim();
  if (!term) {
    searchSeq++;
    results.value = [];
    searchedFor.value = '';
    searching.value = false;
    return;
  }
  timer = setTimeout(() => search(term, false), DEBOUNCE_MS);
}

function onEnter() {
  cancelPending();
  const term = normalizeDigits(query.value).trim();
  if (!term) return;
  // Arrow-key pick, or the term these results already belong to → open it.
  if (cursor.value >= 0 && results.value[cursor.value] && searchedFor.value === term) {
    select(results.value[cursor.value]);
    return;
  }
  search(term, true);
}

function move(delta) {
  if (!results.value.length) return;
  const n = results.value.length;
  cursor.value = (cursor.value + delta + n) % n;
}

async function search(term, submit) {
  const mine = ++searchSeq;
  searching.value = true;
  try {
    const res = await axios.get('pos/price-check', { params: { q: term } });
    if (mine !== searchSeq) return; // a newer search (fast scanner) replaced this one
    const rows = (res.data && res.data.results) || [];
    results.value = rows;
    searchedFor.value = term;
    cursor.value = rows.length ? 0 : -1;
    // A scanned barcode (exact code / GTIN, flagged by the server) or a single hit opens straight away.
    const exact = rows.filter(r => r.exact);
    if (exact.length) {
      select(exact[0], true);
    } else if (submit && rows.length === 1) {
      select(rows[0], true);
    }
  } catch (e) {
    if (mine !== searchSeq) return;
    results.value = [];
    searchedFor.value = term;
  } finally {
    if (mine === searchSeq) searching.value = false;
  }
}

function select(r, fromScan = false) {
  selected.value = r;
  loadDetail(r);
  if (fromScan) {
    // Ready for the next scan: the code stays visible but is replaced by the next one.
    nextTick(() => { try { searchEl.value && searchEl.value.select(); } catch (e) { /* ignore */ } });
  }
}

function pickVariant(variantId) {
  if (!detail.value) return;
  const r = { product_id: detail.value.product.id, variant_id: variantId };
  selected.value = r;
  loadDetail(r);
}

async function loadDetail(r) {
  if (!r) return;
  const mine = ++detailSeq;
  loadingDetail.value = true;
  detailError.value = '';
  try {
    const res = await axios.get(`pos/price-check/${r.product_id}`, {
      params: { variant_id: r.variant_id ?? undefined },
    });
    if (mine !== detailSeq) return;
    detail.value = res.data;
  } catch (e) {
    if (mine !== detailSeq) return;
    const msg = e && e.response && e.response.data && e.response.data.message;
    detailError.value = msg || tf('Pos_price_check_load_failed', 'Could not load the item');
  } finally {
    if (mine === detailSeq) loadingDetail.value = false;
  }
}

function focusSearch(selectText = true) {
  // After the modal's open animation; autofocus alone is unreliable in a teleported modal.
  setTimeout(() => {
    const el = searchEl.value;
    if (!el) return;
    el.focus();
    if (selectText) { try { el.select(); } catch (e) { /* ignore */ } }
  }, 80);
}

/**
 * A scanner "types" into whatever has focus. While the modal is open, a
 * printable key typed outside a field (after tapping a result or a chip)
 * goes to the search box instead of being lost.
 */
function onWindowKeydown(e) {
  if (!props.open || e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey || e.isComposing) return;
  if (!e.key || e.key.length !== 1 || e.key === ' ') return; // Space still presses the focused button
  const t = e.target;
  const tag = ((t && t.tagName) || '').toUpperCase();
  if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || (t && t.isContentEditable)) return;
  if (!searchEl.value) return;
  e.preventDefault();
  // Focus was outside the box (a tap on a result / chip): this starts a new search.
  query.value = e.key;
  searchEl.value.focus();
  onInput();
}

watch(() => props.open, (open) => {
  if (open) {
    window.addEventListener('keydown', onWindowKeydown, true);
    focusSearch(true);
    // Reopened on the last item: refresh it so stock is not stale.
    if (selected.value) loadDetail(selected.value);
  } else {
    window.removeEventListener('keydown', onWindowKeydown, true);
    cancelPending();
  }
}, { immediate: true });

onBeforeUnmount(() => {
  window.removeEventListener('keydown', onWindowKeydown, true);
  cancelPending();
});
</script>

<style>
/* Unscoped: the modal is teleported to <body>; every rule is under .pck. */
.pos-lookup-wrap .ant-modal-content { padding: 0; border-radius: var(--pos-radius, 10px); overflow: hidden; background: var(--pos-surface, #fff); }
.pos-lookup-wrap .ant-modal-body { padding: 0; }

.pck { display: flex; flex-direction: column; block-size: min(760px, 88vh); color: var(--pos-text, rgba(23,23,26,.9)); font-variant-numeric: tabular-nums; }
.pck-head { padding-block: 16px 12px; padding-inline: 20px; border-block-end: 1px solid var(--pos-border, #e2ded8); display: flex; flex-direction: column; gap: 12px; }
.pck-head-row { display: flex; align-items: center; justify-content: space-between; gap: 12px; }
.pck-head-title { display: flex; align-items: center; gap: 10px; }
.pck-head-title h2 { margin: 0; font-size: 17px; font-weight: 700; color: var(--pos-text, rgba(23,23,26,.9)); }
.pck-head-title small { color: var(--pos-text-2, rgba(23,23,26,.6)); font-size: 12px; }
.pck-head-icon { inline-size: 36px; block-size: 36px; border-radius: var(--pos-radius, 10px); background: var(--pos-primary-soft, #e9edeb); color: var(--pos-primary, #214d35); display: inline-flex; align-items: center; justify-content: center; }
.pck-icon-btn { inline-size: 40px; block-size: 40px; border-radius: var(--pos-radius, 10px); border: 1px solid var(--pos-border, #e2ded8); background: var(--pos-surface, #fff); color: var(--pos-text-2, rgba(23,23,26,.6)); display: inline-flex; align-items: center; justify-content: center; cursor: pointer; }

.pck-search { position: relative; display: flex; align-items: center; }
.pck-search-icon { position: absolute; inset-inline-start: 14px; color: var(--pos-text-2, rgba(23,23,26,.6)); pointer-events: none; }
.pck-search-input { inline-size: 100%; block-size: 52px; padding-inline: 44px 44px; border: 1.5px solid var(--pos-border, #e2ded8); border-radius: var(--pos-radius, 10px); font-size: 17px; color: var(--pos-text, rgba(23,23,26,.9)); background: var(--pos-surface, #fff); outline: none; }
.pck-search-input:focus { border-color: var(--pos-primary, #214d35); box-shadow: 0 0 0 3px var(--pos-primary-soft, #e9edeb); }
.pck-search-spin { position: absolute; inset-inline-end: 14px; }

.pck-body { flex: 1; min-block-size: 0; display: grid; grid-template-columns: minmax(240px, 340px) 1fr; }
.pck-results { overflow-y: auto; border-inline-end: 1px solid var(--pos-border, #e2ded8); padding: 8px; display: flex; flex-direction: column; gap: 4px; }
.pck-hint { padding: 16px; color: var(--pos-text-2, rgba(23,23,26,.6)); font-size: 13px; text-align: center; }
.pck-result { display: flex; align-items: center; gap: 10px; inline-size: 100%; min-block-size: 56px; padding-block: 8px; padding-inline: 10px; border: 1px solid transparent; border-radius: var(--pos-radius, 10px); background: transparent; color: inherit; text-align: start; cursor: pointer; }
.pck-result:hover, .pck-result.is-cursor { background: rgba(0,0,0,.03); }
.pck-result.is-active { border-color: var(--pos-primary, #214d35); background: var(--pos-primary-soft, #e9edeb); }
.pck-result-thumb { inline-size: 38px; block-size: 38px; flex: none; border-radius: 8px; background: var(--pos-primary-soft, #e9edeb); overflow: hidden; }
.pck-result-thumb img { inline-size: 100%; block-size: 100%; object-fit: cover; }
.pck-result-text { flex: 1; min-inline-size: 0; display: flex; flex-direction: column; }
.pck-result-text strong { font-size: 14px; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.pck-result-text small { color: var(--pos-text-2, rgba(23,23,26,.6)); direction: ltr; unicode-bidi: isolate; text-align: start; }
.pck-result-price { font-weight: 700; color: var(--pos-primary, #214d35); white-space: nowrap; }

.pck-detail { overflow-y: auto; padding-block: 16px; padding-inline: 20px; }
.pck-state { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 12px; min-block-size: 240px; color: var(--pos-text-2, rgba(23,23,26,.6)); text-align: center; }
.pck-empty svg { opacity: .35; }
.pck-retry { min-block-size: 44px; }

.pck-card { display: flex; flex-direction: column; gap: 18px; }
.pck-prod { display: flex; gap: 14px; align-items: center; }
.pck-prod-thumb { inline-size: 72px; block-size: 72px; flex: none; border-radius: var(--pos-radius, 10px); background: var(--pos-primary-soft, #e9edeb); overflow: hidden; }
.pck-prod-thumb img { inline-size: 100%; block-size: 100%; object-fit: cover; }
.pck-prod-text { min-inline-size: 0; }
.pck-prod-text h3 { margin: 0 0 6px; font-size: 18px; font-weight: 700; color: var(--pos-text, rgba(23,23,26,.9)); }
.pck-prod-meta { display: flex; flex-wrap: wrap; gap: 6px; }
.pck-prod-meta span { padding-block: 2px; padding-inline: 8px; border-radius: 999px; border: 1px solid var(--pos-border, #e2ded8); font-size: 12px; color: var(--pos-text-2, rgba(23,23,26,.6)); }
.pck-ltr { direction: ltr; unicode-bidi: isolate; }

.pck-variants { display: flex; flex-wrap: wrap; gap: 6px; }
.pck-chip { min-block-size: 40px; padding-inline: 14px; border-radius: 999px; border: 1px solid var(--pos-border, #e2ded8); background: var(--pos-surface, #fff); color: var(--pos-text, rgba(23,23,26,.9)); font-size: 13px; cursor: pointer; }
.pck-chip.is-active { border-color: var(--pos-primary, #214d35); background: var(--pos-primary, #214d35); color: #fff; }

.pck-prices { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 10px; }
.pck-price { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 6px; padding: 12px 14px; border: 1px solid var(--pos-border, #e2ded8); border-radius: var(--pos-radius, 10px); }
.pck-price.is-main { border-color: var(--pos-primary, #214d35); background: var(--pos-primary-soft, #e9edeb); }
.pck-price-label { flex-basis: 100%; font-size: 12px; font-weight: 600; color: var(--pos-text-2, rgba(23,23,26,.6)); }
.pck-price-value { font-size: 22px; font-weight: 800; color: var(--pos-text, rgba(23,23,26,.9)); }
.pck-price.is-main .pck-price-value { color: var(--pos-primary, #214d35); }
.pck-price small { color: var(--pos-text-2, rgba(23,23,26,.6)); }
.pck-discount { padding-block: 1px; padding-inline: 8px; border-radius: 999px; background: color-mix(in srgb, var(--pos-accent, #ae8d53) 18%, transparent); color: var(--pos-accent, #ae8d53); font-size: 12px; font-weight: 700; }

.pck-section h4 { margin: 0 0 8px; font-size: 13px; font-weight: 700; color: var(--pos-text-2, rgba(23,23,26,.6)); }
.pck-tiers { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 8px; }
.pck-tier { display: flex; justify-content: space-between; gap: 8px; padding-block: 8px; padding-inline: 12px; border: 1px dashed var(--pos-border, #e2ded8); border-radius: var(--pos-radius, 10px); font-size: 13px; }
.pck-tier strong { color: var(--pos-text, rgba(23,23,26,.9)); }

.pck-table { inline-size: 100%; border-collapse: separate; border-spacing: 0; border: 1px solid var(--pos-border, #e2ded8); border-radius: var(--pos-radius, 10px); overflow: hidden; font-size: 14px; }
.pck-table th, .pck-table td { padding-block: 10px; padding-inline: 14px; text-align: start; border-block-end: 1px solid var(--pos-border, #e2ded8); }
.pck-table th { font-size: 12px; font-weight: 700; color: var(--pos-text-2, rgba(23,23,26,.6)); background: rgba(0,0,0,.02); }
.pck-table tbody tr:last-child td { border-block-end: 0; }
.pck-table tfoot td { font-weight: 800; border-block-start: 1px solid var(--pos-border, #e2ded8); border-block-end: 0; background: var(--pos-primary-soft, #e9edeb); }
.pck-table .pck-num { text-align: end; font-weight: 700; }
.pck-table tr.is-zero .pck-num { color: #b4232c; }
.pck-table tr.is-low .pck-num { color: var(--pos-accent, #ae8d53); }
.pck-muted { color: var(--pos-text-2, rgba(23,23,26,.6)); font-weight: 500; }

@media (max-width: 720px) {
  .pck { block-size: 92vh; }
  .pck-body { grid-template-columns: 1fr; grid-template-rows: auto 1fr; }
  .pck-results { max-block-size: 34vh; border-inline-end: 0; border-block-end: 1px solid var(--pos-border, #e2ded8); }
  .pck-results.is-collapsed { display: none; }
}
</style>
