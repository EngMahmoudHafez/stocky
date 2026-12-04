<template>
  <div class="page">
    <PageHeader :title="$t('Sales_Targets')" :breadcrumb="[$t('hrm'), $t('Sales_Targets')]">
      <template #actions>
        <a-space>
          <a-date-picker v-model:value="month" picker="month" value-format="YYYY-MM" :allow-clear="false" @change="load" />
          <a-button type="primary" @click="openCreate">
            <template #icon><PlusOutlined /></template>
            {{ $t('New_Target') }}
          </a-button>
        </a-space>
      </template>
    </PageHeader>

    <a-alert type="info" show-icon :message="$t('Targets_Hint')" style="margin-bottom: 12px" />

    <a-row :gutter="16" style="margin-bottom: 12px">
      <a-col :xs="12" :md="6"><a-card size="small"><a-statistic :title="$t('Targets_Count')" :value="rows.length" /></a-card></a-col>
      <a-col :xs="12" :md="6"><a-card size="small"><a-statistic :title="$t('Targets_Reached')" :value="rows.filter(r => r.percent >= 100).length" /></a-card></a-col>
      <a-col :xs="12" :md="6"><a-card size="small"><a-statistic :title="$t('Target_Bonus')" :value="money(rows.reduce((s, r) => s + Number(r.bonus || 0), 0))" /></a-card></a-col>
    </a-row>

    <a-card size="small" :body-style="{ padding: 0 }">
      <a-table :data-source="rows" :columns="columns" :loading="loading" row-key="id" size="small" :pagination="false" :scroll="{ x: 900 }">
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'who'">
            <a-tag :color="record.scope === 'employee' ? 'blue' : 'purple'">{{ $t(record.scope === 'employee' ? 'Seller' : 'Branch') }}</a-tag>
            {{ record.scope === 'employee' ? record.employee_name : record.warehouse_name }}
            <a-tooltip v-if="!record.linked" :title="$t('Target_Not_Linked')"><WarningOutlined style="color: #faad14" /></a-tooltip>
          </template>
          <template v-else-if="column.key === 'progress'">
            <a-progress :percent="Math.min(100, record.percent)" :status="record.percent >= 100 ? 'success' : 'active'" :format="() => `${record.percent}%`" size="small" />
            <div class="sub">{{ money(record.achieved) }} / {{ money(record.target_amount) }}</div>
          </template>
          <template v-else-if="column.key === 'rule'">
            <span v-if="record.bonus_type">{{ ruleText(record) }}</span>
            <span v-else class="sub">—</span>
          </template>
          <template v-else-if="column.key === 'bonus'">
            <a-tag v-if="record.reached" color="green">{{ money(record.bonus) }}</a-tag>
            <span v-else class="sub">{{ money(0) }}</span>
          </template>
          <template v-else-if="column.key === 'remaining'">{{ money(record.remaining) }}</template>
          <template v-else-if="column.key === 'actions'">
            <a-space>
              <a-button type="text" size="small" @click="openEdit(record)"><template #icon><EditOutlined style="color: #52c41a" /></template></a-button>
              <a-button type="text" size="small" danger @click="remove(record)"><template #icon><DeleteOutlined /></template></a-button>
            </a-space>
          </template>
        </template>
      </a-table>
    </a-card>

    <a-modal v-model:open="modalOpen" :title="editing ? $t('Edit') : $t('New_Target')" :confirm-loading="saving" :ok-text="$t('submit')" @ok="save">
      <a-form layout="vertical">
        <a-row :gutter="12">
          <a-col :span="12">
            <a-form-item :label="$t('Month')" required>
              <a-date-picker v-model:value="form.month" picker="month" value-format="YYYY-MM" style="width: 100%" />
            </a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item :label="$t('Target_For')" required>
              <a-radio-group v-model:value="form.scope" button-style="solid">
                <a-radio-button value="employee">{{ $t('Seller') }}</a-radio-button>
                <a-radio-button value="warehouse">{{ $t('Branch') }}</a-radio-button>
              </a-radio-group>
            </a-form-item>
          </a-col>
        </a-row>
        <a-form-item v-if="form.scope === 'employee'" :label="$t('Employee')" :extra="$t('Target_Seller_Hint')" required>
          <a-select v-model:value="form.employee_id" show-search option-filter-prop="label" :options="employeeOptions" />
        </a-form-item>
        <a-form-item v-else :label="$t('Branch')" :extra="$t('Target_Branch_Hint')" required>
          <a-select v-model:value="form.warehouse_id" :options="warehouseOptions" />
        </a-form-item>
        <a-form-item :label="$t('Target_Amount')" :extra="$t('Target_Amount_Hint')" required>
          <a-input-number v-model:value="form.target_amount" :min="0" style="width: 100%" />
        </a-form-item>
        <a-divider orientation="left" style="margin: 8px 0">{{ $t('Target_Bonus_Rule') }}</a-divider>
        <a-row :gutter="12">
          <a-col :span="8">
            <a-form-item :label="$t('Bonus_Threshold')">
              <a-input-number v-model:value="form.bonus_threshold_percent" :min="0" :max="1000" addon-after="%" style="width: 100%" />
            </a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item :label="$t('Type')">
              <a-select v-model:value="form.bonus_type" allow-clear :options="bonusTypeOptions" />
            </a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item :label="form.bonus_type === 'percent' ? $t('Bonus_Percent_Of_Sales') : $t('Amount')">
              <a-input-number v-model:value="form.bonus_value" :min="0" style="width: 100%" />
            </a-form-item>
          </a-col>
        </a-row>
        <p class="sub">{{ $t('Target_Commission_Note') }}</p>
        <a-form-item :label="$t('Note')">
          <a-input v-model:value="form.notes" :maxlength="500" />
        </a-form-item>
      </a-form>
    </a-modal>
  </div>
</template>

<script setup>
/**
 * Phase 4 – W2-B. GET hr/targets?month=YYYY-MM → {targets (with achieved,
 * percent, remaining, reached, bonus, linked), employees, warehouses};
 * POST / PUT / DELETE hr/targets.
 */
import { ref, computed, onMounted, createVNode } from 'vue';
import { message, Modal } from 'ant-design-vue';
import { useI18n } from 'vue-i18n';
import { PlusOutlined, EditOutlined, DeleteOutlined, WarningOutlined, ExclamationCircleOutlined } from '@ant-design/icons-vue';
import PageHeader from '../../components/PageHeader.vue';
import { useFormat } from '../../composables/useFormat';
import http from '../../lib/http';
import { apiError } from '../../lib/apiError';

const { t } = useI18n();
const { money } = useFormat();

const month = ref(new Date().toISOString().slice(0, 7));
const loading = ref(false);
const rows = ref([]);
const payload = ref({});

const columns = computed(() => [
  { title: t('Target_For'), key: 'who', width: 220 },
  { title: t('Achievement'), key: 'progress', width: 260 },
  { title: t('Remaining'), key: 'remaining', align: 'right' },
  { title: t('Target_Bonus_Rule'), key: 'rule' },
  { title: t('Target_Bonus'), key: 'bonus', align: 'right' },
  { title: t('Action'), key: 'actions', width: 90, align: 'center' },
]);
const employeeOptions = computed(() => (payload.value.employees || []).map(e => ({ value: e.id, label: e.username })));
const warehouseOptions = computed(() => (payload.value.warehouses || []).map(w => ({ value: w.id, label: w.name })));
const bonusTypeOptions = computed(() => [
  { value: 'fixed', label: t('Fixed_Amount') },
  ...(form.value.scope === 'employee' ? [{ value: 'percent', label: t('Percent_Of_Sales') }] : []),
]);

const ruleText = r => t(r.bonus_type === 'percent' ? 'Target_Rule_Percent' : 'Target_Rule_Fixed', {
  threshold: Number(r.bonus_threshold_percent), value: r.bonus_type === 'percent' ? Number(r.bonus_value) : money(r.bonus_value),
});

async function load() {
  loading.value = true;
  try {
    const data = await http.get('hr/targets', { month: month.value });
    payload.value = data;
    rows.value = data.targets || [];
  } catch (e) {
    message.error(apiError(e));
  } finally {
    loading.value = false;
  }
}

const modalOpen = ref(false);
const saving = ref(false);
const editing = ref(null);
const form = ref({});

function openCreate() {
  editing.value = null;
  form.value = { month: month.value, scope: 'employee', employee_id: undefined, warehouse_id: undefined, target_amount: null,
    bonus_threshold_percent: 100, bonus_type: undefined, bonus_value: null, notes: '' };
  modalOpen.value = true;
}

function openEdit(r) {
  editing.value = r;
  form.value = { month: String(r.month).slice(0, 7), scope: r.scope, employee_id: r.employee_id ?? undefined, warehouse_id: r.warehouse_id ?? undefined,
    target_amount: Number(r.target_amount), bonus_threshold_percent: r.bonus_threshold_percent ?? 100, bonus_type: r.bonus_type ?? undefined,
    bonus_value: r.bonus_value ? Number(r.bonus_value) : null, notes: r.notes || '' };
  modalOpen.value = true;
}

async function save() {
  saving.value = true;
  try {
    const body = { ...form.value, bonus_type: form.value.bonus_type || null };
    if (editing.value) await http.put(`hr/targets/${editing.value.id}`, body);
    else await http.post('hr/targets', body);
    message.success(t(editing.value ? 'Successfully_Updated' : 'Successfully_Created'));
    modalOpen.value = false;
    load();
  } catch (e) {
    message.error(apiError(e));
  } finally {
    saving.value = false;
  }
}

function remove(r) {
  Modal.confirm({
    title: t('Delete_Title'),
    icon: createVNode(ExclamationCircleOutlined),
    okType: 'danger',
    async onOk() {
      try {
        await http.delete(`hr/targets/${r.id}`);
        load();
      } catch (e) {
        message.error(apiError(e));
      }
    },
  });
}

onMounted(load);
</script>

<style scoped>
.sub { color: #8c8c8c; font-size: 12px; }
</style>
