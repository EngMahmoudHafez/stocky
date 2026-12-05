<template>
  <div class="page">
    <PageHeader :title="$t('HR_Settings')" :breadcrumb="[$t('hrm'), $t('HR_Settings')]" />

    <a-spin :spinning="loading">
      <a-row :gutter="16">
        <a-col :xs="24" :lg="10">
          <a-card :title="$t('GPS_Attendance')" size="small" style="margin-bottom: 16px">
            <a-form layout="vertical">
              <a-form-item>
                <a-switch v-model:checked="gpsEnforced" />
                <span style="margin-inline-start: 8px">{{ $t('GPS_Enforce') }}</span>
                <div class="hint">{{ $t('GPS_Enforce_Hint') }}</div>
              </a-form-item>
              <a-form-item :label="$t('GPS_Default_Radius')">
                <a-input-number v-model:value="settings.gps_default_radius" :min="10" :max="5000" addon-after="m" style="width: 100%" />
              </a-form-item>
              <a-form-item :label="$t('GPS_Accuracy_Cap')">
                <a-input-number v-model:value="settings.gps_accuracy_cap" :min="0" :max="500" addon-after="m" style="width: 100%" />
                <div class="hint">{{ $t('GPS_Accuracy_Cap_Hint') }}</div>
              </a-form-item>
            </a-form>
          </a-card>

          <a-card :title="$t('Payroll_Rules')" size="small" style="margin-bottom: 16px">
            <a-form layout="vertical">
              <a-form-item>
                <a-switch v-model:checked="absenceDeduction" />
                <span style="margin-inline-start: 8px">{{ $t('Absence_Deduction') }}</span>
                <div class="hint">{{ $t('Absence_Deduction_Hint') }}</div>
              </a-form-item>
              <a-form-item>
                <a-switch v-model:checked="lateDeduction" />
                <span style="margin-inline-start: 8px">{{ $t('Late_Deduction') }}</span>
              </a-form-item>
              <a-form-item v-if="lateDeduction" :label="$t('Late_Grace_Minutes')">
                <a-input-number v-model:value="settings.late_grace_minutes" :min="0" :max="240" style="width: 100%" />
              </a-form-item>
            </a-form>
          </a-card>

          <a-button type="primary" :loading="saving" @click="saveSettings">{{ $t('submit') }}</a-button>
        </a-col>

        <a-col :xs="24" :lg="14">
          <a-card :title="$t('Branch_Locations')" size="small">
            <p class="hint">{{ $t('Branch_Locations_Hint') }}</p>
            <a-table :data-source="branches" :columns="columns" row-key="id" size="small" :pagination="false" :scroll="{ x: 640 }">
              <template #bodyCell="{ column, record }">
                <template v-if="column.key === 'latitude'">
                  <a-input-number v-model:value="record.latitude" :min="-90" :max="90" :step="0.0001" style="width: 120px" />
                </template>
                <template v-else-if="column.key === 'longitude'">
                  <a-input-number v-model:value="record.longitude" :min="-180" :max="180" :step="0.0001" style="width: 120px" />
                </template>
                <template v-else-if="column.key === 'geofence_radius'">
                  <a-input-number v-model:value="record.geofence_radius" :min="10" :max="5000" :placeholder="String(settings.gps_default_radius)" style="width: 90px" />
                </template>
                <template v-else-if="column.key === 'actions'">
                  <a-space wrap>
                    <a-button size="small" :loading="locating === record.id" @click="useMyLocation(record)">
                      <template #icon><EnvironmentOutlined /></template>
                      {{ $t('Use_My_Location') }}
                    </a-button>
                    <a v-if="mapLink(record.latitude, record.longitude)" :href="mapLink(record.latitude, record.longitude)" target="_blank" rel="noopener">{{ $t('Show_On_Map') }}</a>
                    <a-button size="small" type="primary" :loading="savingBranch === record.id" @click="saveBranch(record)">{{ $t('Save') }}</a-button>
                  </a-space>
                </template>
              </template>
            </a-table>
          </a-card>
        </a-col>
      </a-row>
    </a-spin>
  </div>
</template>

<script setup>
/**
 * Phase 4 – W2-B. GET/PUT hr/settings (GPS enforcement, payroll deduction
 * rules) and PUT hr/branches/{id}/location {latitude, longitude,
 * geofence_radius}. "Use my location" reads the browser GPS on the device
 * standing inside the branch.
 */
import { ref, computed, onMounted } from 'vue';
import { message } from 'ant-design-vue';
import { useI18n } from 'vue-i18n';
import { EnvironmentOutlined } from '@ant-design/icons-vue';
import PageHeader from '../../components/PageHeader.vue';
import http from '../../lib/http';
import { apiError } from '../../lib/apiError';
import { readPosition, mapLink } from '../../composables/useGeolocation';

const { t } = useI18n();

const loading = ref(true);
const saving = ref(false);
const savingBranch = ref(null);
const locating = ref(null);
const settings = ref({});
const branches = ref([]);

const flag = key => computed({
  get: () => Number(settings.value[key]) === 1,
  set: v => { settings.value[key] = v ? 1 : 0; },
});
const gpsEnforced = flag('gps_enforced');
const absenceDeduction = flag('absence_deduction');
const lateDeduction = flag('late_deduction');

const columns = computed(() => [
  { title: t('Branch'), dataIndex: 'name', key: 'name' },
  { title: t('Latitude'), key: 'latitude' },
  { title: t('Longitude'), key: 'longitude' },
  { title: t('GPS_Radius'), key: 'geofence_radius' },
  { title: t('Action'), key: 'actions' },
]);

async function load() {
  loading.value = true;
  try {
    const data = await http.get('hr/settings');
    settings.value = data.settings || {};
    branches.value = (data.branches || []).map(b => ({
      ...b,
      latitude: b.latitude !== null ? Number(b.latitude) : null,
      longitude: b.longitude !== null ? Number(b.longitude) : null,
    }));
  } catch (e) {
    message.error(apiError(e));
  } finally {
    loading.value = false;
  }
}

async function saveSettings() {
  saving.value = true;
  try {
    const data = await http.put('hr/settings', {
      gps_enforced: Number(settings.value.gps_enforced) === 1,
      gps_default_radius: settings.value.gps_default_radius,
      gps_accuracy_cap: settings.value.gps_accuracy_cap,
      absence_deduction: Number(settings.value.absence_deduction) === 1,
      late_deduction: Number(settings.value.late_deduction) === 1,
      late_grace_minutes: settings.value.late_grace_minutes,
    });
    settings.value = data.settings || settings.value;
    message.success(t('Successfully_Updated'));
  } catch (e) {
    message.error(apiError(e));
  } finally {
    saving.value = false;
  }
}

async function useMyLocation(record) {
  locating.value = record.id;
  try {
    const pos = await readPosition();
    record.latitude = pos.lat;
    record.longitude = pos.lng;
    message.info(t('GPS_Read_Accuracy', { m: pos.accuracy }));
  } catch (e) {
    message.error(t(e.i18nKey || 'GPS_Unavailable'));
  } finally {
    locating.value = null;
  }
}

async function saveBranch(record) {
  savingBranch.value = record.id;
  try {
    await http.put(`hr/branches/${record.id}/location`, {
      latitude: record.latitude ?? null,
      longitude: record.longitude ?? null,
      geofence_radius: record.geofence_radius || null,
    });
    message.success(t('Successfully_Updated'));
  } catch (e) {
    message.error(apiError(e));
  } finally {
    savingBranch.value = null;
  }
}

onMounted(load);
</script>

<style scoped>
.hint { color: var(--ant-color-text-secondary, #888); font-size: 12px; margin-top: 4px; }
</style>
