<template>
  <a-modal
    :open="open"
    :footer="null"
    :closable="false"
    :width="560"
    :body-style="{ padding: 0 }"
    wrap-class-name="quick-search-wrap"
    destroy-on-close
    @cancel="close"
  >
    <div class="qs" :class="{ 'qs--dark': dark }">
      <div class="qs-field">
        <SearchOutlined class="qs-field-ic" aria-hidden="true" />
        <input
          ref="inputRef"
          v-model="query"
          class="qs-input"
          type="text"
          role="combobox"
          autocomplete="off"
          spellcheck="false"
          :placeholder="$t('Quick_Search_Placeholder')"
          :aria-label="$t('Quick_Search')"
          aria-autocomplete="list"
          :aria-expanded="results.length > 0"
          :aria-controls="listId"
          :aria-activedescendant="results.length ? optionId(active) : undefined"
          @keydown="onKeydown"
        />
        <kbd class="qs-kbd" aria-hidden="true">Esc</kbd>
      </div>

      <ul v-if="results.length" :id="listId" ref="listRef" class="qs-list" role="listbox" :aria-label="$t('Quick_Search')">
        <li
          v-for="(item, i) in results"
          :id="optionId(i)"
          :key="item.id"
          role="option"
          class="qs-item"
          :class="{ 'qs-item--active': i === active }"
          :aria-selected="i === active"
          @mousemove="active = i"
          @click="openItem(item)"
        >
          <span class="qs-item-label">{{ item.label }}</span>
          <span v-if="item.trail" class="qs-item-trail">{{ item.trail }}</span>
        </li>
      </ul>
      <div v-else class="qs-empty" role="status">{{ $t('No_results') }}</div>

      <div class="qs-foot" aria-hidden="true">{{ $t('Quick_Search_Hint') }}</div>
    </div>
  </a-modal>
</template>

<script setup>
/**
 * Ctrl+K / ⌘K quick page search over the navigation the user can actually
 * see: menuStore.menu (module toggles, saved order) filtered with the same
 * permission check the sidebars use. Matching ignores Arabic diacritics and
 * letter variants (أ/إ/آ → ا، ة → ه، ى → ي) and also accepts the English label,
 * so "مرتجع", "مرتجعات" and "return" all find the returns pages.
 */
import { ref, computed, watch, nextTick, onMounted, onBeforeUnmount } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { SearchOutlined } from '@ant-design/icons-vue';
import { resolveTarget } from '../config/menu';
import { useAuthStore } from '../stores/auth';
import { useMenuStore } from '../stores/menu';
import { isEntryAllowed } from '../lib/saasAccess';

const props = defineProps({
  open: { type: Boolean, default: false },
  dark: { type: Boolean, default: false },
});
const emit = defineEmits(['update:open']);

const { t, locale } = useI18n();
const router = useRouter();
const auth = useAuthStore();
const menuStore = useMenuStore();

const query = ref('');
const active = ref(0);
const inputRef = ref();
const listRef = ref();
const listId = `qs-list-${Math.random().toString(36).slice(2, 8)}`;
const optionId = i => `${listId}-opt-${i}`;

/** Lower-cases and folds Arabic variants so typing is forgiving. */
function normalizeSearch(text) {
  return String(text || '')
    .toLowerCase()
    .replace(/[ً-ْٰـ]/g, '') // tashkeel + tatweel
    .replace(/[أإآٱ]/g, 'ا')
    .replace(/ة/g, 'ه')
    .replace(/ى/g, 'ي')
    .replace(/ؤ/g, 'و')
    .replace(/ئ/g, 'ي')
    .replace(/[_\-–—/›>|()]+/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
}

function labelOf(entry) {
  if (entry.raw) return entry.label;
  if (entry.labelKeys) return entry.labelKeys.map(k => t(k)).join(' ');
  return t(entry.label);
}
function englishOf(entry) {
  const keys = entry.labelKeys || [entry.label];
  return keys.map(k => t(k, {}, { locale: 'en' })).join(' ');
}
function targetOf(entry) {
  if (entry.href) return { type: 'external', path: entry.href };
  return resolveTarget(entry.to);
}

// Flat, permission-filtered list of every reachable page (up to 3 levels).
const pages = computed(() => {
  void locale.value; // re-label on language switch
  const out = [];
  const seen = new Set();
  const push = (entry, trail, groupKey) => {
    if (!entry.to && !entry.href) return;
    if (!isEntryAllowed(entry, auth, groupKey)) return;
    const target = targetOf(entry);
    if (!target || seen.has(target.path)) return;
    seen.add(target.path);
    const label = labelOf(entry);
    out.push({
      id: target.path,
      label,
      trail: trail.join(' › '),
      target,
      haystack: normalizeSearch([label, englishOf(entry), entry.label, ...trail].join(' ')),
    });
  };
  for (const group of menuStore.menu) {
    if (!isEntryAllowed(group, auth, group.key)) continue;
    if (!group.children) {
      push(group, [], group.key);
      continue;
    }
    const groupLabel = labelOf(group);
    for (const child of group.children) {
      if (child.children) {
        if (!isEntryAllowed(child, auth, group.key)) continue;
        const subLabel = labelOf(child);
        child.children.forEach(leaf => push(leaf, [groupLabel, subLabel], group.key));
      } else {
        push(child, [groupLabel], group.key);
      }
    }
  }
  return out;
});

const results = computed(() => {
  const tokens = normalizeSearch(query.value).split(' ').filter(Boolean);
  if (!tokens.length) return pages.value.slice(0, 12);
  const matched = pages.value.filter(p => tokens.every(tok => p.haystack.includes(tok)));
  // Labels that start with the query first, then the rest in menu order.
  const first = normalizeSearch(query.value);
  return matched
    .map((p, i) => ({ p, i, rank: normalizeSearch(p.label).startsWith(first) ? 0 : 1 }))
    .sort((a, b) => a.rank - b.rank || a.i - b.i)
    .slice(0, 30)
    .map(x => x.p);
});

watch(results, () => { active.value = 0; });

watch(() => props.open, async (isOpen) => {
  if (!isOpen) return;
  query.value = '';
  active.value = 0;
  await nextTick();
  // The modal mounts its content on open; focus after it rendered.
  setTimeout(() => inputRef.value && inputRef.value.focus(), 30);
});

function close() {
  emit('update:open', false);
}

function openItem(item) {
  if (!item) return;
  close();
  const { type, path } = item.target;
  if (type === 'next') router.push(path);
  else if (type === 'external') window.open(path, '_blank', 'noopener');
  else window.location.href = path;
}

function scrollActiveIntoView() {
  nextTick(() => {
    const el = document.getElementById(optionId(active.value));
    if (el && el.scrollIntoView) el.scrollIntoView({ block: 'nearest' });
  });
}

function onKeydown(e) {
  const n = results.value.length;
  if (e.key === 'ArrowDown') {
    e.preventDefault();
    if (n) active.value = (active.value + 1) % n;
    scrollActiveIntoView();
  } else if (e.key === 'ArrowUp') {
    e.preventDefault();
    if (n) active.value = (active.value - 1 + n) % n;
    scrollActiveIntoView();
  } else if (e.key === 'Home' && n) {
    e.preventDefault();
    active.value = 0;
    scrollActiveIntoView();
  } else if (e.key === 'End' && n) {
    e.preventDefault();
    active.value = n - 1;
    scrollActiveIntoView();
  } else if (e.key === 'Enter') {
    e.preventDefault();
    openItem(results.value[active.value]);
  } else if (e.key === 'Escape') {
    e.preventDefault();
    close();
  }
}

// Global shortcut: Ctrl+K (Windows/Linux) or ⌘K (macOS) toggles the search.
function onGlobalKeydown(e) {
  if ((e.ctrlKey || e.metaKey) && !e.altKey && !e.shiftKey && String(e.key).toLowerCase() === 'k') {
    e.preventDefault();
    emit('update:open', !props.open);
  }
}
onMounted(() => window.addEventListener('keydown', onGlobalKeydown));
onBeforeUnmount(() => window.removeEventListener('keydown', onGlobalKeydown));
</script>

<style scoped>
.qs { display: flex; flex-direction: column; max-height: min(70vh, 560px); }
.qs-field { display: flex; align-items: center; gap: 10px; padding: 12px 16px; border-bottom: 1px solid #f0f0f0; }
.qs-field-ic { color: #8c8c8c; font-size: 16px; }
.qs-input { flex: 1; min-width: 0; border: none; outline: none; background: transparent; font-size: 16px; color: inherit; padding: 4px 0; }
.qs-kbd { font-size: 11px; color: #8c8c8c; border: 1px solid #e5e5e5; border-radius: 4px; padding: 1px 6px; }
.qs-list { list-style: none; margin: 0; padding: 6px; overflow-y: auto; flex: 1; }
.qs-item { display: flex; flex-direction: column; gap: 2px; padding: 9px 12px; border-radius: 8px; cursor: pointer; min-height: 44px; justify-content: center; }
.qs-item--active { background: rgba(109, 40, 217, 0.08); outline: 2px solid rgba(109, 40, 217, 0.35); outline-offset: -2px; }
.qs-item-label { font-weight: 500; color: #1f1f1f; }
.qs-item-trail { font-size: 12px; color: #595959; }
.qs-empty { padding: 28px 16px; text-align: center; color: #595959; }
.qs-foot { padding: 8px 16px; border-top: 1px solid #f0f0f0; font-size: 12px; color: #595959; }
.qs--dark .qs-field, .qs--dark .qs-foot { border-color: #303030; }
.qs--dark .qs-item-label { color: #f0f0f0; }
.qs--dark .qs-item-trail, .qs--dark .qs-empty, .qs--dark .qs-foot { color: #bfbfbf; }
.qs--dark .qs-item--active { background: rgba(255, 255, 255, 0.08); }
</style>
