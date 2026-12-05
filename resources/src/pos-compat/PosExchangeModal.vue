<template>
  <!-- Phase 4 – W2-A: POS exchange (استبدال).
       Step 1: find the original sale (reference / receipt barcode).
       Step 2: pick the pieces coming back + reason → server preview of their value.
       The cashier then adds the new items to the normal cart; the parent calls
       openSettle() when the difference is zero or owed to the customer
       (a positive difference goes through the normal payment modal). -->
  <div class="pos-exchange-modal">
    <b-modal ref="exchangeModal" hide-footer hide-header size="xl" id="pos_exchange_modal" centered scrollable body-class="p-0" @hidden="onHidden">
      <div style="display: flex; flex-direction: column; max-height: 82vh;">
        <div style="display: flex; align-items: center; justify-content: space-between; padding: 16px 20px; border-bottom: 1px solid var(--pos-border);">
          <div style="display: flex; align-items: center; gap: 10px;">
            <span style="width: 34px; height: 34px; border-radius: 9px; background: var(--pos-primary-soft); color: var(--pos-primary); display: inline-flex; align-items: center; justify-content: center;">
              <lucide-icon name="repeat" />
            </span>
            <h2 style="margin: 0; font-size: 16px; font-weight: 700; color: var(--pos-text);">
              {{ step === 3 ? $t('Exchange_settle_title') : $t('POS_Exchange') }}
            </h2>
          </div>
          <button type="button" @click="hide" style="width: 34px; height: 34px; border-radius: 10px; border: 1px solid var(--pos-border); background: var(--pos-surface); color: var(--pos-text-2); cursor: pointer;">×</button>
        </div>

        <div style="padding: 16px 20px; overflow-y: auto;">
          <!-- STEP 1: find the original sale -->
          <div v-if="step === 1">
            <div style="font-size: 12px; color: var(--pos-text-3); margin-bottom: 6px;">{{ $t('Exchange_search_hint') }}</div>
            <div style="display: flex; gap: 8px; margin-bottom: 14px;">
              <input v-model="search" ref="searchInput" type="text" @keyup.enter="searchSales" :placeholder="$t('Sale_Ref')"
                style="flex: 1; height: 44px; padding: 0 14px; border: 1px solid var(--pos-border); border-radius: 10px; background: var(--pos-surface); font-size: 13px; outline: none;" />
              <button type="button" @click="searchSales" :disabled="busy"
                style="height: 44px; padding: 0 20px; background: var(--pos-primary); color: #fff; border: 0; border-radius: 10px; font-size: 13px; font-weight: 600; cursor: pointer;">
                {{ busy ? $t('Loading') : $t('Search') }}
              </button>
            </div>
            <div v-if="searched && !sales.length" style="text-align: center; padding: 24px; color: var(--pos-text-3); font-size: 13px;">{{ $t('No_Sales_Found') }}</div>
            <div v-else-if="sales.length" style="border: 1px solid var(--pos-border); border-radius: 10px; overflow: hidden;">
              <div v-for="s in sales" :key="s.id" class="pos-exchange-sale-row" @click="selectSale(s)"
                style="display: flex; justify-content: space-between; gap: 12px; padding: 12px 14px; border-bottom: 1px solid #f0f0f4; cursor: pointer;">
                <div>
                  <div style="font-size: 13px; font-weight: 700; font-family: var(--pos-font-num); font-variant-numeric: tabular-nums;">{{ s.Ref }}</div>
                  <div style="font-size: 11px; color: var(--pos-text-3);">{{ s.date }} · {{ s.client_name }} · {{ s.warehouse_name }}</div>
                </div>
                <div style="font-size: 13px; font-weight: 700; font-family: var(--pos-font-num); font-variant-numeric: tabular-nums;">{{ money(s.GrandTotal) }}</div>
              </div>
            </div>
          </div>

          <!-- STEP 2: returned pieces + reason -->
          <div v-else-if="step === 2">
            <div style="display: flex; justify-content: space-between; margin-bottom: 10px;">
              <button type="button" @click="step = 1" style="background: transparent; border: 0; color: var(--pos-primary); font-weight: 600; cursor: pointer; padding: 0;">← {{ $t('Back') }}</button>
              <div style="font-size: 13px;">{{ $t('Sale_Ref') }}: <strong style="font-family: var(--pos-font-num); font-variant-numeric: tabular-nums;">{{ sale.Ref }}</strong> · {{ sale.client_name }}</div>
            </div>
            <div style="font-size: 12px; color: var(--pos-text-2); margin-bottom: 8px;">{{ $t('Exchange_pick_lines') }}</div>
            <table class="table" style="margin: 0; font-size: 13px; border: 1px solid var(--pos-border);">
              <thead style="background: var(--pos-bg);">
                <tr>
                  <th>{{ $t('ProductName') }}</th>
                  <th style="text-align: center;">{{ $t('Exchange_qty_left') }}</th>
                  <th style="text-align: center; width: 150px;">{{ $t('Qty_return') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="d in lines" :key="d.id">
                  <td>
                    <div style="font-weight: 600;">{{ d.name }}</div>
                    <div style="font-size: 11px; color: var(--pos-text-3); font-family: var(--pos-font-num); font-variant-numeric: tabular-nums;">{{ d.code }}</div>
                  </td>
                  <td style="text-align: center;">{{ d.sale_quantity }} {{ d.unitSale }}</td>
                  <td style="text-align: center;">
                    <div style="display: inline-flex; align-items: center; border: 1px solid var(--pos-border); border-radius: 6px; height: 32px;">
                      <button type="button" @click="step2Qty(d, -1)" style="width: 28px; height: 30px; background: transparent; border: 0; cursor: pointer;">−</button>
                      <input v-model.number="d.quantity" type="text" @change="step2Qty(d, 0)" style="width: 44px; border: 0; text-align: center; outline: none;" />
                      <button type="button" @click="step2Qty(d, 1)" style="width: 28px; height: 30px; background: transparent; border: 0; cursor: pointer;">+</button>
                    </div>
                  </td>
                </tr>
              </tbody>
            </table>
            <div style="margin-top: 14px;">
              <div style="font-size: 12px; font-weight: 600; margin-bottom: 4px;">{{ $t('Exchange_reason') }} *</div>
              <input v-model="reason" type="text" maxlength="500" :placeholder="$t('Exchange_reason_placeholder')"
                style="width: 100%; height: 38px; padding: 0 10px; border: 1px solid var(--pos-border); border-radius: 8px; font-size: 13px; outline: none;" />
            </div>
          </div>

          <!-- STEP 3: settle a zero / negative difference -->
          <div v-else-if="step === 3">
            <div style="background: var(--pos-bg); border-radius: 10px; padding: 12px 14px; font-size: 13px;">
              <div style="display: flex; justify-content: space-between;"><span>{{ $t('Exchange_returned_value') }}</span><strong>{{ money(settle.returnTotal) }}</strong></div>
              <div style="display: flex; justify-content: space-between;"><span>{{ $t('Exchange_new_items_value') }}</span><strong>{{ money(settle.saleTotal) }}</strong></div>
              <div style="display: flex; justify-content: space-between; border-top: 1px solid var(--pos-border); margin-top: 6px; padding-top: 6px; font-size: 15px;">
                <span>{{ settle.difference < 0 ? $t('Exchange_shop_refunds') : $t('Exchange_even') }}</span>
                <strong>{{ money(Math.abs(settle.difference)) }}</strong>
              </div>
            </div>
            <div v-if="settle.difference < 0" style="margin-top: 12px; display: flex; flex-direction: column; gap: 8px; font-size: 13px;">
              <label v-if="canRefundCash" style="display: flex; align-items: center; gap: 8px; cursor: pointer;">
                <input type="radio" value="cash" v-model="refundMode" />
                <span>{{ $t('Exchange_refund_cash') }}</span>
                <select v-if="refundMode === 'cash' && cashMethods.length > 1" v-model="refundMethodId" style="height: 30px; border: 1px solid var(--pos-border); border-radius: 6px;">
                  <option v-for="m in cashMethods" :key="m.id" :value="m.id">{{ m.name }}</option>
                </select>
              </label>
              <label v-if="canCredit" style="display: flex; align-items: center; gap: 8px; cursor: pointer;">
                <input type="radio" value="credit" v-model="refundMode" />
                <span>{{ $t('Exchange_refund_credit') }}</span>
              </label>
            </div>
          </div>
        </div>

        <div v-if="step >= 2" style="display: flex; justify-content: flex-end; gap: 10px; padding: 14px 20px; border-top: 1px solid var(--pos-border);">
          <button type="button" @click="hide" style="height: 48px; padding: 0 20px; background: var(--pos-surface); border: 1px solid var(--pos-border); border-radius: 12px; font-weight: 600; cursor: pointer;">{{ $t('Cancel') }}</button>
          <button v-if="step === 2" type="button" @click="startExchange" :disabled="busy"
            style="height: 48px; padding: 0 28px; background: var(--pos-primary); color: #fff; border: 0; border-radius: 12px; font-weight: 600; cursor: pointer;" :style="{ opacity: busy ? 0.6 : 1 }">
            {{ busy ? $t('pos.Processing') : $t('Exchange_continue') }}
          </button>
          <button v-else type="button" @click="confirmSettle" :disabled="busy"
            style="height: 48px; padding: 0 28px; background: var(--pos-primary); color: #fff; border: 0; border-radius: 12px; font-weight: 600; cursor: pointer;" :style="{ opacity: busy ? 0.6 : 1 }">
            {{ busy ? $t('pos.Processing') : $t('Exchange_confirm') }}
          </button>
        </div>
      </div>
    </b-modal>
    <discount-approval-modal ref="discountApproval" />
  </div>
</template>

<script>
import { useAuthStore } from "../stores/auth";
import axios from "./axios";
import { bvToast } from "./bv";
import { posCompatComponents } from "./components";
import { getPriceDecimals } from "./priceFormat";
import { serverMessage } from "./serverError";
import DiscountApprovalModal from "./DiscountApprovalModal.vue";

export default {
  name: "PosExchangeModal",
  components: { ...posCompatComponents, DiscountApprovalModal },
  props: {
    warehouseId: { type: [Number, String], default: "" },
    currency: { type: String, default: "" },
    paymentMethods: { type: Array, default: () => [] },
  },
  emits: ["start", "done"],
  data() {
    return {
      step: 1, search: "", searched: false, sales: [], busy: false,
      sale: {}, lines: [], reason: "",
      settle: { returnTotal: 0, saleTotal: 0, difference: 0, payload: null },
      refundMode: "", refundMethodId: null,
    };
  },
  computed: {
    priceDecimals() { return getPriceDecimals({ store: this.$store }); },
    cashMethods() {
      return (this.paymentMethods || []).filter((m) => m && (m.is_cash === true || m.is_cash === 1 || m.is_cash === "1"));
    },
    canRefundCash() { return useAuthStore().can("payment_returns_add") && this.cashMethods.length > 0; },
    canCredit() { return useAuthStore().can("exchange_credit"); },
  },
  methods: {
    money(v) {
      const n = parseFloat(v) || 0;
      return (this.currency ? this.currency + " " : "") + n.toFixed(this.priceDecimals);
    },
    toast(variant, msg) { bvToast.toast(msg, { title: variant === "danger" ? this.$t("Failed") : this.$t("Warning"), variant }); },
    hide() { this.$refs.exchangeModal.hide(); },
    onHidden() { this.busy = false; },

    open() {
      Object.assign(this, { step: 1, search: "", searched: false, sales: [], sale: {}, lines: [], reason: "", busy: false });
      this.$refs.exchangeModal.show();
      this.$nextTick(() => this.$refs.searchInput && this.$refs.searchInput.focus());
    },

    searchSales() {
      this.busy = true;
      axios.get("returns/sale/pos_search_sales", { params: { limit: 10, search: this.search } })
        .then((r) => {
          this.sales = r.data.sales || [];
          this.searched = true;
          // Scanned receipt barcode = exact reference: open it directly.
          const exact = this.sales.find((s) => String(s.Ref).toLowerCase() === String(this.search).trim().toLowerCase());
          if (exact && this.sales.length === 1) this.selectSale(exact);
        })
        .catch((e) => this.toast("danger", serverMessage(e, this.$t("InvalidData"))))
        .finally(() => { this.busy = false; });
    },

    selectSale(s) {
      this.busy = true;
      axios.get(`returns/sale/create_sell_return/${s.id}`)
        .then((r) => {
          this.sale = { ...s };
          this.lines = (r.data.details || []).map((d) => ({ ...d, quantity: 0 }));
          this.step = 2;
        })
        .catch((e) => this.toast("danger", serverMessage(e, this.$t("InvalidData"))))
        .finally(() => { this.busy = false; });
    },

    step2Qty(d, delta) {
      let q = (parseFloat(d.quantity) || 0) + delta;
      if (q < 0) q = 0;
      if (q > Number(d.sale_quantity)) {
        q = Number(d.sale_quantity);
        this.toast("warning", this.$t("qty_return_is_greater_than_qty_sold"));
      }
      d.quantity = q;
    },

    // Server value of the pieces coming back, then hand over to the cart.
    async startExchange() {
      const returned = this.lines.filter((d) => Number(d.quantity) > 0).map((d) => ({ sale_detail_id: d.id, quantity: Number(d.quantity) }));
      if (!returned.length) return this.toast("warning", this.$t("Exchange_need_lines"));
      if (!this.reason.trim()) return this.toast("warning", this.$t("Exchange_need_reason"));
      this.busy = true;
      try {
        const r = await axios.post("pos/exchange/preview", { original_sale_id: this.sale.id, warehouse_id: this.warehouseId, returned });
        const names = this.lines.filter((d) => Number(d.quantity) > 0).map((d) => ({ name: d.name, quantity: Number(d.quantity) }));
        this.$emit("start", {
          request_uuid: (window.crypto && window.crypto.randomUUID) ? window.crypto.randomUUID() : `ex-${Date.now()}-${Math.random().toString(16).slice(2)}`,
          original_sale_id: this.sale.id, sale_ref: this.sale.Ref,
          client_id: r.data.client_id, client_name: this.sale.client_name,
          returned, returned_names: names, return_total: Number(r.data.return_total) || 0,
          reason: this.reason.trim(),
        });
        this.hide();
      } catch (e) {
        this.toast("danger", serverMessage(e, this.$t("InvalidData")));
      } finally {
        this.busy = false;
      }
    },

    /** Called by the POS when the difference is zero or owed to the customer. */
    openSettle({ returnTotal, saleTotal, difference, payload }) {
      this.settle = { returnTotal, saleTotal, difference, payload };
      this.refundMode = difference < 0 ? (this.canRefundCash ? "cash" : (this.canCredit ? "credit" : "")) : "";
      this.refundMethodId = this.cashMethods.length ? this.cashMethods[0].id : null;
      this.step = 3;
      this.busy = false;
      this.$refs.exchangeModal.show();
    },

    async confirmSettle() {
      const body = { ...this.settle.payload, payments: [] };
      if (this.settle.difference < 0) {
        if (!this.refundMode) return this.toast("warning", this.$t("Exchange_refund_mode_needed"));
        body.refund_mode = this.refundMode;
        if (this.refundMode === "cash") body.refund_payment_method_id = this.refundMethodId;
      }
      this.busy = true;
      try {
        // A discount on the new pieces above the role limit: a manager
        // approves with their PIN, then the same exchange is sent again.
        for (;;) {
          try {
            const r = await axios.post("pos/exchange", body);
            this.$emit("done", { response: r.data, payload: body });
            this.hide();
            return;
          } catch (e) {
            const data = e && e.response && e.response.data;
            const need = data && data.approval_required;
            if (!need) throw e;
            const token = await this.$refs.discountApproval.request({
              linePct: need.line_pct, invoicePct: need.invoice_pct,
              warehouseId: this.settle.payload && this.settle.payload.warehouse_id, message: data.message,
            });
            if (!token) return;
            body.discount_approval_token = token;
          }
        }
      } catch (e) {
        this.toast("danger", serverMessage(e, this.$t("InvalidData")));
      } finally {
        this.busy = false;
      }
    },
  },
};
</script>

<style scoped>
.pos-exchange-sale-row:hover { background: var(--pos-primary-soft); }
.pos-exchange-modal table.table th, .pos-exchange-modal table.table td { vertical-align: middle; padding: 10px 12px; }
</style>
