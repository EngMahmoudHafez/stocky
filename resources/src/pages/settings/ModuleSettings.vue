<template>
  <div class="page">
    <PageHeader :title="$t('module_settings')" :breadcrumb="[$t('Settings'), $t('module_settings')]" />

    <div v-if="isLoading" style="display: flex; justify-content: center; padding: 96px 0">
      <a-spin size="large" />
    </div>

    <template v-else>
      <!-- Module upload removed: installing a zip ran arbitrary code on the
           server. New modules are deployed from the code repository. -->

      <!-- Installed modules -->
      <template v-if="modulesInfo.length > 0">
        <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 16px; flex-wrap: wrap; gap: 8px">
          <h4 style="margin: 0">Installed Modules</h4>
          <a-segmented
            v-model:value="filter"
            :options="[
              { value: 'all', label: 'All (' + modulesInfo.length + ')' },
              { value: 'active', label: 'Active (' + activeCount + ')' },
              { value: 'inactive', label: 'Inactive (' + inactiveCount + ')' },
            ]"
          />
        </div>

        <a-row :gutter="[16, 16]">
          <a-col v-for="m in filteredModules" :key="m.module_name" :xs="24" :md="12" :lg="8">
            <a-card size="small" style="height: 100%">
              <div style="display: flex; align-items: flex-start; justify-content: space-between; margin-bottom: 12px">
                <a-avatar shape="square" :size="44" :style="{ background: m.status ? 'rgba(109, 40, 217, 0.12)' : 'rgba(0,0,0,0.06)', color: m.status ? '#6d28d9' : '#999' }">
                  <template #icon><AppstoreOutlined /></template>
                </a-avatar>
                <a-tag :color="m.status ? 'success' : 'default'">{{ m.status ? $t('Active') : $t('Inactive') }}</a-tag>
              </div>
              <div style="font-weight: 600; margin-bottom: 4px">{{ formatModuleName(m.module_name) }}</div>
              <div style="font-size: 12px; color: #8c8c8c; min-height: 40px">{{ getModuleDescription(m.module_name) }}</div>
              <div style="display: flex; align-items: center; justify-content: space-between; margin-top: 12px">
                <a-tag><TagOutlined /> v{{ m.current_version }}</a-tag>
                <span>
                  <a-switch
                    :checked="!!m.status"
                    :loading="togglingModule === m.module_name"
                    size="small"
                    @change="v => toggleModule(m, v)"
                  />
                  <span style="margin-left: 8px; font-size: 12px" :style="{ color: m.status ? '#52c41a' : '#8c8c8c' }">
                    {{ m.status ? 'Enabled' : 'Disabled' }}
                  </span>
                </span>
              </div>
            </a-card>
          </a-col>
        </a-row>
      </template>

      <a-empty v-else description="No Modules Installed">
        <div style="color: #8c8c8c; font-size: 12px">
          Upload a module zip file above to get started.
        </div>
      </a-empty>
    </template>
  </div>
</template>

<script setup>
/**
 * Module settings — GET get_modules_info → [{module_name, status,
 * current_version}]; POST update_status_module {status, name} then a FULL
 * PAGE RELOAD after 1s (legacy: modules change routes/menus, a reload is
 * required); POST upload_module (FormData module_zip, .zip only) then
 * reload. Icons/descriptions are the legacy hardcoded map.
 */
import { ref, computed, onMounted } from 'vue';
import { message } from 'ant-design-vue';
import { useI18n } from 'vue-i18n';
import {
  AppstoreOutlined, TagOutlined,
} from '@ant-design/icons-vue';
import PageHeader from '../../components/PageHeader.vue';
import http from '../../lib/http';

const { t } = useI18n();

const isLoading = ref(true);
const modulesInfo = ref([]);
const filter = ref('all');
const togglingModule = ref(null);

const activeCount = computed(() => modulesInfo.value.filter(m => m.status).length);
const inactiveCount = computed(() => modulesInfo.value.filter(m => !m.status).length);
const filteredModules = computed(() => {
  if (filter.value === 'active') return modulesInfo.value.filter(m => m.status);
  if (filter.value === 'inactive') return modulesInfo.value.filter(m => !m.status);
  return modulesInfo.value;
});

function formatModuleName(name) {
  return name.replace(/([A-Z])/g, ' $1').replace(/^[\s]/, '').trim();
}
function getModuleDescription(name) {
  const descriptions = {
    ApiDocs: 'Interactive API documentation with code examples and endpoint reference.',
    WooCommerceSync: 'Sync products and stock with your WooCommerce store.',
    Ecommerce: 'Full-featured online store with product catalog and checkout.',
    HRM: 'Human resource management with employees, attendance, and payroll.',
    Commission: 'Sales agent commission programs, rules, and tracking.',
    Contracts: 'Contract management with templates, tasks, and attachments.',
    Bookings: 'Appointment booking and service job management.',
    Reports: 'Advanced reporting and business analytics.',
    Recruit: 'Recruitment management with jobs, candidates, applications, interviews and reports.',
  };
  return descriptions[name] || 'Extends your inventory system with additional functionality.';
}


async function toggleModule(m, newStatus) {
  togglingModule.value = m.module_name;
  m.status = newStatus;
  try {
    await http.post('update_status_module', { status: m.status, name: m.module_name });
    if (m.status) message.success(t('Module_enabled_success') || 'Module enabled successfully');
    else message.warning(t('Module_Disabled_success') || 'Module disabled successfully');
    togglingModule.value = null;
    // Modules add/remove routes, menus and permissions — a full reload is required.
    setTimeout(() => { window.location.reload(); }, 1000);
  } catch (e) {
    m.status = !m.status;
    togglingModule.value = null;
    message.error(t('Delete_Therewassomethingwronge'));
  }
}


onMounted(async () => {
  try {
    modulesInfo.value = await http.get('get_modules_info') || [];
  } catch (e) { /* empty grid */ }
  isLoading.value = false;
});
</script>
