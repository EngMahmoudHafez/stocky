<template>
  <a-drawer
    :open="open"
    :placement="rtl ? 'left' : 'right'"
    :width="420"
    :title="tr('Shift_Title', 'Shift')"
    :get-container="getContainer"
    class="pos-shift-drawer"
    @close="close"
  >
    <template #extra>
      <a-button size="small" :loading="loading" @click="load">{{ tr('Shift_Reload', 'Refresh') }}</a-button>
    </template>

    <div class="psd" :dir="rtl ? 'rtl' : 'ltr'">
      <div v-if="error" class="psd-error" role="alert">{{ error }}</div>

      <a-spin :spinning="loading">
        <!-- No open shift (and nothing just closed to print). -->
        <div v-if="!report && !loading" class="psd-empty">
          <p>{{ tr('Shift_No_Open', 'No open shift.') }}</p>
          <p class="psd-muted">{{ tr('Shift_Open_Hint', 'Open a shift from the cashier shifts screen.') }}</p>
          <a-button type="primary" @click="goTreasury">{{ tr('Shift_Go_Treasury', 'Cashier shifts screen') }}</a-button>
        </div>

        <template v-if="report">
          <header class="psd-head">
            <div>
              <div class="psd-title">#{{ report.register.id }} · {{ report.register.warehouse.name }}</div>
              <div class="psd-muted">{{ report.register.cashier.name }} · {{ report.register.opened_at }}</div>
            </div>
            <span class="psd-pill" :class="isOpen ? 'is-open' : 'is-closed'">
              {{ isOpen ? tr('Shift_Open', 'Open') : tr('Shift_Closed', 'Closed') }}
            </span>
          </header>

          <dl class="psd-lines">
            <div><dt>{{ tr('Shift_Opening', 'Opening float') }}</dt><dd>{{ money(cash.opening) }}</dd></div>
            <div v-if="cash.opening_count_gap"><dt>{{ tr('Shift_Opening_Gap', 'Opening count difference') }}</dt><dd>{{ signed(cash.opening_count_gap) }}</dd></div>
            <div><dt>{{ tr('Shift_Cash_Sales', 'Cash sales') }}</dt><dd>+{{ money(cash.cash_sales) }}</dd></div>
            <div><dt>{{ tr('Shift_Cash_Refunds', 'Cash refunds') }}</dt><dd>−{{ money(cash.cash_refunds) }}</dd></div>
            <div><dt>{{ tr('Shift_Paid_In', 'Paid in') }}</dt><dd>+{{ money(cash.paid_in) }}</dd></div>
            <div><dt>{{ tr('Shift_Paid_Out', 'Paid out') }}</dt><dd>−{{ money(cash.paid_out) }}</dd></div>
            <div><dt>{{ tr('Shift_Handovers', 'Handed to treasury') }}</dt><dd>−{{ money(cash.handovers) }}</dd></div>
            <div v-if="cash.other_in || cash.other_out"><dt>{{ tr('Shift_Other', 'Older entries') }}</dt><dd>{{ signed(cash.other_in - cash.other_out) }}</dd></div>
            <div class="psd-total"><dt>{{ tr('Shift_Expected', 'Expected in drawer') }}</dt><dd>{{ money(cash.expected) }}</dd></div>
            <template v-if="!isOpen">
              <div><dt>{{ tr('Shift_Counted', 'Counted cash') }}</dt><dd>{{ money(cash.counted) }}</dd></div>
              <div class="psd-total"><dt>{{ tr('Shift_Difference', 'Difference') }}</dt><dd :class="{ 'psd-neg': cash.difference < 0 }">{{ signed(cash.difference) }}</dd></div>
            </template>
          </dl>

          <div class="psd-stats">
            <div><span>{{ tr('Shift_Sales', 'Sales') }}</span><strong>{{ report.sales.count }}</strong><small>{{ money(report.sales.total) }}</small></div>
            <div><span>{{ tr('Shift_Returns', 'Returns') }}</span><strong>{{ report.returns.count }}</strong><small>{{ money(report.returns.total) }}</small></div>
          </div>
          <dl v-if="report.sales.by_method.length" class="psd-lines psd-methods">
            <div v-for="row in report.sales.by_method" :key="`${row.payment_method_id}-${row.is_cash}`">
              <dt>{{ methodName(row, tr) }} ({{ row.count }})</dt><dd>{{ money(row.total) }}</dd>
            </div>
          </dl>

          <div class="psd-actions">
            <template v-if="isOpen">
              <a-button :disabled="busy" @click="startMove('in')">{{ tr('Shift_Paid_In', 'Paid in') }}</a-button>
              <a-button :disabled="busy" @click="startMove('out')">{{ tr('Shift_Paid_Out', 'Paid out') }}</a-button>
              <a-button :disabled="busy" @click="print">{{ tr('Shift_Print_X', 'Print X report') }}</a-button>
              <a-button danger :disabled="busy" @click="startClose">{{ tr('Shift_Close', 'Close shift') }}</a-button>
            </template>
            <a-button v-else type="primary" @click="print">{{ tr('Shift_Print_Z', 'Print Z report') }}</a-button>
          </div>

          <!-- Paid-in / paid-out form -->
          <form v-if="moveForm" class="psd-form" @submit.prevent="submitMove">
            <div class="psd-form-title">{{ moveForm.type === 'in' ? tr('Shift_Paid_In', 'Paid in') : tr('Shift_Paid_Out', 'Paid out') }}</div>
            <label>{{ tr('Shift_Amount', 'Amount') }}
              <a-input-number v-model:value="moveForm.amount" :min="0.01" :max="moveForm.type === 'out' ? available : undefined" :precision="2" class="psd-input" />
            </label>
            <small v-if="moveForm.type === 'out'" class="psd-muted">{{ tr('Shift_Available', 'Available to pay out') }}: {{ money(available) }}</small>
            <label>{{ tr('Shift_Reason', 'Reason') }}
              <a-input v-model:value="moveForm.reason" :maxlength="191" :placeholder="tr('Shift_Reason_Placeholder', 'e.g. change, transport, tea')" />
            </label>
            <label>{{ tr('Shift_Note', 'Note') }}
              <a-textarea v-model:value="moveForm.note" :maxlength="1000" :auto-size="{ minRows: 1, maxRows: 3 }" />
            </label>
            <div class="psd-form-actions">
              <a-button @click="moveForm = null">{{ tr('Shift_Cancel', 'Cancel') }}</a-button>
              <a-button type="primary" html-type="submit" :loading="busy" :disabled="!moveForm.amount || !moveForm.reason.trim()">{{ tr('Shift_Save', 'Save') }}</a-button>
            </div>
          </form>

          <!-- Close shift (same endpoint as the cashier shifts screen) -->
          <form v-if="closeForm" class="psd-form" @submit.prevent="submitClose">
            <div class="psd-form-title">{{ tr('Shift_Close', 'Close shift') }}</div>
            <label>{{ tr('Shift_Counted', 'Counted cash') }}
              <a-input-number v-model:value="closeForm.counted_cash" :min="0" :precision="2" class="psd-input" />
            </label>
            <div v-if="closeForm.counted_cash !== null" class="psd-row">
              <span>{{ tr('Shift_Difference', 'Difference') }}</span>
              <strong :class="{ 'psd-neg': closeForm.counted_cash - cash.expected < 0 }">{{ signed(closeForm.counted_cash - cash.expected) }}</strong>
            </div>
            <label>{{ tr('Shift_Note', 'Note') }}
              <a-textarea v-model:value="closeForm.notes" :maxlength="1000" :auto-size="{ minRows: 1, maxRows: 3 }" />
            </label>
            <div class="psd-form-actions">
              <a-button @click="closeForm = null">{{ tr('Shift_Cancel', 'Cancel') }}</a-button>
              <a-button danger html-type="submit" :loading="busy" :disabled="closeForm.counted_cash === null">{{ tr('Shift_Close', 'Close shift') }}</a-button>
            </div>
          </form>

          <section v-if="report.movements.length" class="psd-list">
            <div class="psd-form-title">{{ tr('Shift_Movements', 'Drawer movements') }}</div>
            <div v-for="row in [...report.movements].reverse()" :key="row.id" class="psd-row">
              <span>{{ movementReason(row, tr) }}<small v-if="row.note" class="psd-muted"> · {{ row.note }}</small></span>
              <strong :class="{ 'psd-neg': row.type === 'out' }">{{ row.type === 'in' ? '+' : '−' }}{{ money(row.amount) }}</strong>
            </div>
          </section>
        </template>
      </a-spin>
    </div>
  </a-drawer>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRouter } from 'vue-router';
import { message } from 'ant-design-vue';
import axios from '../../../pos-compat/axios';
import { serverMessage } from '../../../pos-compat/serverError';
import { useFormat } from '../../../composables/useFormat';
import { isRtlLocale } from '../../../i18n';
import { buildShiftReportHtml, methodName, movementReason, printHtml } from './shiftReportPrint';

const props = defineProps({
  open: { type: Boolean, default: false },
  userId: { type: [Number, String], default: null },
  warehouseId: { type: [Number, String], default: null },
  /** Optional mount node (e.g. the POS root, to inherit its --pos-* variables). Default: body. */
  getContainer: { type: [Function, String, Boolean], default: undefined },
});
const emit = defineEmits(['update:open', 'changed']);

const { t, locale } = useI18n();
const router = useRouter();
const { money } = useFormat();
const tr = (key, fallback) => {
  const value = t(key);
  return value && value !== key ? value : fallback;
};
const rtl = computed(() => isRtlLocale(locale.value));

const report = ref(null);
const loading = ref(false);
const busy = ref(false);
const error = ref('');
const moveForm = ref(null);
const closeForm = ref(null);
// Kept after closing so the cashier can still print the Z report.
const lastClosedId = ref(null);

const cash = computed(() => report.value?.cash || {});
const isOpen = computed(() => report.value?.register.status === 'open');
const available = computed(() => Math.max(0, Math.min(cash.value.expected || 0, cash.value.account_balance ?? Infinity)));
const signed = value => (value > 0 ? '+' : value < 0 ? '−' : '') + money(Math.abs(value || 0));
const uuid = () => (globalThis.crypto?.randomUUID ? crypto.randomUUID()
  : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, c => { const r = Math.random() * 16 | 0; return (c === 'x' ? r : (r & 0x3 | 0x8)).toString(16); }));

async function fetchReport(id) {
  const { data } = await axios.get(`cash-registers/${id}/report`);
  report.value = data.report;
}

async function load() {
  if (!props.userId) return;
  loading.value = true;
  error.value = '';
  try {
    const params = props.warehouseId ? { warehouse_id: props.warehouseId } : {};
    const { data } = await axios.get(`cash-registers/current/${props.userId}`, { params });
    const id = data.register?.id || lastClosedId.value;
    if (id) await fetchReport(id);
    else report.value = null;
  } catch (e) {
    error.value = serverMessage(e, tr('Shift_Failed', 'Something went wrong. Check and retry.'));
  } finally {
    loading.value = false;
  }
}

watch(() => props.open, value => {
  if (value) {
    moveForm.value = null;
    closeForm.value = null;
    load();
  }
}, { immediate: true });
watch(() => [props.userId, props.warehouseId], () => { lastClosedId.value = null; if (props.open) load(); });

function close() {
  emit('update:open', false);
}

function goTreasury() {
  close();
  router.push('/cashier-treasury');
}

function startMove(type) {
  closeForm.value = null;
  moveForm.value = { type, amount: null, reason: '', note: '', request_uuid: uuid() };
}

function startClose() {
  moveForm.value = null;
  closeForm.value = { counted_cash: null, notes: '' };
}

async function submitMove() {
  if (busy.value || !moveForm.value) return;
  busy.value = true;
  error.value = '';
  try {
    await axios.post('cash-registers/movements', { register_id: report.value.register.id, ...moveForm.value, reason: moveForm.value.reason.trim() });
    moveForm.value = null;
    message.success(tr('Shift_Saved', 'Saved'));
    await fetchReport(report.value.register.id);
    emit('changed');
  } catch (e) {
    error.value = serverMessage(e, tr('Shift_Failed', 'Something went wrong. Check and retry.'));
  } finally {
    busy.value = false;
  }
}

async function submitClose() {
  if (busy.value || !closeForm.value) return;
  busy.value = true;
  error.value = '';
  const id = report.value.register.id;
  try {
    await axios.post('cash-registers/close-shift', { register_id: id, ...closeForm.value });
    closeForm.value = null;
    lastClosedId.value = id;
    message.success(tr('Shift_Saved', 'Saved'));
    await fetchReport(id);
    emit('changed');
  } catch (e) {
    error.value = serverMessage(e, tr('Shift_Failed', 'Something went wrong. Check and retry.'));
  } finally {
    busy.value = false;
  }
}

function print() {
  if (!report.value) return;
  printHtml(buildShiftReportHtml(report.value, { tr, money, rtl: rtl.value }));
}
</script>

<style scoped>
.psd {
  color: var(--pos-text, rgba(23, 23, 26, .9));
  font-variant-numeric: tabular-nums;
  display: grid;
  gap: 14px;
}
.psd-muted { color: var(--pos-text-2, rgba(23, 23, 26, .6)); font-size: 12px; }
.psd-error {
  padding: 8px 12px;
  border-radius: var(--pos-radius, 10px);
  background: #fdecec;
  color: #a8071a;
  font-size: 13px;
}
.psd-empty { text-align: center; padding: 24px 8px; }
.psd-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; margin-bottom: 12px; }
.psd-title { font-weight: 700; font-size: 15px; }
.psd-pill {
  display: inline-flex; align-items: center; padding: 3px 10px; border-radius: 99px;
  font-size: 12px; font-weight: 600; white-space: nowrap;
}
.psd-pill.is-open { background: var(--pos-primary-soft, #e9edeb); color: var(--pos-primary, #214d35); }
.psd-pill.is-closed { background: #f3eee5; color: var(--pos-accent, #ae8d53); }
.psd-lines {
  margin: 0 0 12px;
  padding: 10px 12px;
  border: 1px solid var(--pos-border, #e2ded8);
  border-radius: var(--pos-radius, 10px);
  background: var(--pos-surface, #fff);
}
.psd-lines > div, .psd-row { display: flex; justify-content: space-between; gap: 12px; padding: 3px 0; }
.psd-lines dt { color: var(--pos-text-2, rgba(23, 23, 26, .6)); font-weight: 400; }
.psd-lines dd { margin: 0; font-weight: 600; white-space: nowrap; direction: ltr; unicode-bidi: isolate; }
.psd-row strong { white-space: nowrap; direction: ltr; unicode-bidi: isolate; }
.psd-total { border-top: 1px dashed var(--pos-border, #e2ded8); margin-top: 4px; padding-top: 6px !important; }
.psd-total dt, .psd-total dd { color: var(--pos-text, rgba(23, 23, 26, .9)); font-weight: 700; }
.psd-neg { color: #a8071a; }
.psd-stats { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 12px; }
.psd-stats > div {
  display: grid; gap: 2px; padding: 10px 12px;
  border: 1px solid var(--pos-border, #e2ded8); border-radius: var(--pos-radius, 10px);
  background: var(--pos-surface, #fff);
}
.psd-stats span, .psd-stats small { color: var(--pos-text-2, rgba(23, 23, 26, .6)); font-size: 12px; }
.psd-stats strong { font-size: 20px; color: var(--pos-primary, #214d35); }
.psd-methods { font-size: 13px; }
.psd-actions { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-bottom: 12px; }
.psd-actions > :only-child { grid-column: 1 / -1; }
.psd-form, .psd-list {
  display: grid; gap: 8px; padding: 12px; margin-bottom: 12px;
  border: 1px solid var(--pos-border, #e2ded8); border-radius: var(--pos-radius, 10px);
  background: var(--pos-primary-soft, #e9edeb);
}
.psd-list { background: var(--pos-surface, #fff); font-size: 13px; }
.psd-form label { display: grid; gap: 4px; font-size: 13px; }
.psd-form-title { font-weight: 700; }
.psd-input { width: 100%; }
.psd-form-actions { display: flex; justify-content: flex-end; gap: 8px; }
</style>
