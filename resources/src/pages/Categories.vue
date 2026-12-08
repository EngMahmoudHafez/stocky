<template>
  <div class="page">
    <PageHeader :title="$t('Categories')" :breadcrumb="[$t('Products'), $t('Categories')]">
      <template #actions>
        <a-button type="primary" @click="openCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('Add') }}
        </a-button>
      </template>
    </PageHeader>

    <DataTable :crud="crud" :columns="columns" selectable>
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'icon'">
          <i v-if="record.icon" :class="record.icon" style="font-size: 18px"></i>
          <span v-else class="text-muted">—</span>
        </template>
        <template v-else-if="column.key === 'actions'">
          <a-space>
            <a-tooltip :title="$t('Edit')">
              <a-button type="text" size="small" :loading="loadingId === record.id" @click="openEdit(record)">
                <template #icon><EditOutlined style="color: #52c41a" /></template>
              </a-button>
            </a-tooltip>
            <a-tooltip :title="$t('Del')">
              <a-button type="text" size="small" danger @click="crud.remove(record)">
                <template #icon><DeleteOutlined /></template>
              </a-button>
            </a-tooltip>
          </a-space>
        </template>
        <template v-else-if="column.key === 'size_guide'">{{ record.size_guide?.name || '—' }}</template>
        <template v-else-if="column.key === 'template'">
          <span v-if="templateSummary(record)">{{ templateSummary(record) }}</span>
          <span v-else class="text-muted">—</span>
        </template>
      </template>
    </DataTable>

    <a-modal
      v-model:open="modalOpen"
      :title="editMode ? $t('Edit') : $t('Add')"
      :confirm-loading="submitting"
      :ok-text="$t('Submit')"
      :cancel-text="$t('Delete_cancelButtonText')"
      @ok="submit"
    >
      <a-form ref="formRef" :model="form" :rules="rules" layout="vertical" style="margin-top: 8px">
        <a-form-item :label="$t('Codecategorie')" name="code">
          <a-input v-model:value="form.code" />
        </a-form-item>
        <a-form-item :label="$t('Namecategorie')" name="name">
          <a-input v-model:value="form.name" />
        </a-form-item>
        <a-form-item :label="guideLabel">
          <a-select v-model:value="form.size_guide_id" :options="sizeGuides" allow-clear show-search option-filter-prop="label" />
        </a-form-item>
        <template v-if="attributes.length">
          <a-form-item :label="labels.axes" :extra="labels.axesHelp">
            <a-select
              v-model:value="form.axes" mode="multiple" show-search option-filter-prop="label"
              :options="attributeOptions(form.specs, form.axes)" :placeholder="labels.none"
            />
          </a-form-item>
          <a-form-item :label="labels.specs" :extra="labels.specsHelp">
            <a-select
              v-model:value="form.specs" mode="multiple" show-search option-filter-prop="label"
              :options="attributeOptions(form.axes)" :placeholder="labels.none"
            />
          </a-form-item>
          <router-link to="/product-attributes" class="manage-link">{{ labels.manage }}</router-link>
        </template>
        <a-form-item :label="$t('Icon')" name="icon">
          <a-select v-model:value="form.icon" show-search allow-clear :options="iconOptions" :filter-option="filterIcon">
            <template #option="{ value, label }">
              <span><i v-if="value" :class="value" style="margin-right: 8px"></i>{{ label }}</span>
            </template>
          </a-select>
        </a-form-item>
      </a-form>
    </a-modal>
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { message } from 'ant-design-vue';
import { useI18n } from 'vue-i18n';
import { PlusOutlined, EditOutlined, DeleteOutlined } from '@ant-design/icons-vue';
import PageHeader from '../components/PageHeader.vue';
import DataTable from '../components/DataTable.vue';
import { useCrudTable } from '../composables/useCrudTable';
import { BOOTSTRAP_ICONS } from '../config/bootstrapIcons';
// Icon font for the stored category icon classes ("bi bi-bag"). This page is
// the only place that renders them, so the ~100 kB stylesheet loads with it
// instead of with every admin page.
import 'bootstrap-icons/font/bootstrap-icons.css';
import http from '../lib/http';
import { apiError } from '../lib/apiError';

const { t, locale } = useI18n();
const crud = useCrudTable('categories', { rowsKey: 'categories' });
const guideLabel = computed(() => locale.value === 'ar' ? 'دليل المقاسات الافتراضي' : 'Default size guide');
const sizeGuides = computed(() => (crud.payload.value?.size_guides || []).map(guide => ({ value: guide.id, label: guide.name })));


/* Category template: attributes a new product here varies by, and its specs. */
const MAX_AXES = 3;
const labels = computed(() => locale.value === 'ar' ? {
  template: 'قالب المنتج', axes: 'خصائص المتغيرات', specs: 'المواصفات', none: 'من غير',
  axesHelp: 'المنتج الجديد في التصنيف ده بيتعمل على الخصائص دي، زي اللون والمقاس. لحد ٣.',
  specsHelp: 'مواصفات بتتضاف فاضية للمنتج الجديد عشان تملاها، زي الخامة أو بلد المنشأ. تعديل القالب مبيغيرش المنتجات الموجودة.',
  manage: 'إدارة الخصائص',
} : {
  template: 'Product template', axes: 'Variant attributes', specs: 'Specs', none: 'None',
  axesHelp: 'New products in this category vary by these, like colour and size. Up to 3.',
  specsHelp: 'Added empty to new products for you to fill in, like material or country of origin. Changing the template does not change existing products.',
  manage: 'Manage attributes',
});
const attributes = computed(() => crud.payload.value?.catalog_attributes || []);
const attributeName = a => (locale.value === 'en' && a.name_en) || a.name;
function attributeOptions(exclude = [], current = null) {
  const taken = new Set(exclude);
  return attributes.value.filter(a => !taken.has(a.id)).map(a => ({
    value: a.id, label: attributeName(a),
    disabled: current !== null && current.length >= MAX_AXES && !current.includes(a.id),
  }));
}
function templateSummary(record) {
  const byId = new Map(attributes.value.map(a => [a.id, attributeName(a)]));
  const names = ids => (ids || []).map(id => byId.get(id)).filter(Boolean).join(locale.value === 'ar' ? '، ' : ', ');
  return [names(record.template?.axes), names(record.template?.specs)].filter(Boolean).join(' · ');
}

const columns = computed(() => [
  { title: t('Codecategorie'), dataIndex: 'code', key: 'code', sorter: true },
  { title: t('Namecategorie'), dataIndex: 'name', key: 'name', sorter: true },
  ...(attributes.value.length ? [{ title: labels.value.template, key: 'template' }] : []),
  { title: guideLabel.value, key: 'size_guide' },
  { title: t('Icon'), key: 'icon', width: 90 },
  { title: t('Action'), key: 'actions', width: 110, align: 'center' },
]);

// Same curated Bootstrap Icons list as the legacy page; the stored value is the
// full class name (e.g. "bi bi-bag"), rendered by bootstrap-icons CSS.
const iconOptions = computed(() => [
  { value: '', label: 'None' },
  ...BOOTSTRAP_ICONS.map(n => ({ value: `bi bi-${n}`, label: n.replace(/-/g, ' ') })),
]);

function filterIcon(input, option) {
  return String(option.label).toLowerCase().includes(String(input).toLowerCase());
}

/* ---------------------------------------------------------- create / edit */
const modalOpen = ref(false);
const editMode = ref(false);
const submitting = ref(false);
const loadingId = ref(null);
const formRef = ref();
const emptyForm = () => ({ id: null, name: '', code: '', icon: '', size_guide_id: undefined, axes: [], specs: [] });
const form = ref(emptyForm());

const rules = computed(() => ({
  name: [{ required: true, message: t('Field_is_required') }],
  code: [{ required: true, message: t('Field_is_required') }],
}));

function openCreate() {
  editMode.value = false;
  form.value = emptyForm();
  modalOpen.value = true;
}

// The list response omits `code`, so the legacy page refetches the record.
async function openEdit(record) {
  loadingId.value = record.id;
  try {
    const data = await crud.getRecord(record.id);
    form.value = {
      id: data.id,
      name: data.name || '',
      code: data.code || '',
      icon: data.icon || '',
      size_guide_id: data.size_guide_id ?? undefined,
      axes: data.template?.axes || [],
      specs: data.template?.specs || [],
    };
    editMode.value = true;
    modalOpen.value = true;
  } catch (e) {
    message.error(apiError(e));
  } finally {
    loadingId.value = null;
  }
}

async function submit() {
  try {
    await formRef.value.validate();
  } catch (e) {
    return;
  }
  submitting.value = true;
  const body = {
    name: form.value.name,
    code: form.value.code,
    icon: form.value.icon || '',
    size_guide_id: form.value.size_guide_id ?? null,
    ...(attributes.value.length ? { axes: form.value.axes, specs: form.value.specs } : {}),
  };
  try {
    if (editMode.value) {
      await http.put(`categories/${form.value.id}`, body);
      message.success(t('Successfully_Updated'));
    } else {
      await http.post('categories', body);
      message.success(t('Successfully_Created'));
    }
    modalOpen.value = false;
    crud.fetchRows();
  } catch (e) {
    message.error(apiError(e));
  } finally {
    submitting.value = false;
  }
}

onMounted(crud.fetchRows);
</script>

<style scoped>
.manage-link { display: inline-block; margin: -16px 0 16px; font-size: 12px; }
</style>
