<template>
  <div class="page">
    <PageHeader :title="$t('Bonuses_Deductions')" :breadcrumb="[$t('hrm'), $t('Bonuses_Deductions')]">
      <template #actions>
        <a-button type="primary" @click="openCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('Add') }}
        </a-button>
      </template>
    </PageHeader>

    <DataTable :crud="crud" :columns="columns">
      <template #toolbar>
        <a-date-picker v-model:value="monthFilter" picker="month" value-format="YYYY-MM" allow-clear :placeholder="$t('Month')" @change="crud.reload()" />
        <a-select v-model:value="typeFilter" allow-clear :placeholder="$t('Type')" style="width: 120px" :options="typeOptions" @change="crud.reload()" />
      </template>
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'amount'">
          <span :style="{ color: record.type === 'deduction' ? '#cf1322' : '#389e0d' }">{{ record.type === 'deduction' ? '−' : '+' }}{{ money(record.amount) }}</span>
        </template>
        <template v-else-if="column.key === 'month'">{{ String(record.month).slice(0, 7) }}</template>
        <template v-else-if="column.key === 'type'">
          <a-tag :color="record.type === 'bonus' ? 'green' : 'red'">{{ $t(record.type === 'bonus' ? 'Bonus' : 'Deduction') }}</a-tag>
          <a-tag v-if="record.locked">{{ $t('In_Payroll') }}</a-tag>
        </template>
        <template v-else-if="column.key === 'actions'">
          <a-space v-if="!record.locked">
            <a-button type="text" size="small" @click="openEdit(record)"><template #icon><EditOutlined style="color: #52c41a" /></template></a-button>
            <a-button type="text" size="small" danger @click="crud.remove(record, { label: record.reason })"><template #icon><DeleteOutlined /></template></a-button>
          </a-space>
        </template>
      </template>
    </DataTable>

    <a-modal v-model:open="modalOpen" :title="editing ? $t('Edit') : $t('Add')" :confirm-loading="saving" :ok-text="$t('submit')" @ok="save">
      <a-form ref="formRef" :model="form" :rules="rules" layout="vertical">
        <a-form-item :label="$t('Employee')" name="employee_id">
          <a-select v-model:value="form.employee_id" show-search option-filter-prop="label" :placeholder="$t('Choose_Employee')" :options="employeeOptions" />
        </a-form-item>
        <a-row :gutter="12">
          <a-col :span="12">
            <a-form-item :label="$t('Payroll_Month')" name="month">
              <a-date-picker v-model:value="form.month" picker="month" value-format="YYYY-MM" style="width: 100%" />
            </a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item :label="$t('Type')" name="type">
              <a-radio-group v-model:value="form.type" button-style="solid">
                <a-radio-button value="bonus">{{ $t('Bonus') }}</a-radio-button>
                <a-radio-button value="deduction">{{ $t('Deduction') }}</a-radio-button>
              </a-radio-group>
            </a-form-item>
          </a-col>
        </a-row>
        <a-form-item :label="$t('Amount')" name="amount">
          <a-input-number v-model:value="form.amount" :min="0" style="width: 100%" />
        </a-form-item>
        <a-form-item :label="$t('Reason')" name="reason">
          <a-input v-model:value="form.reason" :maxlength="191" />
        </a-form-item>
      </a-form>
    </a-modal>
  </div>
</template>

<script setup>
/**
 * Phase 4 – W2-B. GET hr/adjustments?month=YYYY-MM&type= → {adjustments,
 * totalRows, employees}; POST / PUT / DELETE hr/adjustments. Rows already in
 * an approved payroll run come back with locked = true and cannot change.
 */
import { ref, computed } from 'vue';
import { message } from 'ant-design-vue';
import { useI18n } from 'vue-i18n';
import { PlusOutlined, EditOutlined, DeleteOutlined } from '@ant-design/icons-vue';
import PageHeader from '../../components/PageHeader.vue';
import DataTable from '../../components/DataTable.vue';
import { useCrudTable } from '../../composables/useCrudTable';
import { useFormat } from '../../composables/useFormat';
import http from '../../lib/http';
import { apiError } from '../../lib/apiError';

const { t } = useI18n();
const { money } = useFormat();

const monthFilter = ref(new Date().toISOString().slice(0, 7));
const typeFilter = ref(undefined);
const crud = useCrudTable('hr/adjustments', { rowsKey: 'adjustments', params: () => ({ month: monthFilter.value, type: typeFilter.value }) });
crud.fetchRows();

const typeOptions = computed(() => [{ value: 'bonus', label: t('Bonus') }, { value: 'deduction', label: t('Deduction') }]);
const columns = computed(() => [
  { title: t('Payroll_Month'), dataIndex: 'month', key: 'month', sorter: true },
  { title: t('Employee'), dataIndex: 'employee_name', key: 'employee_name' },
  { title: t('Type'), dataIndex: 'type', key: 'type' },
  { title: t('Amount'), dataIndex: 'amount', key: 'amount', align: 'right', sorter: true },
  { title: t('Reason'), dataIndex: 'reason', key: 'reason' },
  { title: t('Action'), key: 'actions', width: 100, align: 'center' },
]);
const employeeOptions = computed(() => (crud.payload.value?.employees || []).map(e => ({ value: e.id, label: e.username })));

const modalOpen = ref(false);
const saving = ref(false);
const editing = ref(null);
const formRef = ref();
const form = ref({});
const rules = computed(() => ({
  employee_id: [{ required: true, message: t('Field_is_required') }],
  month: [{ required: true, message: t('Field_is_required') }],
  type: [{ required: true, message: t('Field_is_required') }],
  amount: [{ required: true, message: t('Field_is_required') }],
  reason: [{ required: true, message: t('Field_is_required') }],
}));

function openCreate() {
  editing.value = null;
  form.value = { employee_id: undefined, month: monthFilter.value || new Date().toISOString().slice(0, 7), type: 'bonus', amount: null, reason: '' };
  modalOpen.value = true;
}

function openEdit(record) {
  editing.value = record;
  form.value = { employee_id: record.employee_id, month: String(record.month).slice(0, 7), type: record.type, amount: Number(record.amount), reason: record.reason };
  modalOpen.value = true;
}

async function save() {
  try { await formRef.value.validate(); } catch (e) { return; }
  saving.value = true;
  try {
    if (editing.value) await http.put(`hr/adjustments/${editing.value.id}`, form.value);
    else await http.post('hr/adjustments', form.value);
    message.success(t(editing.value ? 'Successfully_Updated' : 'Successfully_Created'));
    modalOpen.value = false;
    crud.fetchRows();
  } catch (e) {
    message.error(apiError(e));
  } finally {
    saving.value = false;
  }
}
</script>
