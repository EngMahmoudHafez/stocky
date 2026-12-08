<template>
  <div class="page">
    <PageHeader :title="$t('Product_Attributes')" :breadcrumb="[$t('Products'), $t('Product_Attributes')]">
      <template #actions>
        <a-button v-if="canEdit" type="primary" @click="openCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('Add') }}
        </a-button>
      </template>
    </PageHeader>

    <a-alert type="info" show-icon class="pa-hint" :message="$t('Product_Attributes_Hint')" />

    <a-table
      :columns="columns" :data-source="rows" :loading="loading" :pagination="false" row-key="id" size="middle"
      :locale="{ emptyText: $t('Product_Attributes_Empty') }"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'name'">
          <div class="pa-name">
            <strong>{{ label(record) }}</strong>
            <a-tag v-if="record.built_in" color="blue">{{ $t('Product_Attribute_BuiltIn') }}</a-tag>
            <span v-if="record.unit" class="pa-muted">({{ record.unit }})</span>
          </div>
        </template>
        <template v-else-if="column.key === 'type'">
          {{ record.type === 'color' ? $t('Product_Attribute_Type_Color') : $t('Product_Attribute_Type_Select') }}
        </template>
        <template v-else-if="column.key === 'values'">
          <div class="pa-values">
            <span v-for="v in record.values.slice(0, 12)" :key="v.id" class="pa-chip">
              <span v-if="record.type === 'color'" class="pa-dot" :style="{ background: v.hex || 'transparent' }" />
              {{ valueLabel(v) }}
            </span>
            <span v-if="record.values.length > 12" class="pa-muted">+{{ record.values.length - 12 }}</span>
            <span v-if="!record.values.length" class="pa-muted">{{ $t('Product_Attribute_No_Values') }}</span>
          </div>
        </template>
        <template v-else-if="column.key === 'products'">
          <bdi>{{ record.products_count }}</bdi>
        </template>
        <template v-else-if="column.key === 'actions'">
          <a-space v-if="canEdit">
            <a-tooltip :title="$t('Edit')">
              <a-button type="text" size="small" @click="openEdit(record)">
                <template #icon><EditOutlined style="color: #52c41a" /></template>
              </a-button>
            </a-tooltip>
            <a-tooltip v-if="!record.built_in" :title="$t('Del')">
              <a-popconfirm :title="$t('Product_Attribute_Delete_Confirm')" :ok-text="$t('Del')" :cancel-text="$t('Delete_cancelButtonText')" @confirm="remove(record)">
                <a-button type="text" size="small" danger :disabled="record.products_count > 0">
                  <template #icon><DeleteOutlined /></template>
                </a-button>
              </a-popconfirm>
            </a-tooltip>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-modal
      v-model:open="modalOpen" :title="form.id ? $t('Edit') : $t('Add')" :confirm-loading="submitting"
      :ok-text="$t('Submit')" :cancel-text="$t('Delete_cancelButtonText')" width="640px" @ok="submit"
    >
      <a-form layout="vertical" class="pa-form">
        <a-row :gutter="12">
          <a-col :xs="24" :sm="12">
            <a-form-item :label="$t('Product_Attribute_Name')" required>
              <a-input v-model:value="form.name" :maxlength="100" :placeholder="$t('Product_Attribute_Name_Placeholder')" />
            </a-form-item>
          </a-col>
          <a-col :xs="24" :sm="12">
            <a-form-item :label="$t('Product_Attribute_Name_En')">
              <a-input v-model:value="form.name_en" :maxlength="100" dir="ltr" />
            </a-form-item>
          </a-col>
          <a-col :xs="24" :sm="12">
            <a-form-item :label="$t('Product_Attribute_Type')">
              <a-radio-group v-model:value="form.type" :disabled="form.built_in" button-style="solid">
                <a-radio-button value="select">{{ $t('Product_Attribute_Type_Select') }}</a-radio-button>
                <a-radio-button value="color">{{ $t('Product_Attribute_Type_Color') }}</a-radio-button>
              </a-radio-group>
            </a-form-item>
          </a-col>
          <a-col :xs="24" :sm="12">
            <a-form-item :label="$t('Product_Attribute_Unit')" :extra="$t('Product_Attribute_Unit_Hint')">
              <a-input v-model:value="form.unit" :maxlength="30" />
            </a-form-item>
          </a-col>
        </a-row>
        <a-form-item>
          <a-checkbox v-model:checked="form.is_filterable">{{ $t('Product_Attribute_Filterable') }}</a-checkbox>
        </a-form-item>

        <div class="pa-values-head">
          <strong>{{ $t('Product_Attribute_Values') }}</strong>
          <span class="pa-muted">{{ $t('Product_Attribute_Values_Hint') }}</span>
        </div>
        <div v-for="(v, i) in form.values" :key="v.key" class="pa-value-row">
          <input v-if="form.type === 'color'" v-model="v.hex" type="color" class="pa-color" :aria-label="$t('Product_Attribute_Type_Color')" />
          <a-input v-model:value="v.value" :maxlength="100" :placeholder="$t('Product_Attribute_Value')" />
          <a-input v-model:value="v.value_en" :maxlength="100" dir="ltr" placeholder="English" />
          <a-tooltip v-if="v.variants_count" :title="$t('Product_Attribute_Value_Used')">
            <a-tag><bdi>{{ v.variants_count }}</bdi></a-tag>
          </a-tooltip>
          <a-button type="text" size="small" :disabled="i === 0" :aria-label="$t('Move_Up')" @click="move(i, -1)"><ArrowUpOutlined /></a-button>
          <a-button type="text" size="small" danger :disabled="v.variants_count > 0" :aria-label="$t('Del')" @click="form.values.splice(i, 1)"><DeleteOutlined /></a-button>
        </div>
        <a-input
          v-model:value="newValue" class="pa-add" :maxlength="100" :placeholder="$t('Product_Attribute_Add_Value')"
          @press-enter.prevent="addValue"
        >
          <template #suffix><a-button type="link" size="small" @click="addValue"><PlusOutlined /></a-button></template>
        </a-input>
      </a-form>
    </a-modal>
  </div>
</template>

<script setup>
/**
 * Product attributes (خصائص المنتجات): the shop defines what its products
 * vary by — «اللون», «المقاس», «السعة», «النكهة» … — and the values. The
 * product form picks up to three of them as variant axes; values typed there
 * for the first time are added here automatically.
 */
import { ref, computed, onMounted } from 'vue';
import { message } from 'ant-design-vue';
import { useI18n } from 'vue-i18n';
import { PlusOutlined, EditOutlined, DeleteOutlined, ArrowUpOutlined } from '@ant-design/icons-vue';
import PageHeader from '../components/PageHeader.vue';
import http from '../lib/http';
import { apiError } from '../lib/apiError';
import { useAuthStore } from '../stores/auth';

const { t, locale } = useI18n();
const auth = useAuthStore();
const canEdit = computed(() => auth.can('products_edit'));

const rows = ref([]);
const loading = ref(false);

const columns = computed(() => [
  { title: t('Product_Attribute_Name'), key: 'name', width: 220 },
  { title: t('Product_Attribute_Type'), key: 'type', width: 110 },
  { title: t('Product_Attribute_Values'), key: 'values' },
  { title: t('Product_Attribute_Products'), key: 'products', width: 90, align: 'center' },
  { title: t('Action'), key: 'actions', width: 100, align: 'center' },
]);

const label = (a) => (locale.value === 'en' && a.name_en) || a.name;
const valueLabel = (v) => (locale.value === 'en' && v.value_en) || v.value;

async function load() {
  loading.value = true;
  try {
    const data = await http.get('catalog_attributes');
    rows.value = data?.attributes || [];
  } catch (e) {
    message.error(apiError(e));
  } finally {
    loading.value = false;
  }
}

/* ------------------------------------------------------------ add / edit */
const modalOpen = ref(false);
const submitting = ref(false);
const newValue = ref('');
let keySeq = 0;
const blank = () => ({ id: null, built_in: false, name: '', name_en: '', type: 'select', unit: '', is_filterable: true, values: [] });
const form = ref(blank());

function openCreate() {
  form.value = blank();
  newValue.value = '';
  modalOpen.value = true;
}

function openEdit(record) {
  form.value = {
    id: record.id, built_in: record.built_in, name: record.name, name_en: record.name_en || '', type: record.type,
    unit: record.unit || '', is_filterable: !!record.is_filterable,
    values: record.values.map(v => ({ ...v, key: ++keySeq, hex: v.hex || '#cccccc', value_en: v.value_en || '' })),
  };
  newValue.value = '';
  modalOpen.value = true;
}

function addValue() {
  // Several values at once: «S، M، L» or one per line.
  const parts = newValue.value.split(/[,،\n]/).map(s => s.trim()).filter(Boolean);
  for (const value of parts) {
    if (!form.value.values.some(v => v.value.trim().toLowerCase() === value.toLowerCase())) {
      form.value.values.push({ id: null, key: ++keySeq, value, value_en: '', hex: '#cccccc', variants_count: 0 });
    }
  }
  newValue.value = '';
}

function move(i, step) {
  const list = form.value.values;
  [list[i + step], list[i]] = [list[i], list[i + step]];
}

async function submit() {
  if (newValue.value.trim()) addValue();
  if (!form.value.name.trim()) {
    message.error(t('Product_Attribute_Name_Required'));
    return;
  }
  submitting.value = true;
  const body = {
    name: form.value.name, name_en: form.value.name_en, type: form.value.type, unit: form.value.unit,
    is_filterable: form.value.is_filterable,
    values: form.value.values.map(v => ({
      id: v.id, value: v.value, value_en: v.value_en,
      hex: form.value.type === 'color' && v.hex !== '#cccccc' ? v.hex : null,
    })),
  };
  try {
    if (form.value.id) {
      await http.put(`catalog_attributes/${form.value.id}`, body);
      message.success(t('Successfully_Updated'));
    } else {
      await http.post('catalog_attributes', body);
      message.success(t('Successfully_Created'));
    }
    modalOpen.value = false;
    load();
  } catch (e) {
    message.error(apiError(e));
  } finally {
    submitting.value = false;
  }
}

async function remove(record) {
  try {
    await http.delete(`catalog_attributes/${record.id}`);
    message.success(t('Deleted_in_successfully'));
    load();
  } catch (e) {
    message.error(apiError(e));
  }
}

onMounted(load);
</script>

<style scoped>
.pa-hint { margin-bottom: 12px; }
.pa-name { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.pa-muted { color: var(--ant-color-text-tertiary, #8c8c8c); font-size: 12px; }
.pa-values { display: flex; flex-wrap: wrap; gap: 4px; align-items: center; }
.pa-chip {
  display: inline-flex; align-items: center; gap: 4px; padding: 1px 8px; border-radius: 999px;
  background: var(--ant-color-fill-tertiary, #f5f5f5); font-size: 12px;
}
.pa-dot { width: 10px; height: 10px; border-radius: 50%; border: 1px solid rgba(0, 0, 0, 0.15); }
.pa-values-head { display: flex; align-items: baseline; gap: 8px; margin: 4px 0 8px; flex-wrap: wrap; }
.pa-value-row { display: flex; align-items: center; gap: 6px; margin-bottom: 6px; }
.pa-color { width: 34px; height: 30px; padding: 0; border: 1px solid #d9d9d9; border-radius: 6px; background: none; cursor: pointer; flex: none; }
.pa-add { margin-top: 4px; }
</style>
