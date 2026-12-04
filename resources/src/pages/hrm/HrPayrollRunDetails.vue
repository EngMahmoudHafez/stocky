<template>
  <div class="page">
    <PageHeader :title="run ? `${$t('Payroll_Run')} ${run.Ref}` : $t('Payroll_Run')" :breadcrumb="[$t('hrm'), $t('Payroll_Runs')]">
      <template #actions>
        <a-space v-if="run" wrap>
          <template v-if="run.status === 'draft'">
            <a-button :loading="busy === 'recalc'" @click="act('recalculate', 'recalc')">
              <template #icon><ReloadOutlined /></template>{{ $t('Recalculate') }}
            </a-button>
            <a-button type="primary" :loading="busy === 'approve'" @click="confirmAct('approve', 'Approve_Run_Confirm')">{{ $t('Approve') }}</a-button>
            <a-button danger @click="remove">{{ $t('Del') }}</a-button>
          </template>
          <template v-else-if="run.status === 'approved'">
            <a-button :loading="busy === 'unapprove'" @click="act('unapprove', 'unapprove')">{{ $t('Back_To_Draft') }}</a-button>
            <a-button type="primary" @click="openPay">{{ $t('Pay_Salaries') }}</a-button>
          </template>
        </a-space>
      </template>
    </PageHeader>

    <a-spin :spinning="loading">
      <template v-if="run">
        <a-row :gutter="16" style="margin-bottom: 12px">
          <a-col :xs="12" :md="6"><a-card size="small"><a-statistic :title="$t('Payroll_Month')" :value="String(run.month).slice(0, 7)" /></a-card></a-col>
          <a-col :xs="12" :md="6"><a-card size="small"><a-statistic :title="$t('Status')" :value="$t('Run_Status_' + run.status)" /></a-card></a-col>
          <a-col :xs="12" :md="6"><a-card size="small"><a-statistic :title="$t('Net_Pay_Total')" :value="money(run.total_net)" /></a-card></a-col>
          <a-col :xs="12" :md="6"><a-card size="small"><a-statistic :title="$t('Salary_Expense_Total')" :value="money(run.total_earned)" /></a-card></a-col>
        </a-row>
        <a-alert v-if="!settings.absence_deduction" type="warning" show-icon :message="$t('Absence_Deduction_Off_Note')" style="margin-bottom: 12px" />

        <a-card size="small" :body-style="{ padding: 0 }">
          <a-table :data-source="lines" :columns="columns" row-key="id" size="small" :pagination="false" :scroll="{ x: 1300 }">
            <template #bodyCell="{ column, record }">
              <template v-if="column.key === 'days'">
                <a-tooltip :title="$t('Days_Breakdown', { w: record.working_days, p: record.present_days, l: record.leave_days, h: record.holiday_days, a: record.absent_days, n: record.not_employed_days })">
                  {{ record.present_days + record.leave_days + record.holiday_days }}/{{ record.working_days }}
                  <span v-if="record.absent_days" style="color: #cf1322"> · {{ $t('Absent_Short', { n: record.absent_days }) }}</span>
                </a-tooltip>
              </template>
              <template v-else-if="column.key === 'deductions_total'">
                <a-tooltip :title="deductionTip(record)">{{ money(totalDeductions(record)) }}</a-tooltip>
              </template>
              <template v-else-if="column.key === 'manual_adjustment'">
                <a-input-number v-if="editable" :value="record.manual_adjustment" size="small" style="width: 100px" @change="v => (record._manual = v)" @blur="saveLine(record, { manual_adjustment: record._manual ?? record.manual_adjustment })" />
                <span v-else>{{ money(record.manual_adjustment) }}</span>
              </template>
              <template v-else-if="column.key === 'advance_deduction'">
                <a-input-number v-if="editable && (record.advance_due > 0 || record.advance_override !== null)" :value="record.advance_deduction" :min="0" size="small" style="width: 100px" @change="v => (record._adv = v)" @blur="saveLine(record, { advance_deduction: record._adv ?? record.advance_deduction })" />
                <span v-else>{{ money(record.advance_deduction) }}</span>
              </template>
              <template v-else-if="column.key === 'note'">
                <a-input v-if="editable" :value="record.note" size="small" :placeholder="$t('Note')" @change="e => (record._note = e.target.value)" @blur="record._note !== undefined && saveLine(record, { note: record._note })" />
                <span v-else>{{ record.note }}</span>
              </template>
              <template v-else-if="['base_salary', 'bonuses', 'target_bonus', 'net_pay'].includes(column.key)">
                <strong v-if="column.key === 'net_pay'">{{ money(record.net_pay) }}</strong>
                <span v-else>{{ money(record[column.key]) }}</span>
              </template>
              <template v-else-if="column.key === 'actions'">
                <a-button type="link" size="small" @click="$router.push(`/hrm/payslips/${record.id}`)">{{ $t('Payslip') }}</a-button>
              </template>
            </template>
          </a-table>
        </a-card>
      </template>
    </a-spin>

    <a-modal v-model:open="payOpen" :title="$t('Pay_Salaries')" :confirm-loading="busy === 'pay'" :ok-text="$t('Pay_Salaries')" @ok="pay">
      <a-form layout="vertical">
        <a-alert type="info" show-icon :message="$t('Pay_Salaries_Note', { amount: money(run?.total_net) })" style="margin-bottom: 12px" />
        <a-form-item :label="$t('date')"><a-date-picker v-model:value="payForm.date" value-format="YYYY-MM-DD" style="width: 100%" /></a-form-item>
        <a-form-item :label="$t('Paid_From_Account')" :extra="$t('Advance_Account_Hint')">
          <a-select v-model:value="payForm.account_id" allow-clear show-search option-filter-prop="label" :options="accountOptions" />
        </a-form-item>
        <a-form-item :label="$t('Paymentchoice')" required>
          <a-select v-model:value="payForm.payment_method_id" :options="methodOptions" />
        </a-form-item>
      </a-form>
    </a-modal>
  </div>
</template>

<script setup>
/**
 * Phase 4 – W2-B. GET hr/payroll-runs/{id} → {run, lines, settings,
 * accounts, payment_methods, default_account_id}. Draft: PUT
 * hr/payroll-lines/{id} {manual_adjustment | advance_deduction | note},
 * POST …/recalculate, …/approve, DELETE. Approved: …/unapprove, …/pay
 * {date, account_id, payment_method_id}.
 */
import { ref, computed, onMounted, createVNode } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { message, Modal } from 'ant-design-vue';
import { useI18n } from 'vue-i18n';
import { ReloadOutlined, ExclamationCircleOutlined } from '@ant-design/icons-vue';
import PageHeader from '../../components/PageHeader.vue';
import { useFormat } from '../../composables/useFormat';
import http from '../../lib/http';
import { apiError } from '../../lib/apiError';

const { t } = useI18n();
const { money } = useFormat();
const route = useRoute();
const router = useRouter();
const id = route.params.id;

const loading = ref(true);
const busy = ref('');
const run = ref(null);
const lines = ref([]);
const settings = ref({});
const payload = ref({});
const payOpen = ref(false);
const payForm = ref({});

const editable = computed(() => run.value?.status === 'draft');
const accountOptions = computed(() => (payload.value.accounts || []).map(a => ({ value: a.id, label: `${a.account_name} (${money(a.balance)})` })));
const methodOptions = computed(() => (payload.value.payment_methods || []).map(m => ({ value: m.id, label: m.name })));

const columns = computed(() => [
  { title: t('Employee'), dataIndex: 'employee_name', key: 'employee_name', fixed: 'left', width: 150 },
  { title: t('Basic_salary'), dataIndex: 'base_salary', key: 'base_salary', align: 'right' },
  { title: t('Days'), key: 'days' },
  { title: t('Bonus'), dataIndex: 'bonuses', key: 'bonuses', align: 'right' },
  { title: t('Target_Bonus'), dataIndex: 'target_bonus', key: 'target_bonus', align: 'right' },
  { title: t('Deductions_Total'), key: 'deductions_total', align: 'right' },
  { title: t('Manual_Adjustment'), key: 'manual_adjustment' },
  { title: t('Advance_Installment'), key: 'advance_deduction' },
  { title: t('Net_Pay'), dataIndex: 'net_pay', key: 'net_pay', align: 'right' },
  { title: t('Note'), key: 'note', width: 180 },
  { title: t('Action'), key: 'actions', width: 90 },
]);

const totalDeductions = r => Number(r.absence_deduction) + Number(r.not_employed_deduction) + Number(r.late_deduction) + Number(r.deductions);
const deductionTip = r => t('Deductions_Breakdown', {
  absence: money(r.absence_deduction), unemployed: money(r.not_employed_deduction),
  late: money(r.late_deduction), other: money(r.deductions),
});

async function load() {
  loading.value = true;
  try {
    const data = await http.get(`hr/payroll-runs/${id}`);
    payload.value = data;
    run.value = data.run;
    lines.value = data.lines || [];
    settings.value = data.settings || {};
  } catch (e) {
    message.error(apiError(e));
  } finally {
    loading.value = false;
  }
}

async function saveLine(record, edits) {
  try {
    const data = await http.put(`hr/payroll-lines/${record.id}`, edits);
    Object.assign(record, data.line, { _manual: undefined, _adv: undefined, _note: undefined });
    const fresh = await http.get(`hr/payroll-runs/${id}`);
    run.value = fresh.run;
  } catch (e) {
    message.error(apiError(e));
    load();
  }
}

async function act(action, key) {
  busy.value = key;
  try {
    await http.post(`hr/payroll-runs/${id}/${action}`);
    message.success(t('Successfully_Updated'));
    await load();
  } catch (e) {
    message.error(apiError(e));
  } finally {
    busy.value = '';
  }
}

function confirmAct(action, textKey) {
  Modal.confirm({
    title: t('Approve'),
    icon: createVNode(ExclamationCircleOutlined),
    content: t(textKey),
    onOk: () => act(action, action),
  });
}

function remove() {
  Modal.confirm({
    title: t('Delete_Title'),
    icon: createVNode(ExclamationCircleOutlined),
    okType: 'danger',
    async onOk() {
      try {
        await http.delete(`hr/payroll-runs/${id}`);
        router.push('/hrm/payroll-runs');
      } catch (e) {
        message.error(apiError(e));
      }
    },
  });
}

function openPay() {
  payForm.value = {
    date: new Date().toISOString().slice(0, 10),
    account_id: payload.value.default_account_id || undefined,
    payment_method_id: (payload.value.payment_methods || [])[0]?.id,
  };
  payOpen.value = true;
}

async function pay() {
  busy.value = 'pay';
  try {
    await http.post(`hr/payroll-runs/${id}/pay`, { ...payForm.value, account_id: payForm.value.account_id || null });
    message.success(t('Salaries_Paid'));
    payOpen.value = false;
    await load();
  } catch (e) {
    message.error(apiError(e));
  } finally {
    busy.value = '';
  }
}

onMounted(load);
</script>
