<template>
  <div class="page">
    <PageHeader :title="$t('Payroll_Runs')" :breadcrumb="[$t('hrm'), $t('Payroll_Runs')]">
      <template #actions>
        <a-button type="primary" @click="openCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('New_Payroll_Run') }}
        </a-button>
      </template>
    </PageHeader>

    <a-alert type="info" show-icon :message="$t('Payroll_Runs_Hint')" style="margin-bottom: 12px" />

    <DataTable :crud="crud" :columns="columns">
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'month'">{{ String(record.month).slice(0, 7) }}</template>
        <template v-else-if="column.key === 'warehouse_name'">{{ record.warehouse_name || $t('All_Branches') }}</template>
        <template v-else-if="column.key === 'status'">
          <a-tag :color="RUN_COLOR[record.status]">{{ $t('Run_Status_' + record.status) }}</a-tag>
        </template>
        <template v-else-if="['total_net', 'total_advances'].includes(column.key)">{{ money(record[column.key]) }}</template>
        <template v-else-if="column.key === 'actions'">
          <a-button type="link" size="small" @click="$router.push(`/hrm/payroll-runs/${record.id}`)">{{ $t('Details') }}</a-button>
        </template>
      </template>
    </DataTable>

    <a-modal v-model:open="modalOpen" :title="$t('New_Payroll_Run')" :confirm-loading="saving" :ok-text="$t('Calculate')" @ok="create">
      <a-form layout="vertical">
        <a-form-item :label="$t('Payroll_Month')" required>
          <a-date-picker v-model:value="form.month" picker="month" value-format="YYYY-MM" style="width: 100%" />
        </a-form-item>
        <a-form-item :label="$t('Branch')" :extra="$t('Payroll_Run_Branch_Hint')">
          <a-select v-model:value="form.warehouse_id" allow-clear :placeholder="$t('All_Branches')" :options="warehouseOptions" />
        </a-form-item>
        <a-form-item :label="$t('Note')">
          <a-textarea v-model:value="form.notes" :rows="2" />
        </a-form-item>
      </a-form>
    </a-modal>
  </div>
</template>

<script setup>
/**
 * Phase 4 – W2-B. GET hr/payroll-runs → {runs, totalRows, warehouses};
 * POST hr/payroll-runs {month: YYYY-MM, warehouse_id?, notes?} computes a
 * draft and opens it.
 */
import { ref, computed } from 'vue';
import { useRouter } from 'vue-router';
import { message } from 'ant-design-vue';
import { useI18n } from 'vue-i18n';
import { PlusOutlined } from '@ant-design/icons-vue';
import PageHeader from '../../components/PageHeader.vue';
import DataTable from '../../components/DataTable.vue';
import { useCrudTable } from '../../composables/useCrudTable';
import { useFormat } from '../../composables/useFormat';
import http from '../../lib/http';
import { apiError } from '../../lib/apiError';

const { t } = useI18n();
const { money } = useFormat();
const router = useRouter();
const RUN_COLOR = { draft: 'default', approved: 'processing', paid: 'success' };

const crud = useCrudTable('hr/payroll-runs', { rowsKey: 'runs' });
crud.fetchRows();

const columns = computed(() => [
  { title: t('Reference'), dataIndex: 'Ref', key: 'Ref' },
  { title: t('Payroll_Month'), dataIndex: 'month', key: 'month' },
  { title: t('Branch'), dataIndex: 'warehouse_name', key: 'warehouse_name' },
  { title: t('Employees'), dataIndex: 'employees', key: 'employees', align: 'center' },
  { title: t('Net_Pay_Total'), dataIndex: 'total_net', key: 'total_net', align: 'right' },
  { title: t('Advance_Installments'), dataIndex: 'total_advances', key: 'total_advances', align: 'right' },
  { title: t('Status'), dataIndex: 'status', key: 'status' },
  { title: t('Action'), key: 'actions', width: 100, align: 'center' },
]);
const warehouseOptions = computed(() => (crud.payload.value?.warehouses || []).map(w => ({ value: w.id, label: w.name })));

const modalOpen = ref(false);
const saving = ref(false);
const form = ref({});

function openCreate() {
  const d = new Date();
  d.setDate(1);
  d.setMonth(d.getMonth() - (new Date().getDate() < 20 ? 1 : 0)); // early in the month: last month
  form.value = { month: d.toISOString().slice(0, 7), warehouse_id: undefined, notes: '' };
  modalOpen.value = true;
}

async function create() {
  if (!form.value.month) return;
  saving.value = true;
  try {
    const data = await http.post('hr/payroll-runs', { ...form.value, warehouse_id: form.value.warehouse_id || null });
    modalOpen.value = false;
    router.push(`/hrm/payroll-runs/${data.id}`);
  } catch (e) {
    message.error(apiError(e));
  } finally {
    saving.value = false;
  }
}
</script>
