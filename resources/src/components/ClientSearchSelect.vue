<template>
  <a-select
    :value="value"
    show-search
    :filter-option="false"
    :placeholder="placeholder"
    :options="options"
    :disabled="disabled"
    :loading="loading"
    @search="onSearch"
    @change="onChange"
    @dropdown-visible-change="onOpen"
  >
    <template #notFoundContent>
      <div v-if="loading" class="css-loading"><a-spin size="small" /></div>
      <a-empty v-else :image="simpleImage" :description="$t('NodataAvailable')" />
    </template>
  </a-select>
</template>

<script setup>
/**
 * Customer picker of the sale / quotation forms, searching on the server
 * (GET search_clients — name, phone or code; 300 ms debounce) instead of
 * receiving every customer in the form's bootstrap call.
 *
 * `known` holds customers the parent already has (the default/walk-in
 * customer and the document's own customer from the bootstrap call, or one
 * just created with Quick Add) so the selected value always shows its name.
 */
import { ref, computed, onBeforeUnmount } from 'vue';
import { message, Empty } from 'ant-design-vue';
import http from '../lib/http';
import { apiError } from '../lib/apiError';

const props = defineProps({
  value: { type: [Number, String], default: undefined },
  known: { type: Array, default: () => [] },
  disabled: { type: Boolean, default: false },
  placeholder: { type: String, default: '' },
});
const emit = defineEmits(['update:value', 'change']);

const simpleImage = Empty.PRESENTED_IMAGE_SIMPLE;
const results = ref([]);
const loading = ref(false);
const loadedQuery = ref(null);
let timer = null;
let seq = 0;

function label(c) {
  return c.phone ? `${c.name} — ${c.phone}` : c.name;
}

const options = computed(() => {
  const seen = new Set();
  const out = [];
  // Search results first; known customers fill in so the current value
  // always has a label.
  for (const c of [...results.value, ...props.known]) {
    if (!c || seen.has(c.id)) continue;
    seen.add(c.id);
    out.push({ value: c.id, label: label(c), client: c });
  }
  return out;
});

async function load(query) {
  const mySeq = ++seq;
  loading.value = true;
  try {
    const data = await http.get('search_clients', { search: query });
    if (mySeq !== seq) return;
    results.value = data?.clients || [];
    loadedQuery.value = query;
  } catch (e) {
    if (mySeq !== seq) return;
    message.error(apiError(e));
  } finally {
    if (mySeq === seq) loading.value = false;
  }
}

function onSearch(text) {
  if (timer) clearTimeout(timer);
  timer = setTimeout(() => {
    timer = null;
    load(text.trim());
  }, 300);
}

function onOpen(open) {
  if (open && loadedQuery.value === null) load('');
}

function onChange(id, option) {
  emit('update:value', id);
  emit('change', id, option?.client || null);
}

onBeforeUnmount(() => { if (timer) clearTimeout(timer); });
</script>

<style scoped>
.css-loading { display: flex; justify-content: center; padding: 8px 0; }
</style>
