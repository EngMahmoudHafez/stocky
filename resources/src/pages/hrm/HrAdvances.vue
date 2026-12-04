<template>
  <div class="page">
    <PageHeader :title="$t('Employee_Advances')" :breadcrumb="[$t('hrm'), $t('Employee_Advances')]">
      <template #actions>
        <a-button type="primary" @click="openCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('New_Advance') }}
        </a-button>
      </template>
    </PageHeader>

    <a-alert type="info" show-icon :message="$t('Advances_Hint')" style="margin-bottom: 12px" />

    <DataTable :crud="crud" :columns="columns">
      <template #toolbar>
        <a-select v-model:value="statusFilter" allow-clear :placeholder="$t('Status')" style="width: 140px" :options="statusOptions" @change="crud.reload()" />
      </template>
      <template #bodyCell="{ column, record }">
        <template v-if="['amount', 'installment_amount', 'recovered_amount', 'remaining'].includes(column.key)">{{ money(record[column.key]) }}</template>
        <template v-else-if="column.key === 'date'">{{ String(record.date).slice(0, 10) }}</template>
        <template v-else-if="column.key === 'start_month'">{{ String(record.start_month).slice(0, 7) }}</template>
        <template v-else-if="column.key === 'status'">
          <a-tag :color="STATUS_COLOR[record.status]">{{ $t('Advance_Status_' + record.status) }}</a-tag>
        </template>
        <template v-else-if="column.key === 'actions'">
          <a-tooltip v-if="record.status === 'active' && Number(record.recovered_amount) === 0" :title="$t('Cancel_Advance')">
            <a-button type="text" size="small" danger @click="cancel(record)">
              <template #icon><StopOutlined /></template>
            </a-button>
          </a-tooltip>
        </template>
      </template>
    </DataTable>

    <a-modal v-model:open="modalOpen" :title="$t('New_Advance')" :confirm-loading="saving" :ok-text="$t('submit')" @ok="save">
      <a-form ref="formRef" :model="form" :rules="rules" layout="vertical">
        <a-form-item :label="$t('Employee')" name="employee_id">
          <a-select v-model:value="form.employee_id" show-search option-filter-prop="label" :placeholder="$t('Choose_Employee')" :options="employeeOptions" />
        </a-form-item>
        <a-row :gutter="12">
          <a-col :span="12">
            <a-form-item :label="$t('date')" name="date">
              <a-date-picker v-model:value="form.date" value-format="YYYY-MM-DD" style="width: 100%" />
            </a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item :label="$t('Amount')" name="amount">
              <a-input-number v-model:value="form.amount" :min="0" style="width: 100%" />
            </a-form-item>
          </a-col>
        </a-row>
        <a-form-item :label="$t('Advance_Plan')">
          <a-radio-group v-model:value="form.plan">
            <a-radio value="count">{{ $t('Installments_Count') }}</a-radio>
            <a-radio value="amount">{{ $t('Installment_Amount') }}</a-radio>
          </a-radio-group>
        </a-form-item>
        <a-row :gutter="12">
          <a-col :span="12">
            <a-form-item v-if="form.plan === 'count'" :label="$t('Installments_Count')" name="installments">
              <a-input-number v-model:value="form.installments" :min="1" :max="120" style="width: 100%" />
            </a-form-item>
            <a-form-item v-else :label="$t('Installment_Amount')" name="installment_amount">
              <a-input-number v-model:value="form.installment_amount" :min="0" style="width: 100%" />
            </a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item :label="$t('First_Deduction_Month')">
              <a-date-picker v-model:value="form.start_month" picker="month" value-format="YYYY-MM" style="width: 100%" :placeholder="$t('Next_Month')" />
            </a-form-item>
          </a-col>
        </a-row>
        <div v-if="planPreview" class="hint">{{ planPreview }}</div>
        <a-row :gutter="12">
          <a-col :span="12">
            <a-form-item :label="$t('Paid_From_Account')" :extra="$t('Advance_Account_Hint')">
              <a-select v-model:value="form.account_id" allow-clear show-search option-filter-prop="label" :options="accountOptions" />
            </a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item :label="$t('Paymentchoice')">
              <a-select v-model:value="form.payment_method_id" allow-clear :options="methodOptions" />
            </a-form-item>
          </a-col>
        </a-row>
        <a-form-item :label="$t('Reason')">
          <a-textarea v-model:value="form.reason" :rows="2" />
        </a-form-item>
      </a-form>
    </a-modal>
  </div>
</template>

<script setup>
/**
 * Phase 4 – W2-B. GET hr/advances → {advances, totalRows, employees,
 * accounts, payment_methods, default_account_id}; POST hr/advances;
 * DELETE hr/advances/{id} cancels (only while nothing was recovered).
 */
import { ref, computed, createVNode } from 'vue';
import { message, Modal } from 'ant-design-vue';
import { useI18n } from 'vue-i18n';
import { PlusOutlined, StopOutlined, ExclamationCircleOutlined } from '@ant-design/icons-vue';
import PageHeader from '../../components/PageHeader.vue';
import DataTable from '../../components/DataTable.vue';
import { useCrudTable } from '../../composables/useCrudTable';
import { useFormat } from '../../composables/useFormat';
import http from '../../lib/http';
import { apiError } from '../../lib/apiError';

const { t } = useI18n();
const { money } = useFormat();
const STATUS_COLOR = { active: 'processing', settled: 'success', cancelled: 'default' };

const statusFilter = ref(undefined);
const crud = useCrudTable('hr/advances', { rowsKey: 'advances', params: () => ({ status: statusFilter.value }) });
crud.fetchRows();

const statusOptions = computed(() => ['active', 'settled', 'cancelled'].map(s => ({ value: s, label: t('Advance_Status_' + s) })));
const columns = computed(() => [
  { title: t('Reference'), dataIndex: 'Ref', key: 'Ref', sorter: true },
  { title: t('date'), dataIndex: 'date', key: 'date', sorter: true },
  { title: t('Employee'), dataIndex: 'employee_name', key: 'employee_name' },
  { title: t('Amount'), dataIndex: 'amount', key: 'amount', align: 'right', sorter: true },
  { title: t('Installments_Count'), dataIndex: 'installments', key: 'installments', align: 'center' },
  { title: t('Installment_Amount'), dataIndex: 'installment_amount', key: 'installment_amount', align: 'right' },
  { title: t('First_Deduction_Month'), dataIndex: 'start_month', key: 'start_month' },
  { title: t('Recovered'), dataIndex: 'recovered_amount', key: 'recovered_amount', align: 'right' },
  { title: t('Remaining'), dataIndex: 'remaining', key: 'remaining', align: 'right' },
  { title: t('Status'), dataIndex: 'status', key: 'status' },
  { title: t('Paid_From_Account'), dataIndex: 'account_name', key: 'account_name', defaultHidden: true },
  { title: t('Approved_By'), dataIndex: 'approved_by_name', key: 'approved_by_name', defaultHidden: true },
  { title: t('Reason'), dataIndex: 'reason', key: 'reason', defaultHidden: true },
  { title: t('Action'), key: 'actions', width: 80, align: 'center' },
]);

const employeeOptions = computed(() => (crud.payload.value?.employees || []).map(e => ({ value: e.id, label: e.username })));
const accountOptions = computed(() => (crud.payload.value?.accounts || []).map(a => ({ value: a.id, label: `${a.account_name} (${money(a.balance)})` })));
const methodOptions = computed(() => (crud.payload.value?.payment_methods || []).map(m => ({ value: m.id, label: m.name })));

const modalOpen = ref(false);
const saving = ref(false);
const formRef = ref();
const form = ref({});
const rules = computed(() => ({
  employee_id: [{ required: true, message: t('Field_is_required') }],
  date: [{ required: true, message: t('Field_is_required') }],
  amount: [{ required: true, message: t('Field_is_required') }],
}));

const planPreview = computed(() => {
  const amount = Number(form.value.amount) || 0;
  if (amount <= 0) return '';
  if (form.value.plan === 'count' && form.value.installments >= 1) {
    return t('Advance_Plan_Preview', { n: form.value.installments, amount: money(amount / form.value.installments) });
  }
  if (form.value.plan === 'amount' && Number(form.value.installment_amount) > 0) {
    return t('Advance_Plan_Preview', { n: Math.ceil(amount / Number(form.value.installment_amount)), amount: money(form.value.installment_amount) });
  }
  return '';
});

function openCreate() {
  form.value = {
    employee_id: undefined, date: new Date().toISOString().slice(0, 10), amount: null,
    plan: 'count', installments: 1, installment_amount: null, start_month: null,
    account_id: crud.payload.value?.default_account_id || undefined, payment_method_id: undefined, reason: '',
  };
  modalOpen.value = true;
}

async function save() {
  try { await formRef.value.validate(); } catch (e) { return; }
  saving.value = true;
  const f = form.value;
  try {
    await http.post('hr/advances', {
      employee_id: f.employee_id, date: f.date, amount: f.amount,
      installments: f.plan === 'count' ? f.installments : null,
      installment_amount: f.plan === 'amount' ? f.installment_amount : null,
      start_month: f.start_month || null, account_id: f.account_id || null,
      payment_method_id: f.payment_method_id || null, reason: f.reason || null,
    });
    message.success(t('Successfully_Created'));
    modalOpen.value = false;
    crud.fetchRows();
  } catch (e) {
    message.error(apiError(e));
  } finally {
    saving.value = false;
  }
}

function cancel(record) {
  Modal.confirm({
    title: t('Cancel_Advance'),
    icon: createVNode(ExclamationCircleOutlined),
    content: t('Cancel_Advance_Confirm', { ref: record.Ref }),
    okType: 'danger',
    async onOk() {
      try {
        await http.delete(`hr/advances/${record.id}`);
        message.success(t('Successfully_Updated'));
        crud.fetchRows();
      } catch (e) {
        message.error(apiError(e));
      }
    },
  });
}
</script>

<style scoped>
.hint { color: var(--ant-color-text-secondary, #888); font-size: 12px; margin: -8px 0 12px; }
</style>
