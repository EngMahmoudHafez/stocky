<template>
  <a-modal
    :open="open"
    :title="$t('Bulk_Price_Update')"
    :width="980"
    :footer="null"
    destroy-on-close
    @update:open="v => emit('update:open', v)"
  >
    <p class="bp-hint">{{ $t('Bulk_Price_Hint') }}</p>

    <a-form layout="vertical">
      <a-row :gutter="12">
        <a-col :xs="24" :md="8">
          <a-form-item :label="$t('Categorie')">
            <a-select
              v-model:value="form.category_id" allow-clear show-search option-filter-prop="label"
              :placeholder="$t('Choose_Category')" :options="categoryOptions"
            />
          </a-form-item>
        </a-col>
        <a-col :xs="24" :md="8">
          <a-form-item :label="$t('Brand')">
            <a-select
              v-model:value="form.brand_id" allow-clear show-search option-filter-prop="label"
              :placeholder="$t('Choose_Brand')" :options="brandOptions"
            />
          </a-form-item>
        </a-col>
        <a-col :xs="24" :md="8">
          <a-form-item :label="$t('Search_Name_Code')">
            <a-input v-model:value="form.search" allow-clear />
          </a-form-item>
        </a-col>

        <a-col v-for="field in ['price', 'cost']" :key="field" :xs="24" :md="8">
          <a-form-item :label="field === 'price' ? $t('Price_Change') : $t('Cost_Change')">
            <div class="bp-change">
              <a-select v-model:value="form[field].mode" :options="modeOptions" style="flex: 1 1 150px" />
              <a-input-number
                v-if="form[field].mode !== 'keep'"
                v-model:value="form[field].value"
                :addon-after="form[field].mode === 'percent' ? '%' : undefined"
                style="flex: 1 1 110px"
              />
            </div>
            <div v-if="form[field].mode === 'percent' || form[field].mode === 'amount'" class="bp-sub">
              {{ $t('Change_Value_Hint') }}
            </div>
          </a-form-item>
        </a-col>
        <a-col :xs="24" :md="8">
          <a-form-item :label="$t('Rounding')">
            <a-select v-model:value="form.rounding" :options="roundingOptions" />
          </a-form-item>
        </a-col>
      </a-row>
    </a-form>

    <a-space wrap style="margin-bottom: 12px">
      <a-button type="primary" :loading="previewing" @click="preview">
        <template #icon><EyeOutlined /></template>
        {{ $t('Bulk_Preview') }}
      </a-button>
      <span v-if="stale && rows.length" class="bp-warn">{{ $t('Bulk_Preview_Stale') }}</span>
    </a-space>

    <template v-if="previewed">
      <a-alert v-if="truncated" type="warning" show-icon style="margin-bottom: 8px" :message="$t('Bulk_Truncated', { n: maxRows })" />
      <div class="bp-summary">
        {{ $t('Bulk_Rows_Summary', { changed: changeable.length, rejected: rejectedCount, unchanged: unchangedCount }) }}
      </div>
      <a-table
        :columns="columns"
        :data-source="rows"
        :row-key="r => r.key"
        :row-selection="rowSelection"
        :pagination="{ pageSize: 50, showSizeChanger: false }"
        size="small"
        :scroll="{ x: 'max-content', y: 360 }"
      >
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'name'">
            <div>{{ record.name }}</div>
            <div v-if="record.variant" class="bp-sub">{{ record.variant }}</div>
          </template>
          <template v-else-if="column.key === 'price'">
            <span :class="{ 'bp-old': record.new_price !== record.old_price }">{{ money(record.old_price) }}</span>
            <template v-if="record.new_price !== record.old_price"> → <strong>{{ money(record.new_price) }}</strong></template>
          </template>
          <template v-else-if="column.key === 'cost'">
            <span :class="{ 'bp-old': record.new_cost !== record.old_cost }">{{ money(record.old_cost) }}</span>
            <template v-if="record.new_cost !== record.old_cost"> → <strong>{{ money(record.new_cost) }}</strong></template>
          </template>
          <template v-else-if="column.key === 'status'">
            <a-tag v-if="record.error" color="error" class="bp-error">{{ record.error }}</a-tag>
            <span v-else-if="!record.changed" class="bp-sub">{{ $t('Unchanged') }}</span>
          </template>
        </template>
      </a-table>

      <div class="bp-footer">
        <a-button @click="emit('update:open', false)">{{ $t('Cancel') }}</a-button>
        <a-button type="primary" :disabled="stale || !selectedKeys.length" :loading="applying" @click="confirmApply">
          {{ $t('Bulk_Apply_N', { n: selectedKeys.length }) }}
        </a-button>
      </div>
    </template>
  </a-modal>
</template>

<script setup>
/**
 * Bulk price update (products list). One server path computes both the
 * preview and the apply (product_tools/bulk_prices/preview|apply), so what is
 * shown is what gets saved; the apply sends only the rows ticked here and the
 * server recomputes them under lock. Rows below their minimum selling price or
 * going negative come back with a message and are never saved.
 */
import { ref, computed, watch } from 'vue';
import { message, Modal } from 'ant-design-vue';
import { useI18n } from 'vue-i18n';
import { EyeOutlined } from '@ant-design/icons-vue';
import http from '../../lib/http';
import { apiError } from '../../lib/apiError';
import { useFormat } from '../../composables/useFormat';

const props = defineProps({
  open: { type: Boolean, default: false },
  categoryOptions: { type: Array, default: () => [] },
  brandOptions: { type: Array, default: () => [] },
  /** List filters to start from: { category_id, brand_id, search }. */
  initialFilters: { type: Object, default: () => ({}) },
});
const emit = defineEmits(['update:open', 'applied']);

const { t } = useI18n();
const { money } = useFormat();

function blankForm() {
  return {
    category_id: props.initialFilters.category_id ?? undefined,
    brand_id: props.initialFilters.brand_id ?? undefined,
    search: props.initialFilters.search ?? '',
    price: { mode: 'percent', value: null },
    cost: { mode: 'keep', value: null },
    rounding: '1',
  };
}

const form = ref(blankForm());
const rows = ref([]);
const selectedKeys = ref([]);
const previewed = ref(false);
const previewing = ref(false);
const applying = ref(false);
const stale = ref(false);
const truncated = ref(false);
const maxRows = ref(0);

watch(() => props.open, isOpen => {
  if (!isOpen) return;
  form.value = blankForm();
  rows.value = [];
  selectedKeys.value = [];
  previewed.value = false;
  stale.value = false;
});
// Any change after a preview makes it stale: re-preview before applying.
watch(form, () => { if (previewed.value) stale.value = true; }, { deep: true });

const modeOptions = computed(() => [
  { value: 'keep', label: t('Change_Keep') },
  { value: 'set', label: t('Change_Set') },
  { value: 'percent', label: t('Change_Percent') },
  { value: 'amount', label: t('Change_Amount') },
]);
const roundingOptions = computed(() => [
  { value: 'none', label: t('Rounding_None') },
  ...['0.5', '1', '5', '10'].map(n => ({ value: n, label: t('Rounding_To', { n }) })),
]);
const columns = computed(() => [
  { title: t('ProductName'), key: 'name' },
  { title: t('Code'), dataIndex: 'code', key: 'code' },
  { title: t('Price'), key: 'price' },
  { title: t('Cost'), key: 'cost' },
  { title: t('Status'), key: 'status' },
]);

const changeable = computed(() => rows.value.filter(r => !r.error && r.changed));
const rejectedCount = computed(() => rows.value.filter(r => r.error).length);
const unchangedCount = computed(() => rows.value.filter(r => !r.error && !r.changed).length);

const rowSelection = computed(() => ({
  selectedRowKeys: selectedKeys.value,
  onChange: keys => { selectedKeys.value = keys; },
  getCheckboxProps: r => ({ disabled: !!r.error || !r.changed }),
}));

function payload() {
  const f = form.value;
  const change = c => (c.mode === 'keep' ? { mode: 'keep' } : { mode: c.mode, value: c.value });
  return {
    category_id: f.category_id || null,
    brand_id: f.brand_id || null,
    search: (f.search || '').trim() || null,
    price: change(f.price),
    cost: change(f.cost),
    rounding: f.rounding,
  };
}

function showErrors(e) {
  const errors = e?.data?.errors;
  if (errors) Object.values(errors).flat().forEach(msg => message.error(String(msg)));
  else message.error(apiError(e));
}

async function preview() {
  previewing.value = true;
  try {
    const data = await http.post('product_tools/bulk_prices/preview', payload());
    rows.value = data?.rows || [];
    truncated.value = !!data?.truncated;
    maxRows.value = data?.max_rows || 0;
    selectedKeys.value = changeable.value.map(r => r.key);
    previewed.value = true;
    stale.value = false;
  } catch (e) {
    showErrors(e);
  } finally {
    previewing.value = false;
  }
}

function confirmApply() {
  Modal.confirm({
    title: t('Bulk_Price_Update'),
    content: t('Bulk_Apply_Confirm', { n: selectedKeys.value.length }),
    okText: t('Bulk_Apply_N', { n: selectedKeys.value.length }),
    cancelText: t('Cancel'),
    onOk: apply,
  });
}

async function apply() {
  applying.value = true;
  try {
    const data = await http.post('product_tools/bulk_prices/apply', { ...payload(), keys: selectedKeys.value });
    message.success(t('Bulk_Applied', { n: data?.updated ?? 0 }));
    (data?.rejected || []).slice(0, 5).forEach(r => message.warning(`${r.name}: ${r.error}`));
    if ((data?.rejected || []).length > 5) message.warning(t('Bulk_Rejected_N', { n: data.rejected.length }));
    emit('applied');
    emit('update:open', false);
  } catch (e) {
    showErrors(e);
  } finally {
    applying.value = false;
  }
}
</script>

<style scoped>
.bp-hint { margin: 0 0 12px; color: rgba(0, 0, 0, 0.55); }
.bp-change { display: flex; flex-wrap: wrap; gap: 8px; }
.bp-sub { color: rgba(0, 0, 0, 0.45); font-size: 12px; }
.bp-warn { color: #d48806; font-size: 13px; }
.bp-summary { margin-bottom: 8px; font-weight: 500; }
.bp-old { color: rgba(0, 0, 0, 0.45); text-decoration: line-through; }
.bp-error { white-space: normal; }
.bp-footer { display: flex; justify-content: flex-end; gap: 8px; margin-top: 12px; }
</style>
