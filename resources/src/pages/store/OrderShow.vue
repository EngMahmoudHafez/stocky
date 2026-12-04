<template>
  <div class="page">
    <PageHeader :title="code || $t('Order')" :breadcrumb="[$t('Store'), $t('Online_Orders'), code || '']">
      <template #extra>
        <a-space wrap>
          <a-tooltip v-if="order.is_flagged" :title="order.flag_reason">
            <a-tag color="error"><FlagOutlined /> {{ $t('Flagged') }}</a-tag>
          </a-tooltip>
          <a-tag :color="statusColor(order.status)">{{ $t(statusKey(order.status)) }}</a-tag>
          <a-tag v-if="order.has_preorder_items" color="warning">{{ $t('HasPreorderItems') }}</a-tag>
          <a-tag v-if="order.is_guest" color="purple">{{ $t('Store_guest_order') }}</a-tag>
          <a-button v-if="order.whatsapp_confirm_url" :href="order.whatsapp_confirm_url" target="_blank" rel="noopener">
            <template #icon><WhatsAppOutlined /></template>
            {{ $t('Store_confirm_on_whatsapp') }}
          </a-button>
          <a-button v-if="order.status === 'confirmed'" :loading="actionBusy" @click="changeStatus('shipped')">
            {{ $t('Mark_Shipped') }}
          </a-button>
          <a-button v-if="order.status === 'shipped'" :loading="actionBusy" @click="changeStatus('delivered')">
            {{ $t('Mark_Delivered') }}
          </a-button>
          <a-button @click="downloadInvoice">
            <template #icon><FilePdfOutlined /></template>
            {{ $t('Download_Invoice') }}
          </a-button>
        </a-space>
      </template>
    </PageHeader>

    <div v-if="loading" style="display: flex; justify-content: center; padding: 96px 0">
      <a-spin size="large" />
    </div>

    <a-row v-else :gutter="[16, 16]">
      <a-col :xs="24" :lg="14">
        <a-card size="small" :title="$t('Items')" :body-style="{ padding: 0 }">
          <a-table
            :columns="itemColumns" :data-source="order.items"
            :pagination="false" size="small" row-key="id"
            :scroll="{ x: 'max-content' }"
          >
            <template #bodyCell="{ column, record }">
              <template v-if="column.key === 'name'">
                {{ record.name }}
                <a-tag v-if="record.is_preorder" color="warning">{{ $t('PreOrder') }}</a-tag>
              </template>
              <template v-else-if="column.key === 'price'">{{ currency(record.price) }}</template>
              <template v-else-if="column.key === 'total'">{{ currency(record.price * record.qty) }}</template>
            </template>
          </a-table>
        </a-card>
      </a-col>

      <a-col :xs="24" :lg="10">
        <a-card size="small" :title="$t('Customer')" style="margin-bottom: 16px">
          <div class="muted">{{ order.customer_name }}</div>
          <div class="muted">{{ order.customer_email }}</div>
          <div class="muted">{{ order.customer_phone }}</div>
        </a-card>

        <a-card size="small" :title="$t('Shipping')" style="margin-bottom: 16px">
          <div class="muted">{{ order.customer_phone || '-' }}</div>
          <div class="muted">{{ order.customer_address || '-' }}</div>
        </a-card>

        <!-- Phase 4 – W2-C: carrier + tracking number -->
        <a-card size="small" :title="$t('Store_shipment_tracking')" style="margin-bottom: 16px">
          <template v-if="canManage && order.status !== 'cancelled'">
            <a-form layout="vertical">
              <a-form-item :label="$t('Store_carrier')" style="margin-bottom: 8px">
                <a-auto-complete
                  v-model:value="tracking.carrier_name"
                  :options="carrierOptions"
                  :filter-option="(input, opt) => String(opt.value).toLowerCase().includes(String(input).toLowerCase())"
                  allow-clear
                />
              </a-form-item>
              <a-form-item :label="$t('Store_tracking_number')" style="margin-bottom: 8px">
                <a-input v-model:value="tracking.tracking_number" dir="ltr" :maxlength="100" allow-clear />
              </a-form-item>
              <a-space wrap>
                <a-button :loading="trackingBusy" @click="saveTracking(false)">{{ $t('Save') }}</a-button>
                <a-button v-if="order.status === 'confirmed'" type="primary" :loading="trackingBusy" @click="saveTracking(true)">
                  {{ $t('Store_save_and_mark_shipped') }}
                </a-button>
              </a-space>
            </a-form>
          </template>
          <template v-else>
            <div class="line"><span class="muted">{{ $t('Store_carrier') }}</span><span>{{ order.carrier_name || '-' }}</span></div>
            <div class="line"><span class="muted">{{ $t('Store_tracking_number') }}</span><span dir="ltr">{{ order.tracking_number || '-' }}</span></div>
          </template>
          <div v-if="order.tracking_url" style="margin-top: 8px">
            <a :href="order.tracking_url" target="_blank" rel="noopener nofollow">{{ $t('Store_track_shipment') }}</a>
          </div>
        </a-card>

        <a-card size="small" :title="$t('warehouse')" style="margin-bottom: 16px">
          <div class="muted">{{ order.warehouse_name || '-' }}</div>
        </a-card>

        <a-card size="small" :title="$t('Payment')" style="margin-bottom: 16px">
          <div class="line">
            <span class="muted">{{ $t('Method') }}</span>
            <a-tag :color="paymentMethodColor(order.payment_method)">{{ paymentMethodLabel(order.payment_method) }}</a-tag>
          </div>
          <div class="line">
            <span class="muted">{{ $t('Status') }}</span>
            <a-tag :color="order.payment_status === 'paid' ? 'success' : 'warning'">{{ $t(statusKey(order.payment_status || 'pending')) }}</a-tag>
          </div>
        </a-card>

        <a-card size="small" :title="$t('Summary')">
          <div class="line"><span>{{ $t('Subtotal') }}</span><strong>{{ currency(order.subtotal) }}</strong></div>
          <div v-if="Number(order.shipping || 0) > 0" class="line">
            <span>{{ $t('Shipping') }}</span><strong>{{ currency(order.shipping || 0) }}</strong>
          </div>
          <div v-if="Number(order.discount || 0) > 0" class="line">
            <span>{{ $t('Discount') }}</span><strong>-{{ currency(order.discount || 0) }}</strong>
          </div>
          <a-divider style="margin: 8px 0" />
          <div class="line"><span>{{ $t('Total') }}</span><strong>{{ currency(order.total) }}</strong></div>
        </a-card>
      </a-col>
    </a-row>
  </div>
</template>

<script setup>
/**
 * Online order details — GET store/orders/{id} (flat order object with
 * items). Fulfilment transitions PATCH store/orders/{id} {status}; invoice
 * blob GET store/orders/{id}/invoice.
 */
import { ref, computed, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import { message } from 'ant-design-vue';
import { useI18n } from 'vue-i18n';
import { FlagOutlined, FilePdfOutlined, WhatsAppOutlined } from '@ant-design/icons-vue';
import PageHeader from '../../components/PageHeader.vue';
import { useAuthStore } from '../../stores/auth';
import http from '../../lib/http';
import { apiError } from '../../lib/apiError';

const { t } = useI18n();
const route = useRoute();
const auth = useAuthStore();

const id = route.params.id;
const loading = ref(true);
const actionBusy = ref(false);
const order = ref({ items: [], status: 'pending' });
const code = ref('');
const tracking = ref({ carrier_name: '', tracking_number: '' });
const trackingBusy = ref(false);
const canManage = computed(() => auth.can('store_orders_manage'));
const carrierOptions = computed(() => (order.value.carriers || []).map(c => ({ value: c.name })));

const itemColumns = computed(() => [
  { title: t('ProductName'), key: 'name' },
  { title: t('Qty'), dataIndex: 'qty', key: 'qty', align: 'center' },
  { title: t('Price'), key: 'price', align: 'right' },
  { title: t('Total'), key: 'total', align: 'right' },
]);

function currency(n) {
  const c = auth.currency;
  try {
    return new Intl.NumberFormat(undefined, { style: 'currency', currency: c }).format(n || 0);
  } catch (e) {
    return `${c} ${Number(n || 0).toFixed(2)}`;
  }
}
function statusColor(s) {
  return { pending: 'warning', confirmed: 'success', shipped: 'cyan', delivered: 'blue', cancelled: 'error' }[s] || 'default';
}
function paymentMethodLabel(m) {
  return { credit_card: t('CreditCard'), paypal: 'PayPal', paystack: 'Paystack', flutterwave: 'Flutterwave', razorpay: 'Razorpay', mobile_money: t('MobileMoney'), cod: t('CashOnDelivery') }[m] || m || 'N/A';
}
function paymentMethodColor(m) {
  return { credit_card: 'blue', paypal: 'geekblue', paystack: 'cyan', flutterwave: 'orange', razorpay: 'blue', mobile_money: 'cyan', cod: 'default' }[m] || 'default';
}

// Order / payment status -> its translation key ('shipped' -> 'Shipped').
function statusKey(s) {
  const v = String(s || '');
  return v.charAt(0).toUpperCase() + v.slice(1);
}

async function changeStatus(status) {
  actionBusy.value = true;
  try {
    await http.patch(`store/orders/${id}`, { status });
    order.value.status = status;
    message.success(t('Status_updated'));
  } catch (e) {
    message.error(e?.data?.error || t('Failed'));
  } finally {
    actionBusy.value = false;
  }
}
async function saveTracking(ship) {
  trackingBusy.value = true;
  try {
    const res = await http.patch(`store/orders/${id}/tracking`, {
      carrier_name: tracking.value.carrier_name || null,
      tracking_number: tracking.value.tracking_number || null,
      ship: !!ship,
    });
    Object.assign(order.value, {
      status: res.status,
      carrier_name: res.carrier_name,
      tracking_number: res.tracking_number,
      tracking_url: res.tracking_url,
      shipped_at: res.shipped_at,
    });
    message.success(ship ? t('Status_updated') : t('Successfully_Updated'));
  } catch (e) {
    message.error(apiError(e));
  } finally {
    trackingBusy.value = false;
  }
}
async function downloadInvoice() {
  try {
    await http.download(`store/orders/${id}/invoice`, `invoice-${code.value || id}.pdf`);
  } catch (e) {
    message.error(t('Failed'));
  }
}

onMounted(async () => {
  try {
    const data = await http.get(`store/orders/${id}`);
    order.value = data || { items: [], status: 'pending' };
    code.value = data && (data.code || `#${data.id}`);
    tracking.value = { carrier_name: data?.carrier_name || '', tracking_number: data?.tracking_number || '' };
  } finally {
    loading.value = false;
  }
});
</script>

<style scoped>
.muted {
  color: rgba(0, 0, 0, 0.55);
}
.line {
  display: flex;
  justify-content: space-between;
  margin-bottom: 6px;
}
</style>
