<template>
  <div class="page">
    <PageHeader :title="$t('My_Account')" :breadcrumb="[$t('My_Account')]" />

    <a-spin :spinning="loading">
      <a-result v-if="notLinked" status="info" :title="$t('My_Account_Not_Linked')" :sub-title="notLinked" />

      <template v-else-if="me">
        <a-row :gutter="16">
          <a-col :xs="24" :md="10">
            <a-card size="small" style="margin-bottom: 16px">
              <div class="who">
                <div class="name">{{ me.employee.name }}</div>
                <div class="muted">{{ [me.employee.designation, me.employee.branch?.name].filter(Boolean).join(' · ') }}</div>
              </div>
              <div class="clock-box">
                <div class="muted">{{ todayLabel }}</div>
                <div v-if="me.clock.state === 'in'" class="state in">{{ $t('Clocked_In_At', { time: me.clock.open.clock_in }) }}</div>
                <div v-else-if="me.clock.state === 'done'" class="state done">
                  {{ $t('Day_Done', { in: me.clock.today.clock_in, out: me.clock.today.clock_out, total: me.clock.today.total_work }) }}
                </div>
                <div v-else class="state out">{{ $t('Not_Clocked_In') }}</div>
                <a-button
                  v-if="me.clock.state !== 'done'"
                  type="primary" size="large" block
                  :danger="me.clock.state === 'in'"
                  :loading="clocking"
                  style="margin-top: 12px"
                  @click="clock"
                >
                  <template #icon><EnvironmentOutlined /></template>
                  {{ me.clock.state === 'in' ? $t('Clock_Out') : $t('Clock_In') }}
                </a-button>
                <div v-if="me.clock.gps_enforced" class="muted small">{{ $t('Clock_GPS_Note') }}</div>
              </div>
            </a-card>
            <a-card v-if="me.targets?.length" size="small" :title="$t('Sales_Targets')" style="margin-bottom: 16px">
              <div v-for="tg in me.targets" :key="tg.target_id" class="target">
                <div class="muted small">{{ $t(tg.scope === 'employee' ? 'My_Target' : 'Branch_Target') }}<template v-if="tg.scope === 'employee'">: {{ money(tg.achieved) }} / {{ money(tg.target) }}</template></div>
                <a-progress :percent="Math.min(100, tg.percent)" :status="tg.percent >= 100 ? 'success' : 'active'" :format="() => `${tg.percent}%`" />
                <div v-if="tg.bonus > 0" class="small" style="color: #389e0d">{{ $t('Target_Bonus') }}: {{ money(tg.bonus) }}</div>
              </div>
            </a-card>
          </a-col>

          <a-col :xs="24" :md="14">
            <a-card size="small">
              <a-tabs v-model:active-key="tab">
                <a-tab-pane key="attendance" :tab="$t('Attendance')">
                  <a-date-picker v-model:value="month" picker="month" value-format="YYYY-MM" :allow-clear="false" style="margin-bottom: 12px" @change="loadAttendance" />
                  <a-table :data-source="attendance" :columns="attendanceColumns" row-key="id" size="small" :pagination="false" :scroll="{ x: 480 }">
                    <template #bodyCell="{ column, record }">
                      <template v-if="column.key === 'clock_out'">
                        <a-tag v-if="Number(record.clock_in_out) === 1" color="processing">{{ $t('Still_Clocked_In') }}</a-tag>
                        <span v-else>{{ record.clock_out }}</span>
                      </template>
                    </template>
                  </a-table>
                </a-tab-pane>

                <a-tab-pane key="leaves" :tab="$t('Leave_request')">
                  <a-space style="margin-bottom: 12px" wrap>
                    <a-tag color="blue">{{ $t('Leave_Balance', { n: leaves.remaining_leave ?? me.employee.remaining_leave }) }}</a-tag>
                    <a-tag v-if="leaves.pending_days">{{ $t('Pending_Leave_Days', { n: leaves.pending_days }) }}</a-tag>
                    <a-button type="primary" size="small" @click="openLeave">
                      <template #icon><PlusOutlined /></template>{{ $t('Request_Leave') }}
                    </a-button>
                  </a-space>
                  <a-table :data-source="leaves.leaves || []" :columns="leaveColumns" row-key="id" size="small" :pagination="false" :scroll="{ x: 480 }">
                    <template #bodyCell="{ column, record }">
                      <template v-if="column.key === 'period'">{{ record.start_date }} → {{ record.end_date }}</template>
                      <template v-else-if="column.key === 'status'">
                        <a-tag :color="LEAVE_COLOR[record.status]">{{ $t(LEAVE_LABEL[record.status] || record.status) }}</a-tag>
                      </template>
                      <template v-else-if="column.key === 'actions'">
                        <a-popconfirm v-if="record.status === 'pending'" :title="$t('Cancel_Leave_Confirm')" @confirm="cancelLeave(record)">
                          <a-button type="link" size="small" danger>{{ $t('Cancel') }}</a-button>
                        </a-popconfirm>
                      </template>
                    </template>
                  </a-table>
                </a-tab-pane>

                <a-tab-pane key="payslips" :tab="$t('Payslips')">
                  <a-table :data-source="payslips" :columns="payslipColumns" row-key="id" size="small" :pagination="false">
                    <template #bodyCell="{ column, record }">
                      <template v-if="column.key === 'net_pay'">{{ money(record.net_pay) }}</template>
                      <template v-else-if="column.key === 'status'">{{ $t('Run_Status_' + record.status) }}</template>
                      <template v-else-if="column.key === 'actions'">
                        <a-button type="link" size="small" @click="$router.push(`/my-account/payslips/${record.id}`)">{{ $t('Payslip') }}</a-button>
                      </template>
                    </template>
                  </a-table>
                </a-tab-pane>

                <a-tab-pane key="advances" :tab="$t('Employee_Advances')">
                  <a-tag color="orange" style="margin-bottom: 12px">{{ $t('Advance_Outstanding') }}: {{ money(advances.outstanding || 0) }}</a-tag>
                  <a-table :data-source="advances.advances || []" :columns="advanceColumns" row-key="id" size="small" :pagination="false" :scroll="{ x: 480 }">
                    <template #bodyCell="{ column, record }">
                      <template v-if="['amount', 'installment_amount', 'remaining'].includes(column.key)">{{ money(record[column.key]) }}</template>
                      <template v-else-if="column.key === 'status'">{{ $t('Advance_Status_' + record.status) }}</template>
                    </template>
                  </a-table>
                </a-tab-pane>
              </a-tabs>
            </a-card>
          </a-col>
        </a-row>
      </template>
    </a-spin>

    <a-modal v-model:open="leaveOpen" :title="$t('Request_Leave')" :confirm-loading="leaveSaving" :ok-text="$t('submit')" @ok="saveLeave">
      <a-form layout="vertical">
        <a-form-item :label="$t('Leave_Type')" required>
          <a-select v-model:value="leaveForm.leave_type_id" :options="(leaves.leave_types || []).map(l => ({ value: l.id, label: l.title }))" />
        </a-form-item>
        <a-row :gutter="12">
          <a-col :span="12">
            <a-form-item :label="$t('start_date')" required>
              <a-date-picker v-model:value="leaveForm.start_date" value-format="YYYY-MM-DD" style="width: 100%" />
            </a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item :label="$t('Finish_Date')" required>
              <a-date-picker v-model:value="leaveForm.end_date" value-format="YYYY-MM-DD" style="width: 100%" />
            </a-form-item>
          </a-col>
        </a-row>
        <a-form-item :label="$t('Reason')">
          <a-textarea v-model:value="leaveForm.reason" :rows="2" :maxlength="500" />
        </a-form-item>
        <div class="muted small">{{ $t('Leave_Request_Note') }}</div>
      </a-form>
    </a-modal>
  </div>
</template>

<script setup>
/**
 * Phase 4 – W2-B. «حسابي»: GET hr/me (profile + clock state), POST
 * hr/me/clock {lat, lng, accuracy} (browser GPS, high accuracy), GET
 * hr/me/attendance?month=YYYY-MM, hr/me/leaves (+ POST, DELETE pending),
 * hr/me/payslips, hr/me/advances. The server resolves the employee from the
 * login; nothing here sends an employee id.
 */
import { ref, computed, onMounted, watch } from 'vue';
import { message } from 'ant-design-vue';
import { useI18n } from 'vue-i18n';
import { EnvironmentOutlined, PlusOutlined } from '@ant-design/icons-vue';
import PageHeader from '../../components/PageHeader.vue';
import http from '../../lib/http';
import { apiError } from '../../lib/apiError';
import { readPosition } from '../../composables/useGeolocation';
import { useFormat } from '../../composables/useFormat';

const { t } = useI18n();
const { money } = useFormat();

const loading = ref(true);
const clocking = ref(false);
const me = ref(null);
const notLinked = ref('');
const tab = ref('attendance');
const month = ref(new Date().toISOString().slice(0, 7));
const attendance = ref([]);

const todayLabel = computed(() => new Date().toLocaleDateString(document.documentElement.lang || undefined, { weekday: 'long', day: 'numeric', month: 'long' }));

const attendanceColumns = computed(() => [
  { title: t('date'), dataIndex: 'date', key: 'date' },
  { title: t('Time_In'), dataIndex: 'clock_in', key: 'clock_in' },
  { title: t('Time_Out'), dataIndex: 'clock_out', key: 'clock_out' },
  { title: t('Late_Time'), dataIndex: 'late_time', key: 'late_time' },
  { title: t('Work_Duration'), dataIndex: 'total_work', key: 'total_work' },
]);

async function loadProfile() {
  try {
    me.value = await http.get('hr/me');
    notLinked.value = '';
  } catch (e) {
    if (e?.status === 404) notLinked.value = apiError(e);
    else message.error(apiError(e));
  }
}

async function loadAttendance() {
  try {
    const data = await http.get('hr/me/attendance', { month: month.value });
    attendance.value = data.attendances || [];
  } catch (e) {
    attendance.value = [];
  }
}

async function clock() {
  clocking.value = true;
  try {
    let position = {};
    try {
      position = await readPosition();
    } catch (geoError) {
      // Without enforcement the server accepts a press without a position.
      if (me.value?.clock?.gps_enforced) {
        message.error(t(geoError.i18nKey || 'GPS_Unavailable'));
        return;
      }
    }
    const data = await http.post('hr/me/clock', position);
    message.success(data.action === 'out' ? t('Clocked_Out_Done') : t('Clocked_In_Done'));
    await Promise.all([loadProfile(), loadAttendance()]);
  } catch (e) {
    message.error(apiError(e));
  } finally {
    clocking.value = false;
  }
}

// Leave, payslips and advances (GET hr/me/leaves | payslips | advances), loaded when their tab opens.
const LEAVE_COLOR = { pending: 'gold', approved: 'green', rejected: 'red' };
const LEAVE_LABEL = { pending: 'Pending', approved: 'Approved', rejected: 'Rejected' };
const leaves = ref({});
const payslips = ref([]);
const advances = ref({});
const leaveOpen = ref(false);
const leaveSaving = ref(false);
const leaveForm = ref({});

const leaveColumns = computed(() => [
  { title: t('Leave_Type'), dataIndex: 'leave_type', key: 'leave_type' },
  { title: t('Period'), key: 'period' },
  { title: t('Days'), dataIndex: 'days', key: 'days', align: 'center' },
  { title: t('Status'), key: 'status' },
  { title: t('Action'), key: 'actions', width: 80 },
]);
const payslipColumns = computed(() => [
  { title: t('Payroll_Month'), dataIndex: 'month', key: 'month' },
  { title: t('Net_Pay'), key: 'net_pay', align: 'right' },
  { title: t('Status'), key: 'status' },
  { title: t('Action'), key: 'actions', width: 110 },
]);
const advanceColumns = computed(() => [
  { title: t('date'), dataIndex: 'date', key: 'date' },
  { title: t('Amount'), key: 'amount', align: 'right' },
  { title: t('Installment_Amount'), key: 'installment_amount', align: 'right' },
  { title: t('Remaining'), key: 'remaining', align: 'right' },
  { title: t('Status'), key: 'status' },
]);

async function loadLeaves() {
  try { leaves.value = await http.get('hr/me/leaves'); } catch (e) { message.error(apiError(e)); }
}
async function loadPayslips() {
  try { payslips.value = (await http.get('hr/me/payslips')).payslips || []; } catch (e) { message.error(apiError(e)); }
}
async function loadAdvances() {
  try { advances.value = await http.get('hr/me/advances'); } catch (e) { message.error(apiError(e)); }
}
watch(tab, key => {
  if (key === 'leaves') loadLeaves();
  else if (key === 'payslips') loadPayslips();
  else if (key === 'advances') loadAdvances();
});

function openLeave() {
  const today = new Date().toISOString().slice(0, 10);
  leaveForm.value = { leave_type_id: (leaves.value.leave_types || [])[0]?.id, start_date: today, end_date: today, reason: '' };
  leaveOpen.value = true;
}

async function saveLeave() {
  leaveSaving.value = true;
  try {
    await http.post('hr/me/leaves', leaveForm.value);
    message.success(t('Leave_Requested'));
    leaveOpen.value = false;
    loadLeaves();
  } catch (e) {
    message.error(apiError(e));
  } finally {
    leaveSaving.value = false;
  }
}

async function cancelLeave(record) {
  try {
    await http.delete(`hr/me/leaves/${record.id}`);
    loadLeaves();
  } catch (e) {
    message.error(apiError(e));
  }
}

onMounted(async () => {
  await loadProfile();
  if (me.value) await loadAttendance();
  loading.value = false;
});
</script>

<style scoped>
.who .name { font-size: 18px; font-weight: 600; }
.muted { color: var(--ant-color-text-secondary, #888); }
.small { font-size: 12px; margin-top: 8px; }
.clock-box { margin-top: 16px; text-align: center; }
.state { font-size: 16px; margin-top: 8px; }
.state.in { color: #1677ff; }
.state.done { color: #52c41a; }
.target + .target { margin-top: 8px; }
</style>
