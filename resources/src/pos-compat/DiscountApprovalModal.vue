<template>
  <!-- Phase 4 – W2-A: a manager approves a discount above the cashier's role
       limit by picking their name and typing their PIN on this screen.
       Used by the POS (payment + exchange) and the sale form:
         const token = await this.$refs.approval.request({ linePct, invoicePct, warehouseId, message });
       resolves with a single-use token, or null when cancelled. -->
  <a-modal
    :open="open"
    :title="$t('Discount_approval_title')"
    :confirm-loading="busy"
    :ok-text="$t('Discount_approval_approve')"
    :cancel-text="$t('Cancel')"
    :mask-closable="false"
    :z-index="2000"
    width="420px"
    @ok="submit"
    @cancel="cancel"
  >
    <a-alert type="warning" show-icon style="margin-bottom: 14px" :message="message || $t('Discount_approval_needed')">
      <template #description>
        <span v-if="linePct > 0">{{ $t('Discount_approval_line') }}: <b>{{ fmt(linePct) }}%</b></span>
        <span v-if="linePct > 0 && invoicePct > 0"> · </span>
        <span v-if="invoicePct > 0">{{ $t('Discount_approval_invoice') }}: <b>{{ fmt(invoicePct) }}%</b></span>
      </template>
    </a-alert>

    <a-spin :spinning="loading">
      <a-empty v-if="!loading && !approvers.length" :description="$t('Discount_approval_no_approvers')" />
      <a-form v-else layout="vertical" @submit.prevent="submit">
        <a-form-item :label="$t('Discount_approval_manager')" required>
          <a-select
            v-model:value="approverId"
            :options="approvers.map(a => ({ value: a.id, label: a.name }))"
            :placeholder="$t('Discount_approval_manager')"
            show-search
            option-filter-prop="label"
          />
        </a-form-item>
        <a-form-item :label="$t('Discount_approval_pin')" required>
          <a-input-password
            ref="pinInput"
            v-model:value="pin"
            inputmode="numeric"
            autocomplete="off"
            :maxlength="6"
            @press-enter="submit"
          />
        </a-form-item>
        <a-alert v-if="error" type="error" :message="error" show-icon />
      </a-form>
    </a-spin>
  </a-modal>
</template>

<script>
import http from '../lib/http';
import { apiError } from '../lib/apiError';

export default {
  name: 'DiscountApprovalModal',
  data() {
    return {
      open: false,
      busy: false,
      loading: false,
      approvers: [],
      approverId: undefined,
      pin: '',
      error: '',
      linePct: 0,
      invoicePct: 0,
      warehouseId: null,
      message: '',
      resolver: null,
    };
  },
  methods: {
    fmt(n) {
      return Number(n || 0).toLocaleString(undefined, { maximumFractionDigits: 2 });
    },
    /** Opens the modal; resolves with the approval token or null. */
    request({ linePct = 0, invoicePct = 0, warehouseId = null, message = '' } = {}) {
      if (this.resolver) this.resolver(null);
      this.linePct = Number(linePct) || 0;
      this.invoicePct = Number(invoicePct) || 0;
      this.warehouseId = warehouseId || null;
      this.message = message || '';
      this.pin = '';
      this.error = '';
      this.open = true;
      this.loadApprovers();
      return new Promise(resolve => { this.resolver = resolve; });
    },
    async loadApprovers() {
      this.loading = true;
      try {
        const data = await http.get('discount-approvals/context', this.warehouseId ? { warehouse_id: this.warehouseId } : {});
        this.approvers = data?.approvers || [];
        if (!this.approvers.some(a => a.id === this.approverId)) {
          this.approverId = this.approvers.length === 1 ? this.approvers[0].id : undefined;
        }
      } catch (e) {
        this.approvers = [];
        this.error = apiError(e);
      } finally {
        this.loading = false;
        this.$nextTick(() => this.$refs.pinInput?.focus?.());
      }
    },
    async submit() {
      if (this.busy) return;
      if (!this.approverId || !this.pin) {
        this.error = this.$t('Discount_approval_fill');
        return;
      }
      this.busy = true;
      this.error = '';
      try {
        const data = await http.post('discount-approvals', {
          approver_id: this.approverId,
          pin: this.pin,
          line_pct: this.linePct,
          invoice_pct: this.invoicePct,
          warehouse_id: this.warehouseId,
        });
        this.finish(data?.token || null);
      } catch (e) {
        this.pin = '';
        this.error = apiError(e);
      } finally {
        this.busy = false;
      }
    },
    cancel() {
      this.finish(null);
    },
    finish(token) {
      this.open = false;
      const resolve = this.resolver;
      this.resolver = null;
      if (resolve) resolve(token);
    },
  },
};
</script>
