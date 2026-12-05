<template>
  <div class="page">
    <PageHeader :title="$t('Store_back_in_stock_requests')" :breadcrumb="[$t('Store'), $t('Store_back_in_stock_requests')]">
      <template #extra>
        <a-button :loading="loading" @click="load">{{ $t('Refresh') }}</a-button>
      </template>
    </PageHeader>

    <a-alert type="info" show-icon :message="$t('Store_back_in_stock_help')" style="margin-bottom: 16px" />

    <a-card size="small" :body-style="{ padding: 0 }">
      <a-table
        :columns="columns" :data-source="rows" :loading="loading"
        row-key="product_id" size="small" :pagination="{ pageSize: 50 }"
        :scroll="{ x: 'max-content' }"
      >
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'waiting'">
            <a-tag :color="record.waiting > 0 ? 'orange' : 'default'">{{ record.waiting }}</a-tag>
          </template>
        </template>
      </a-table>
    </a-card>
  </div>
</template>

<script setup>
/**
 * Phase 4 – W2-C: "notify me when available" requests per product —
 * GET store/stock-notify-requests → {data: [{product_id, name, code,
 * waiting, notified, last_request_at}]}. Emails go out hourly from the
 * scheduler once the item is back in stock.
 */
import { ref, computed, onMounted } from 'vue';
import { message } from 'ant-design-vue';
import { useI18n } from 'vue-i18n';
import PageHeader from '../../components/PageHeader.vue';
import http from '../../lib/http';
import { apiError } from '../../lib/apiError';

const { t } = useI18n();
const rows = ref([]);
const loading = ref(false);

const columns = computed(() => [
  { title: t('Product'), dataIndex: 'name', key: 'name' },
  { title: t('Code'), dataIndex: 'code', key: 'code' },
  { title: t('Store_waiting_customers'), key: 'waiting', align: 'center', sorter: (a, b) => a.waiting - b.waiting },
  { title: t('Store_notified_customers'), dataIndex: 'notified', key: 'notified', align: 'center' },
  { title: t('Store_last_request'), dataIndex: 'last_request_at', key: 'last_request_at' },
]);

async function load() {
  loading.value = true;
  try {
    const res = await http.get('store/stock-notify-requests');
    rows.value = Array.isArray(res?.data) ? res.data : [];
  } catch (e) {
    message.error(apiError(e));
  } finally {
    loading.value = false;
  }
}

onMounted(load);
</script>
