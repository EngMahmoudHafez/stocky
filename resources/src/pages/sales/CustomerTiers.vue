<template>
  <!-- Phase 4 – W2-A: customer price tiers (شرائح الأسعار). -->
  <div>
    <PageHeader :title="$t('Customer_tiers')" :breadcrumb="[$t('Settings'), $t('Customer_tiers')]">
      <template #extra>
        <a-button type="primary" @click="openForm(null)">
          <template #icon><PlusOutlined /></template>
          {{ $t('Add') }}
        </a-button>
      </template>
    </PageHeader>

    <a-alert type="info" show-icon style="margin-bottom: 16px" :message="$t('Customer_tiers_hint')" />
    <p class="tiers-more">{{ moreHint }}</p>

    <a-card size="small">
      <a-table :data-source="tiers" :columns="columns" :loading="loading" row-key="id" :pagination="false" size="middle">
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'price_type'">
            {{ record.price_type === 'wholesale' ? $t('Wholesale Price') : $t('Retail Price') }}
          </template>
          <template v-else-if="column.key === 'discount_pct'">
            {{ Number(record.discount_pct) > 0 ? `−${Number(record.discount_pct)}%` : '—' }}
          </template>
          <template v-else-if="column.key === 'is_active'">
            <a-tag :color="record.is_active ? 'green' : 'default'">{{ record.is_active ? $t('Active') : $t('Inactive') }}</a-tag>
          </template>
          <template v-else-if="column.key === 'actions'">
            <a-space>
              <a-button size="small" @click="openForm(record)"><template #icon><EditOutlined /></template></a-button>
              <a-popconfirm :title="$t('Customer_tier_delete_confirm')" @confirm="remove(record)">
                <a-button size="small" danger><template #icon><DeleteOutlined /></template></a-button>
              </a-popconfirm>
            </a-space>
          </template>
        </template>
      </a-table>
    </a-card>

    <a-modal v-model:open="formOpen" :title="editing ? $t('Edit') : $t('Add')" :confirm-loading="saving" @ok="save">
      <a-form layout="vertical">
        <a-form-item :label="$t('Name')" required>
          <a-input v-model:value="form.name" :maxlength="100" />
        </a-form-item>
        <a-form-item :label="$t('Customer_tier_base')" required>
          <a-radio-group v-model:value="form.price_type">
            <a-radio value="retail">{{ $t('Retail Price') }}</a-radio>
            <a-radio value="wholesale">{{ $t('Wholesale Price') }}</a-radio>
          </a-radio-group>
        </a-form-item>
        <a-form-item :label="$t('Customer_tier_discount')" :extra="$t('Customer_tier_discount_hint')">
          <a-input-number v-model:value="form.discount_pct" :min="0" :max="100" :step="1" addon-after="%" style="width: 100%" />
        </a-form-item>
        <a-row :gutter="16">
          <a-col :span="12">
            <a-form-item :label="$t('Customer_tier_order')">
              <a-input-number v-model:value="form.sort_order" :min="0" style="width: 100%" />
            </a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item :label="$t('Active')">
              <a-switch v-model:checked="form.is_active" />
            </a-form-item>
          </a-col>
        </a-row>
      </a-form>
    </a-modal>
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { message } from 'ant-design-vue';
import { useI18n } from 'vue-i18n';
import { PlusOutlined, EditOutlined, DeleteOutlined } from '@ant-design/icons-vue';
import PageHeader from '../../components/PageHeader.vue';
import http from '../../lib/http';
import { apiError } from '../../lib/apiError';

const { t, locale } = useI18n();
// Price levels: where the per-item prices and branch levels are set.
const moreHint = computed(() => locale.value === 'ar'
  ? 'تقدر كمان تحط سعر خاص لكل شريحة في الصنف نفسه (فورم الصنف ← إعدادات إضافية ← أسعار الشرائح)، وتربط شريحة بفرع من شاشة المخازن عشان العملاء اللي ملهمش شريحة يشتروا بيها في الفرع ده.'
  : 'You can also give an item its own price per level (product form → More settings → Price levels), and link a level to a branch on the warehouses page so customers without a level buy at it there.');
const tiers = ref([]);
const loading = ref(false);
const formOpen = ref(false);
const saving = ref(false);
const editing = ref(null);
const blank = () => ({ name: '', price_type: 'retail', discount_pct: 0, sort_order: 0, is_active: true });
const form = ref(blank());

const columns = computed(() => [
  { title: t('Name'), dataIndex: 'name', key: 'name' },
  { title: t('Customer_tier_base'), key: 'price_type' },
  { title: t('Customer_tier_discount'), key: 'discount_pct' },
  { title: t('Customer_tier_clients'), dataIndex: 'clients_count', key: 'clients_count' },
  { title: t('Status'), key: 'is_active' },
  { title: t('Action'), key: 'actions', width: 110 },
]);

async function load() {
  loading.value = true;
  try {
    tiers.value = (await http.get('customer-tiers'))?.tiers || [];
  } catch (e) {
    message.error(apiError(e));
  } finally {
    loading.value = false;
  }
}

function openForm(tier) {
  editing.value = tier;
  form.value = tier ? { ...blank(), ...tier } : blank();
  formOpen.value = true;
}

async function save() {
  if (!String(form.value.name || '').trim()) {
    message.error(t('Field_is_required'));
    return;
  }
  saving.value = true;
  try {
    const body = { ...form.value, discount_pct: Number(form.value.discount_pct) || 0, is_active: !!form.value.is_active };
    const data = editing.value
      ? await http.put(`customer-tiers/${editing.value.id}`, body)
      : await http.post('customer-tiers', body);
    tiers.value = data?.tiers || tiers.value;
    formOpen.value = false;
    message.success(t(editing.value ? 'Successfully_Updated' : 'Successfully_Created'));
  } catch (e) {
    message.error(apiError(e));
  } finally {
    saving.value = false;
  }
}

async function remove(tier) {
  try {
    const data = await http.delete(`customer-tiers/${tier.id}`);
    tiers.value = data?.tiers || tiers.value.filter(x => x.id !== tier.id);
    message.success(t('Deleted_successfully'));
  } catch (e) {
    message.error(apiError(e));
  }
}

onMounted(load);
</script>

<style scoped>
.tiers-more { margin: -8px 0 16px; color: rgba(0, 0, 0, 0.55); font-size: 13px; }
</style>
