<template>
  <ReportPage
    :title="$t('Audit_Log')"
    :breadcrumb="[$t('Settings'), $t('Audit_Log')]"
    :crud="crud"
    :columns="columns"
    row-key="id"
    export-endpoint="audit-logs"
    :export-params="filterParams"
    :export-select="p => p?.logs || []"
  >
    <template #filters>
      <DateRangePicker v-model:value="range" allow-clear @change="crud.reload()" />
      <a-select
        v-model:value="userFilter"
        style="width: 180px"
        allow-clear
        show-search
        option-filter-prop="label"
        :placeholder="$t('Audit_user')"
        :options="userOptions"
        @change="crud.reload()"
      />
      <a-select
        v-model:value="actionFilter"
        style="width: 220px"
        allow-clear
        show-search
        option-filter-prop="label"
        :placeholder="$t('Audit_action')"
        :options="actionOptions"
        @change="crud.reload()"
      />
      <a-select
        v-model:value="warehouseFilter"
        style="width: 180px"
        allow-clear
        show-search
        option-filter-prop="label"
        :placeholder="$t('Audit_branch')"
        :options="warehouseOptions"
        @change="crud.reload()"
      />
      <a-input-search
        v-model:value="documentFilter"
        style="width: 200px"
        allow-clear
        :placeholder="$t('Audit_document')"
        @search="crud.reload()"
      />
    </template>

    <template #bodyCell="{ column, record }">
      <template v-if="column.key === 'created_at'">{{ dateTime(record.created_at) }}</template>
      <template v-else-if="column.key === 'action'">
        <a-tag :color="actionColor(record.action)" style="margin: 0">{{ actionLabel(record.action) }}</a-tag>
      </template>
      <template v-else-if="column.key === 'document'">
        <span v-if="record.ref">{{ record.ref }}</span>
        <a-typography-text v-else-if="record.subject_type" type="secondary">
          {{ record.subject_type }} #{{ record.subject_id }}
        </a-typography-text>
      </template>
      <template v-else-if="column.key === 'details'">
        <div class="audit-details">
          <div v-for="(line, i) in summaryLines(record)" :key="i" class="audit-line">{{ line }}</div>
          <a-popover v-if="hasPayload(record)" trigger="click" placement="bottomRight">
            <template #content>
              <pre class="audit-json">{{ payloadText(record) }}</pre>
            </template>
            <a>{{ $t('Audit_more') }}</a>
          </a-popover>
        </div>
      </template>
    </template>
  </ReportPage>
</template>

<script setup>
/**
 * Phase 4 – W2-A: «سجل العمليات». Read-only list of audit_logs
 * (GET /api/audit-logs) with filters by date, user, action, branch and
 * document; rows are written by App\Services\AuditLog on the server.
 */
import { ref, computed, onMounted } from 'vue';
import { useI18n } from 'vue-i18n';
import ReportPage from '../../components/ReportPage.vue';
import DateRangePicker from '../../components/DateRangePicker.vue';
import { useCrudTable } from '../../composables/useCrudTable';
import { useFormat } from '../../composables/useFormat';
import { t as tf } from '../../i18n';

const { t } = useI18n();
const { dateTime } = useFormat();

const range = ref(null);
const userFilter = ref(undefined);
const actionFilter = ref(undefined);
const warehouseFilter = ref(undefined);
const documentFilter = ref('');

const filterParams = () => ({
  ...(range.value?.[0] ? { from: range.value[0].format('YYYY-MM-DD') } : {}),
  ...(range.value?.[1] ? { to: range.value[1].format('YYYY-MM-DD') } : {}),
  ...(userFilter.value ? { user_id: userFilter.value } : {}),
  ...(actionFilter.value ? { action: actionFilter.value } : {}),
  ...(warehouseFilter.value ? { warehouse_id: warehouseFilter.value } : {}),
  ...(documentFilter.value ? { document: documentFilter.value } : {}),
});

const crud = useCrudTable('audit-logs', {
  limit: 25,
  params: filterParams,
  select: p => ({ rows: p?.logs || [], total: Number(p?.totalRows) || 0 }),
});

/** "sale.price_override" → key "Audit_sale_price_override" (falls back to the raw code). */
function actionLabel(action) {
  return tf('Audit_' + String(action || '').replace(/[^a-z0-9]+/gi, '_'), action);
}

function actionColor(action) {
  const a = String(action || '');
  if (a.endsWith('.delete') || a.includes('refused') || a.endsWith('.deactivate')) return 'red';
  if (a.includes('override') || a.includes('approved') || a.includes('bulk')) return 'orange';
  if (a.startsWith('exchange') || a.startsWith('sale_return')) return 'purple';
  return 'blue';
}

const GROUPS = ['sale', 'sale_return', 'exchange', 'payment_sale', 'discount', 'adjustment', 'damage', 'transfer', 'product', 'role', 'user', 'client', 'customer_tier'];

const actionOptions = computed(() => {
  const known = crud.payload.value?.actions || [];
  const groups = GROUPS.filter(g => known.some(a => a.startsWith(g + '.')))
    .map(g => ({ value: g + '.*', label: `${tf('Audit_group_' + g, g)} — ${t('Audit_all')}` }));
  return [...groups, ...known.map(a => ({ value: a, label: actionLabel(a) }))];
});
const userOptions = computed(() => (crud.payload.value?.users || []).map(u => ({ value: u.id, label: u.name })));
const warehouseOptions = computed(() => (crud.payload.value?.warehouses || []).map(w => ({ value: w.id, label: w.name })));

const fmtValue = v => (v === null || v === undefined ? '—' : typeof v === 'object' ? JSON.stringify(v) : String(v));

/** Up to three short lines: what changed (before → after), else the meta. */
function summaryLines(record) {
  const lines = [];
  const before = record.before && !Array.isArray(record.before) ? record.before : {};
  const after = record.after && !Array.isArray(record.after) ? record.after : {};
  const keys = [...new Set([...Object.keys(before), ...Object.keys(after)])].filter(k => k !== 'lines');
  for (const key of keys) {
    if (key in before && key in after) lines.push(`${key}: ${fmtValue(before[key])} → ${fmtValue(after[key])}`);
    else if (key in after) lines.push(`${key}: ${fmtValue(after[key])}`);
    else lines.push(`${key}: ${fmtValue(before[key])}`);
  }
  const meta = record.meta || {};
  if (Array.isArray(meta.added) && meta.added.length) lines.push(`+ ${meta.added.join(', ')}`);
  if (Array.isArray(meta.removed) && meta.removed.length) lines.push(`− ${meta.removed.join(', ')}`);
  if (Array.isArray(meta.lines) && meta.lines.length && !lines.length) lines.push(`${meta.lines.length} ${t('Audit_lines')}`);
  if (meta.rows) lines.push(`${meta.rows} ${t('Audit_lines')}`);
  return lines.slice(0, 3).map(l => (l.length > 90 ? l.slice(0, 87) + '…' : l));
}

const hasPayload = r => !!(r.before || r.after || r.meta);
const payloadText = r => JSON.stringify({ before: r.before, after: r.after, meta: r.meta, ip: r.ip }, null, 2);

const columns = computed(() => [
  { title: t('Audit_when'), key: 'created_at', dataIndex: 'created_at', width: 170, exportValue: r => dateTime(r.created_at) },
  { title: t('Audit_user'), key: 'user_name', dataIndex: 'user_name', width: 140 },
  { title: t('Audit_action'), key: 'action', dataIndex: 'action', width: 200, exportValue: r => actionLabel(r.action) },
  { title: t('Audit_document'), key: 'document', dataIndex: 'ref', width: 160, exportValue: r => r.ref || (r.subject_type ? `${r.subject_type} #${r.subject_id}` : '') },
  { title: t('Audit_branch'), key: 'warehouse_name', dataIndex: 'warehouse_name', width: 140 },
  { title: t('Audit_details'), key: 'details', dataIndex: 'id', exportValue: r => summaryLines(r).join(' | ') },
]);

onMounted(() => crud.fetchRows());
</script>

<style scoped>
.audit-details { max-width: 420px; font-size: 12px; }
.audit-line { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.audit-json { max-width: 520px; max-height: 360px; overflow: auto; margin: 0; font-size: 12px; direction: ltr; text-align: left; }
</style>
