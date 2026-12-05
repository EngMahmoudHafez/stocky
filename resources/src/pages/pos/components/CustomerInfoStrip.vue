<template>
  <div class="pos-customer-strip" :class="{ 'is-empty': !hasClient }">
    <template v-if="hasClient">
      <span v-if="tier" class="pcs-chip pcs-tier" :title="$t('Customer_tier')">
        <TagOutlined />
        <span class="pcs-tier-name">{{ tier.name }}</span>
        <span class="pcs-tier-meta">
          {{ tier.price_type === 'wholesale' ? $t('Pos_tier_wholesale') : $t('Pos_tier_retail') }}<template v-if="Number(tier.discount_pct) > 0"> · <bdi class="pcs-num">-{{ pct(tier.discount_pct) }}%</bdi></template>
        </span>
      </span>

      <span v-if="Math.abs(balance) > 0.0001" class="pcs-chip" :class="balance > 0.0001 ? 'pcs-owes' : 'pcs-ok'">
        <span class="pcs-label">{{ balance < -0.0001 ? $t('Pos_strip_in_credit') : $t('Pos_strip_owes') }}</span>
        <bdi class="pcs-num">{{ money(Math.abs(balance)) }}</bdi>
      </span>

      <span v-if="creditLimit > 0" class="pcs-chip" :class="{ 'pcs-over': creditLeft <= 0.0001 }">
        <span class="pcs-label">{{ $t('Pos_strip_credit_limit') }}</span>
        <bdi class="pcs-num">{{ money(creditLimit) }}</bdi>
        <span class="pcs-sep">·</span>
        <span class="pcs-label">{{ creditLeft <= 0.0001 ? $t('Pos_strip_over_limit') : $t('Pos_strip_credit_left') }}</span>
        <bdi v-if="creditLeft > 0.0001" class="pcs-num">{{ money(creditLeft) }}</bdi>
      </span>

      <span v-if="points !== null" class="pcs-chip pcs-points">
        <StarOutlined />
        <span class="pcs-label">{{ $t('Points') }}</span>
        <bdi class="pcs-num">{{ formatNumber(points) }}</bdi>
      </span>
    </template>

    <div v-if="showSalesperson && agentOptions.length" class="pcs-agent">
      <UserOutlined class="pcs-agent-icon" />
      <a-select
        :value="selectedAgent"
        :options="agentOptions"
        :placeholder="$t('Pos_strip_salesperson')"
        :filter-option="filterAgent"
        allow-clear
        show-search
        size="small"
        class="pcs-agent-select"
        :popup-match-select-width="false"
        @change="onAgentChange"
      />
    </div>
  </div>
</template>

<script>
import { StarOutlined, TagOutlined, UserOutlined } from '@ant-design/icons-vue';
import axios from '../../../pos-compat/axios';
import { getPriceDecimals } from '../../../pos-compat/priceFormat';

/**
 * Compact customer facts for the cart header + optional salesperson picker.
 *
 * `client` (all optional, PosPage has no single object; build it from):
 *   { id: selectedClientId, name: client_name,
 *     netBalance: selectedClientNetBalance,     // > 0 owes us, < 0 in credit
 *     credit_limit: selectedClientCreditLimit,  // <= 0 means no limit
 *     points: clientIsEligible ? selectedClientPoints : null,
 *     tier: clientTier }                        // { name, price_type, discount_pct } | null
 *
 * `salesAgents`: [{ id, name, code? }]. Leave it null and the strip loads
 * the active agents itself (GET sales_agents_list_for_select). An empty list
 * hides the picker.
 */
export default {
  name: 'CustomerInfoStrip',
  components: { StarOutlined, TagOutlined, UserOutlined },
  props: {
    client: { type: Object, default: null },
    salesAgents: { type: Array, default: null },
    salesAgentId: { type: [Number, String], default: null },
    currency: { type: String, default: '' },
    showSalesperson: { type: Boolean, default: true },
  },
  emits: ['update:salesAgentId'],
  data() {
    return { loadedAgents: [] };
  },
  computed: {
    hasClient() {
      return !!(this.client && this.client.id);
    },
    tier() {
      return (this.client && this.client.tier) || null;
    },
    balance() {
      const c = this.client || {};
      return parseFloat(c.netBalance ?? c.balance ?? 0) || 0;
    },
    creditLimit() {
      return parseFloat((this.client && this.client.credit_limit) || 0) || 0;
    },
    creditLeft() {
      return this.creditLimit - Math.max(0, this.balance);
    },
    points() {
      const p = this.client ? this.client.points : null;
      return p === null || p === undefined || p === '' ? null : (parseFloat(p) || 0);
    },
    agents() {
      return Array.isArray(this.salesAgents) ? this.salesAgents : this.loadedAgents;
    },
    selectedAgent() {
      const id = Number(this.salesAgentId);
      return id > 0 ? id : undefined;
    },
    agentOptions() {
      return (this.agents || []).map((a) => ({
        value: Number(a.id),
        label: a.code ? `${a.name} (${a.code})` : a.name,
      }));
    },
    priceDecimals() {
      return getPriceDecimals();
    },
  },
  mounted() {
    if (this.showSalesperson && this.salesAgents === null) this.loadAgents();
  },
  methods: {
    async loadAgents() {
      try {
        const { data } = await axios.get('sales_agents_list_for_select');
        this.loadedAgents = (data && Array.isArray(data.data)) ? data.data : [];
      } catch (e) {
        this.loadedAgents = [];
      }
    },
    onAgentChange(value) {
      this.$emit('update:salesAgentId', value === undefined || value === '' ? null : value);
    },
    filterAgent(input, option) {
      return String(option.label || '').toLowerCase().includes(String(input || '').toLowerCase());
    },
    money(value) {
      const formatted = (parseFloat(value) || 0).toLocaleString('en-US', {
        minimumFractionDigits: this.priceDecimals,
        maximumFractionDigits: this.priceDecimals,
      });
      return this.currency ? `${formatted} ${this.currency}` : formatted;
    },
    formatNumber(value) {
      return (parseFloat(value) || 0).toLocaleString('en-US', { maximumFractionDigits: 2 });
    },
    pct(value) {
      return (parseFloat(value) || 0).toLocaleString('en-US', { maximumFractionDigits: 2 });
    },
  },
};
</script>

<style scoped>
.pos-customer-strip {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  color: var(--pos-text, rgba(23, 23, 26, 0.9));
  margin: 2px 0 8px;
}
/* Walk-in customer with nothing to show: no empty row in the cart. */
.pos-customer-strip:empty { display: none; }
.pcs-chip {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 2px 8px;
  border: 1px solid var(--pos-border, #e2ded8);
  border-radius: 999px;
  background: var(--pos-surface, #fff);
  white-space: nowrap;
  line-height: 20px;
}
.pcs-label {
  color: var(--pos-text-2, rgba(23, 23, 26, 0.6));
}
.pcs-num {
  font-variant-numeric: tabular-nums;
  font-weight: 600;
}
.pcs-sep {
  color: var(--pos-text-2, rgba(23, 23, 26, 0.6));
}
.pcs-tier {
  background: var(--pos-primary-soft, #e9edeb);
  border-color: transparent;
  color: var(--pos-primary, #214d35);
}
.pcs-tier-name {
  font-weight: 600;
}
.pcs-tier-meta {
  opacity: 0.8;
}
.pcs-owes .pcs-num {
  color: var(--pos-danger, #d64545);
}
.pcs-ok .pcs-num {
  color: var(--pos-primary, #214d35);
}
.pcs-over {
  border-color: var(--pos-danger, #d64545);
  color: var(--pos-danger, #d64545);
}
.pcs-over .pcs-label {
  color: var(--pos-danger, #d64545);
}
.pcs-points {
  color: var(--pos-accent, #ae8d53);
  border-color: var(--pos-accent, #ae8d53);
}
.pcs-points .pcs-label {
  color: inherit;
}
.pcs-agent {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  margin-inline-start: auto;
}
.pcs-agent-icon {
  color: var(--pos-text-2, rgba(23, 23, 26, 0.6));
}
.pcs-agent-select {
  min-width: 150px;
}
.pcs-agent-select :deep(.ant-select-selector) {
  border-radius: var(--pos-radius, 10px) !important;
}
</style>
