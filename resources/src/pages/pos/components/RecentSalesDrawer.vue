<template>
  <a-drawer
    :open="open"
    :width="width"
    :placement="placement"
    :title="$t('Pos_recent_sales')"
    class="pos-recent-drawer"
    :body-style="{ padding: '12px 14px' }"
    destroy-on-close
    @close="close"
    @after-open-change="onAfterOpenChange"
  >
    <div class="prs-toolbar">
      <a-segmented
        v-if="canViewBranch"
        v-model:value="scope"
        :options="scopeOptions"
        size="middle"
        class="prs-scope"
      />
      <div class="prs-search">
        <a-input
          ref="searchInput"
          v-model:value="q"
          allow-clear
          :placeholder="$t('Pos_recent_search')"
          autocomplete="off"
          @press-enter="onEnter"
          @input="onInput"
        >
          <template #prefix><SearchOutlined class="prs-muted" /></template>
        </a-input>
        <a-button :loading="loading" :title="$t('Refresh')" @click="load">
          <template #icon><ReloadOutlined /></template>
        </a-button>
      </div>
      <div v-if="!q" class="prs-hint">{{ $t('Pos_recent_window_hint') }}</div>
    </div>

    <a-spin :spinning="loading">
      <div v-if="error" class="prs-empty prs-error">{{ error }}</div>
      <div v-else-if="!sales.length && !loading" class="prs-empty">
        {{ q ? $t('Pos_recent_not_found') : $t('Pos_recent_empty') }}
      </div>

      <ul v-else class="prs-list">
        <li
          v-for="sale in sales"
          :key="sale.id"
          class="prs-row"
          :class="{ 'is-focused': focusedId === sale.id }"
        >
          <div class="prs-row-main">
            <div class="prs-line1">
              <span class="prs-ref">{{ sale.Ref }}</span>
              <span class="prs-time">{{ timeOf(sale) }}</span>
              <span class="prs-total">{{ money(sale.GrandTotal) }}</span>
            </div>
            <div class="prs-line2">
              <span class="prs-customer" :title="sale.client_phone || ''">{{ sale.client_name || '—' }}</span>
              <span v-if="scope === 'branch' && sale.cashier_name" class="prs-cashier">· {{ sale.cashier_name }}</span>
              <span class="prs-tags">
                <a-tag :color="statusColor(sale.payment_statut)" class="prs-tag">{{ statusLabel(sale.payment_statut) }}</a-tag>
                <a-tag v-if="sale.sale_has_return === 'yes'" class="prs-tag prs-tag-returned">{{ $t('Pos_recent_returned') }}</a-tag>
              </span>
            </div>
            <div v-if="Number(sale.due) > 0.0001" class="prs-line3">
              {{ $t('Due') }}: <span class="prs-num">{{ money(sale.due) }}</span>
            </div>
          </div>
          <div class="prs-actions">
            <a-button size="small" class="prs-btn" @click="$emit('reprint', sale.id)">
              <template #icon><PrinterOutlined /></template>
              {{ $t('Pos_recent_reprint') }}
            </a-button>
            <a-button size="small" class="prs-btn" :disabled="!canReturn" @click="pick('return', sale)">
              <template #icon><RollbackOutlined /></template>
              {{ $t('Pos_recent_return') }}
            </a-button>
            <a-button size="small" class="prs-btn" :disabled="!canReturn" @click="pick('exchange', sale)">
              <template #icon><SwapOutlined /></template>
              {{ $t('Pos_recent_exchange') }}
            </a-button>
          </div>
        </li>
      </ul>
    </a-spin>
  </a-drawer>
</template>

<script>
import { PrinterOutlined, ReloadOutlined, RollbackOutlined, SearchOutlined, SwapOutlined } from '@ant-design/icons-vue';
import axios from '../../../pos-compat/axios';
import { getPriceDecimals } from '../../../pos-compat/priceFormat';
import { serverMessage } from '../../../pos-compat/serverError';

/**
 * Recent POS sales: reprint, return or exchange without typing the
 * reference. Data: GET pos/recent-sales (PosController::recentSales).
 * "Mine" = the cashier's sales today / this shift; "Branch" (record_view
 * only) = every sale of the warehouse today. Searching (or scanning the
 * receipt QR) looks further back.
 *
 * The parent does the work: reprint(saleId), return(sale), exchange(sale).
 * `sale` rows carry the keys PosReturnModal / PosExchangeModal selectSale()
 * read (id, Ref, client_id, client_name, GrandTotal, warehouse_name).
 */
export default {
  name: 'RecentSalesDrawer',
  components: { PrinterOutlined, ReloadOutlined, RollbackOutlined, SearchOutlined, SwapOutlined },
  props: {
    open: { type: Boolean, default: false },
    warehouseId: { type: [Number, String], default: null },
    currency: { type: String, default: '' },
    limit: { type: Number, default: 30 },
    width: { type: [Number, String], default: 460 },
    placement: { type: String, default: 'right' },
  },
  emits: ['update:open', 'reprint', 'return', 'exchange'],
  data() {
    return {
      scope: 'mine',
      q: '',
      sales: [],
      loading: false,
      error: '',
      canViewBranch: false,
      canReturn: true,
      focusedId: null,
      seq: 0,
      debounce: null,
    };
  },
  computed: {
    scopeOptions() {
      return [
        { label: this.$t('Pos_recent_mine'), value: 'mine' },
        { label: this.$t('Pos_recent_branch'), value: 'branch' },
      ];
    },
    priceDecimals() {
      return getPriceDecimals();
    },
  },
  watch: {
    // Each opening starts from today's list, not the previous search.
    open(value) {
      if (!value) return;
      this.q = '';
      this.sales = [];
      this.focusedId = null;
      this.load();
    },
    scope() {
      this.load();
    },
    warehouseId() {
      if (this.open && this.scope === 'branch') this.load();
    },
  },
  mounted() {
    if (this.open) this.load();
  },
  beforeUnmount() {
    clearTimeout(this.debounce);
  },
  methods: {
    close() {
      this.$emit('update:open', false);
    },
    onAfterOpenChange(visible) {
      if (visible) this.$nextTick(() => this.$refs.searchInput && this.$refs.searchInput.focus());
    },
    onInput() {
      clearTimeout(this.debounce);
      this.debounce = setTimeout(() => this.load(), 350);
    },
    // Scanners type the value then Enter: search right away.
    onEnter() {
      clearTimeout(this.debounce);
      this.load();
    },
    async load() {
      clearTimeout(this.debounce);
      const seq = ++this.seq;
      this.loading = true;
      this.error = '';
      const params = { scope: this.scope, limit: this.limit };
      const q = (this.q || '').trim();
      if (q) params.q = q;
      if (this.warehouseId) params.warehouse_id = this.warehouseId;
      try {
        const { data } = await axios.get('pos/recent-sales', { params });
        if (seq !== this.seq) return;
        this.sales = (data && data.sales) || [];
        this.canViewBranch = !!(data && data.can_view_branch);
        this.canReturn = !(data && data.can_return === false);
        this.focusedId = q && this.sales.length === 1 ? this.sales[0].id : null;
      } catch (e) {
        if (seq !== this.seq) return;
        // Branch view refused (no record_view): fall back to "mine".
        if (this.scope === 'branch' && e && e.response && e.response.status === 403) {
          this.canViewBranch = false;
          this.scope = 'mine';
          return;
        }
        this.sales = [];
        this.error = serverMessage(e, this.$t('Pos_recent_load_failed'));
      } finally {
        if (seq === this.seq) this.loading = false;
      }
    },
    // Return / exchange open a modal: close the drawer so it is in front.
    pick(action, sale) {
      this.$emit(action, { ...sale });
      this.close();
    },
    money(value) {
      const n = parseFloat(value) || 0;
      const formatted = n.toLocaleString('en-US', {
        minimumFractionDigits: this.priceDecimals,
        maximumFractionDigits: this.priceDecimals,
      });
      return this.currency ? `${formatted} ${this.currency}` : formatted;
    },
    timeOf(sale) {
      const today = new Date();
      const pad = (n) => String(n).padStart(2, '0');
      const todayStr = `${today.getFullYear()}-${pad(today.getMonth() + 1)}-${pad(today.getDate())}`;
      const time = sale.time ? String(sale.time).slice(0, 5) : '';
      if (!sale.date || String(sale.date).slice(0, 10) === todayStr) return time;
      return `${String(sale.date).slice(5, 10)} ${time}`.trim();
    },
    statusColor(status) {
      if (status === 'paid') return 'green';
      if (status === 'partial') return 'orange';
      return 'red';
    },
    statusLabel(status) {
      if (status === 'paid') return this.$t('Paid');
      if (status === 'partial') return this.$t('partial');
      return this.$t('Unpaid');
    },
  },
};
</script>

<style scoped>
.prs-toolbar {
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin-bottom: 12px;
}
.prs-scope {
  align-self: flex-start;
}
.prs-search {
  display: flex;
  gap: 6px;
}
.prs-search :deep(.ant-input-affix-wrapper) {
  flex: 1;
  border-radius: var(--pos-radius, 10px);
}
.prs-hint {
  font-size: 12px;
  color: var(--pos-text-2, rgba(23, 23, 26, 0.6));
}
.prs-muted {
  color: var(--pos-text-2, rgba(23, 23, 26, 0.6));
}
.prs-empty {
  padding: 32px 8px;
  text-align: center;
  color: var(--pos-text-2, rgba(23, 23, 26, 0.6));
}
.prs-error {
  color: var(--pos-danger, #d64545);
}
.prs-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.prs-row {
  background: var(--pos-surface, #fff);
  border: 1px solid var(--pos-border, #e2ded8);
  border-radius: var(--pos-radius, 10px);
  padding: 10px 12px;
  color: var(--pos-text, rgba(23, 23, 26, 0.9));
}
.prs-row.is-focused {
  border-color: var(--pos-primary, #214d35);
  background: var(--pos-primary-soft, #e9edeb);
}
.prs-line1 {
  display: flex;
  align-items: baseline;
  gap: 8px;
}
.prs-ref {
  font-weight: 600;
  font-family: 'JetBrains Mono', ui-monospace, monospace;
  direction: ltr;
  unicode-bidi: isolate;
}
.prs-time {
  font-size: 12px;
  color: var(--pos-text-2, rgba(23, 23, 26, 0.6));
  font-variant-numeric: tabular-nums;
  direction: ltr;
  unicode-bidi: isolate;
}
.prs-total {
  margin-inline-start: auto;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  color: var(--pos-primary, #214d35);
  white-space: nowrap;
}
.prs-line2 {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-top: 4px;
  font-size: 13px;
  min-width: 0;
}
.prs-customer {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  min-width: 0;
}
.prs-cashier {
  color: var(--pos-text-2, rgba(23, 23, 26, 0.6));
  white-space: nowrap;
}
.prs-tags {
  margin-inline-start: auto;
  display: inline-flex;
  gap: 4px;
  flex-shrink: 0;
}
.prs-tag {
  margin: 0;
  border-radius: 6px;
}
.prs-tag-returned {
  color: var(--pos-accent, #ae8d53);
  border-color: var(--pos-accent, #ae8d53);
  background: transparent;
}
.prs-line3 {
  margin-top: 2px;
  font-size: 12px;
  color: var(--pos-danger, #d64545);
}
.prs-num {
  font-variant-numeric: tabular-nums;
}
.prs-actions {
  display: flex;
  gap: 6px;
  margin-top: 8px;
  flex-wrap: wrap;
}
.prs-btn {
  border-radius: 8px;
}
</style>
