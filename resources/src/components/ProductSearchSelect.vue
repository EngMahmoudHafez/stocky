<template>
  <!-- Capture phase: decides about Enter BEFORE antd's own handler would pick
       whatever (possibly stale) option is highlighted. -->
  <div class="product-search-select" @keydown.capture="onKeydownCapture">
    <a-select
      :value="null"
      show-search
      :filter-option="false"
      :search-value="searchText"
      :placeholder="placeholder"
      :options="options"
      :disabled="disabled"
      :loading="loading"
      style="width: 100%"
      @search="onSearch"
      @select="onSelect"
      @dropdown-visible-change="onOpen"
    >
      <template #notFoundContent>
        <div v-if="loading" class="pss-loading"><a-spin size="small" /></div>
        <a-empty v-else :image="simpleImage" :description="$t('NodataAvailable')" />
      </template>
    </a-select>
  </div>
</template>

<script setup>
/**
 * Product picker for the invoice forms, searching on the server
 * (get_Products_by_warehouse + search/limit, 300 ms debounce) instead of
 * filtering a full download of the branch in the browser.
 *
 * - `pick` (product row) when an option is chosen.
 * - `scan` (code) when Enter is pressed on a typed/scanned code: the parent
 *   resolves it exactly like a camera scan (weighing codes, stock rules,
 *   "not found" message), so a handheld scanner keeps adding lines instantly
 *   even if it types faster than the debounce.
 */
import { ref, computed, watch, onBeforeUnmount } from 'vue';
import { message, Empty } from 'ant-design-vue';
import { searchWarehouseProducts, productKey, isExactCode, PICKER_LIMIT } from '../lib/productSearch';
import { apiError } from '../lib/apiError';

const props = defineProps({
  warehouseId: { type: [Number, String], default: null },
  /** Extra endpoint params (stock, is_sale, product_service, product_combo…). */
  params: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
  placeholder: { type: String, default: '' },
  /** Row field shown in brackets after the name (qte, qte_sale), or none. */
  stockField: { type: String, default: '' },
  /** Optional client-side row filter (kept for rules the server can't know). */
  filter: { type: Function, default: null },
});
const emit = defineEmits(['pick', 'scan']);

const DEBOUNCE_MS = 300;
const simpleImage = Empty.PRESENTED_IMAGE_SIMPLE;

const rows = ref([]);
const searchText = ref('');
const loading = ref(false);
// Query the current rows belong to; null = stale (typing, or params changed).
const loadedQuery = ref(null);
let isOpen = false;
let timer = null;
let seq = 0;

const visibleRows = computed(() => {
  const seen = new Set();
  return rows.value.filter(p => {
    const k = productKey(p);
    if (seen.has(k)) return false;
    seen.add(k);
    return props.filter ? props.filter(p) : true;
  });
});

const options = computed(() => visibleRows.value.map(p => {
  const stock = props.stockField && p[props.stockField] !== undefined && p[props.stockField] !== null
    ? ` (${p[props.stockField]})`
    : '';
  return { value: productKey(p), label: `${p.code} — ${p.name}${stock}` };
}));

function cancelPending() {
  if (timer) clearTimeout(timer);
  timer = null;
}

async function load(query) {
  cancelPending();
  const mySeq = ++seq;
  if (!props.warehouseId) {
    rows.value = [];
    loadedQuery.value = null;
    loading.value = false;
    return;
  }
  loading.value = true;
  try {
    const data = await searchWarehouseProducts(props.warehouseId, props.params, query, PICKER_LIMIT);
    if (mySeq !== seq) return; // a newer search already went out
    rows.value = data;
    loadedQuery.value = query;
  } catch (e) {
    if (mySeq !== seq) return;
    rows.value = [];
    loadedQuery.value = null;
    message.error(apiError(e));
  } finally {
    if (mySeq === seq) loading.value = false;
  }
}

function onSearch(text) {
  searchText.value = text;
  if (!text && !isOpen) {
    // antd clears the text when the dropdown closes: nothing to fetch.
    cancelPending();
    seq++;
    rows.value = [];
    loadedQuery.value = null;
    loading.value = false;
    return;
  }
  // Old options must not stay selectable while the new query is in flight.
  rows.value = [];
  loadedQuery.value = null;
  loading.value = !!props.warehouseId;
  cancelPending();
  seq++;
  timer = setTimeout(() => load(text.trim()), DEBOUNCE_MS);
}

function onOpen(open) {
  isOpen = open;
  if (open && loadedQuery.value === null && !timer) load(searchText.value.trim());
}

function onSelect(key) {
  const p = visibleRows.value.find(r => productKey(r) === key);
  searchText.value = '';
  loadedQuery.value = null;
  if (p) emit('pick', p);
}

function submitCode(code) {
  searchText.value = '';
  rows.value = [];
  loadedQuery.value = null;
  emit('scan', code);
}

function onKeydownCapture(event) {
  if (event.key !== 'Enter' || event.isComposing) return;
  const code = searchText.value.trim();
  if (!code) return;

  const fresh = loadedQuery.value === code && !loading.value && !timer;
  if (fresh && !visibleRows.value.some(p => isExactCode(p, code))) {
    // Typed text, results are current and none is an exact code: let antd
    // choose the highlighted option as usual (keyboard navigation).
    return;
  }

  event.preventDefault();
  event.stopPropagation();

  if (fresh) {
    submitCode(code);
    return;
  }
  // Typed faster than the debounce (a scanner): look it up right now.
  cancelPending();
  load(code).then(() => {
    if (searchText.value.trim() !== code) return; // user kept typing
    const weighingLike = code.length === 13 && /^\d+$/.test(code);
    if (weighingLike || visibleRows.value.some(p => isExactCode(p, code))) submitCode(code);
  });
}

watch(
  () => [props.warehouseId, JSON.stringify(props.params)],
  () => {
    cancelPending();
    seq++;
    rows.value = [];
    loadedQuery.value = null;
    loading.value = false;
  },
);

onBeforeUnmount(cancelPending);
</script>

<style scoped>
.product-search-select { flex: 1; min-width: 0; }
.pss-loading { display: flex; justify-content: center; padding: 8px 0; }
</style>
