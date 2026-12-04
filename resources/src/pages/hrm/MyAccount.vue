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
              </a-tabs>
            </a-card>
          </a-col>
        </a-row>
      </template>
    </a-spin>
  </div>
</template>

<script setup>
/**
 * Phase 4 – W2-B. «حسابي»: GET hr/me (profile + clock state), POST
 * hr/me/clock {lat, lng, accuracy} (browser GPS, high accuracy), GET
 * hr/me/attendance?month=YYYY-MM. The server resolves the employee from the
 * login; nothing here sends an employee id.
 */
import { ref, computed, onMounted } from 'vue';
import { message } from 'ant-design-vue';
import { useI18n } from 'vue-i18n';
import { EnvironmentOutlined } from '@ant-design/icons-vue';
import PageHeader from '../../components/PageHeader.vue';
import http from '../../lib/http';
import { apiError } from '../../lib/apiError';
import { readPosition } from '../../composables/useGeolocation';

const { t } = useI18n();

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
</style>
