<template>
  <div class="page">
    <PageHeader
      :title="isEdit ? $t('Edit_Permission') : $t('Create_Permission')"
      :breadcrumb="[$t('Users'), $t('GroupPermissions'), isEdit ? $t('Edit') : $t('Add')]"
    >
      <template #extra>
        <a-space>
          <a-button @click="$router.push('/permissions')">{{ $t('Cancel') }}</a-button>
          <a-button type="primary" :loading="submitting" @click="submit">{{ $t('submit') }}</a-button>
        </a-space>
      </template>
    </PageHeader>

    <div v-if="isLoading" style="display: flex; justify-content: center; padding: 96px 0">
      <a-spin size="large" />
    </div>

    <template v-else>
      <a-card size="small" style="margin-bottom: 16px">
        <a-form ref="formRef" :model="role" :rules="rules" layout="vertical">
          <a-row :gutter="16">
            <a-col :xs="24" :md="12">
              <a-form-item :label="$t('RoleName') + ' *'" name="name">
                <a-input v-model:value="role.name" :placeholder="$t('Enter_Role_Name')" />
              </a-form-item>
            </a-col>
            <a-col :xs="24" :md="12">
              <a-form-item :label="$t('RoleDescription')" style="margin-bottom: 0">
                <a-input v-model:value="role.description" :placeholder="$t('Enter_Role_Description')" />
              </a-form-item>
            </a-col>
          </a-row>
          <!-- Phase 4 – W2-A: discount limits (empty = no limit; above it a manager approves with a PIN). -->
          <a-row :gutter="16" style="margin-top: 12px">
            <a-col :xs="24" :md="12">
              <a-form-item :label="$t('Role_max_line_discount')" :extra="$t('Role_discount_limit_hint')" style="margin-bottom: 0">
                <a-input-number v-model:value="role.max_line_discount_pct" :min="0" :max="100" :step="1" addon-after="%" style="width: 100%" :placeholder="$t('No_limit')" />
              </a-form-item>
            </a-col>
            <a-col :xs="24" :md="12">
              <a-form-item :label="$t('Role_max_invoice_discount')" style="margin-bottom: 0">
                <a-input-number v-model:value="role.max_invoice_discount_pct" :min="0" :max="100" :step="1" addon-after="%" style="width: 100%" :placeholder="$t('No_limit')" />
              </a-form-item>
            </a-col>
          </a-row>
        </a-form>
      </a-card>

      <!-- Global controls -->
      <a-card size="small" style="margin-bottom: 16px">
        <div class="bulk">
          <a-input-search
            v-model:value="search" :placeholder="$t('Search')"
            allow-clear style="max-width: 280px"
          />
          <a-space wrap>
            <a-tag color="blue">{{ checkedCount }} / {{ totalCount }}</a-tag>
            <a-button size="small" @click="selectAll(true)">{{ tf('Select_All', 'Select all') }}</a-button>
            <a-button size="small" @click="selectAll(false)">{{ tf('Deselect_All', 'Deselect all') }}</a-button>
          </a-space>
        </div>
      </a-card>

      <!-- Permission groups -->
      <a-row :gutter="[16, 16]">
        <a-col v-for="group in visibleGroups" :key="group.label" :xs="24" :md="12" :xl="8">
          <a-card size="small" class="perm-card">
            <template #title>
              <span>{{ groupLabel(group) }}</span>
              <a-tag style="margin-left: 8px">{{ groupChecked(group) }}/{{ group.items.length }}</a-tag>
            </template>
            <template #extra>
              <a-checkbox
                :checked="groupChecked(group) === group.items.length"
                :indeterminate="groupChecked(group) > 0 && groupChecked(group) < group.items.length"
                @change="e => toggleGroup(group, e.target.checked)"
              />
            </template>
            <div v-for="item in group.items" :key="item.v" class="perm-row">
              <a-checkbox
                :checked="permissions.includes(item.v)"
                @change="e => togglePermission(item.v, e.target.checked)"
              >
                {{ itemLabel(item) }}
              </a-checkbox>
            </div>
          </a-card>
        </a-col>
      </a-row>

      <a-empty v-if="!visibleGroups.length" :description="$t('NodataAvailable')" style="padding: 48px 0" />

      <div style="display: flex; justify-content: flex-end; margin-top: 16px">
        <a-button type="primary" size="large" :loading="submitting" @click="submit">{{ $t('submit') }}</a-button>
      </div>
    </template>
  </div>
</template>

<script setup>
/**
 * Role create/edit — replaces legacy Create_permission.vue and
 * Edit_permission.vue (~4,100 lines each of hand-written checkboxes) with the
 * same catalogue driven by config/permissions.js, which was EXTRACTED from
 * that template so the original 239 permissions and their 29 groups stayed
 * identical. Modules added since (promotions, document archive...) append their
 * group there — this page needs no edit to show them.
 * Load (edit): GET roles/{id}/edit → {role, permissions[]}.
 * Save: POST roles / PUT roles/{id} with {role, permissions} — legacy payload.
 * After saving, auth permissions are refreshed (legacy dispatched
 * refreshUserPermissions) so the sidebar reflects a self-edit immediately.
 */
import { ref, computed, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { message } from 'ant-design-vue';
import { useI18n } from 'vue-i18n';
import PageHeader from '../../components/PageHeader.vue';
import { enabledPermissionGroups } from '../../config/permissions';
import { useAuthStore } from '../../stores/auth';
import { t as tf } from '../../i18n';
import http from '../../lib/http';
import { apiError } from '../../lib/apiError';

const { t } = useI18n();
const route = useRoute();
const router = useRouter();
const auth = useAuthStore();

const id = route.params.id || null;
const isEdit = !!id;

const isLoading = ref(isEdit);
const submitting = ref(false);
const formRef = ref();
const search = ref('');
const role = ref({ name: '', description: '' });
const permissions = ref([]);

const rules = computed(() => ({
  name: [{ required: true, message: t('Field_is_required') }],
}));

// Groups of switched-off modules (Settings → Modules) are hidden. Their
// permissions are never removed from a role here: the payload always carries
// every permission the role already had, visible or not.
const groups = computed(() => enabledPermissionGroups(auth));
const availableValues = computed(() => new Set(groups.value.flatMap(g => g.items.map(i => i.v))));
const totalCount = computed(() => availableValues.value.size);
const checkedCount = computed(() => permissions.value.filter(v => availableValues.value.has(v)).length);

/** Label helpers — `l` is an i18n key, `f` the legacy fallback text. */
function itemLabel(item) {
  const first = tf(item.l, item.f);
  if (!item.l2) return first;
  return `${first}${item.sep || ' '}${tf(item.l2, item.f2)}`;
}
function groupLabel(group) {
  return group.raw ? group.label : tf(group.label, group.label);
}

const visibleGroups = computed(() => {
  const q = search.value.trim().toLowerCase();
  if (!q) return groups.value;
  return groups.value
    .map(g => ({
      ...g,
      items: g.items.filter(i =>
        i.v.toLowerCase().includes(q) || itemLabel(i).toLowerCase().includes(q)),
    }))
    .filter(g => g.items.length || groupLabel(g).toLowerCase().includes(q));
});

function groupChecked(group) {
  return group.items.filter(i => permissions.value.includes(i.v)).length;
}
function togglePermission(v, on) {
  const i = permissions.value.indexOf(v);
  if (on && i === -1) permissions.value.push(v);
  else if (!on && i !== -1) permissions.value.splice(i, 1);
}
function toggleGroup(group, on) {
  group.items.forEach(i => togglePermission(i.v, on));
}
function selectAll(on) {
  const hidden = permissions.value.filter(v => !availableValues.value.has(v));
  permissions.value = on ? [...hidden, ...availableValues.value] : hidden;
}

async function submit() {
  try {
    await formRef.value.validate();
  } catch (e) {
    message.error(t('Please_fill_the_form_correctly'));
    return;
  }
  submitting.value = true;
  const payload = {
    role: {
      ...role.value,
      max_line_discount_pct: role.value.max_line_discount_pct ?? null,
      max_invoice_discount_pct: role.value.max_invoice_discount_pct ?? null,
    },
    permissions: permissions.value,
  };
  try {
    if (isEdit) {
      await http.put(`roles/${id}`, payload);
      message.success(t('Successfully_Updated'));
    } else {
      await http.post('roles', payload);
      message.success(t('Successfully_Created'));
    }
    // legacy dispatched refreshUserPermissions after saving — the store's
    // load() short-circuits once loaded, so clear the flag to force a refetch.
    try {
      auth.loaded = false;
      await auth.load();
    } catch (e) { /* non-fatal */ }
    router.push('/permissions');
  } catch (e) {
    message.error(apiError(e));
  } finally {
    submitting.value = false;
  }
}

onMounted(async () => {
  if (!isEdit) return;
  try {
    const data = await http.get(`roles/${id}/edit`);
    role.value = data.role || { name: '', description: '' };
    permissions.value = Array.isArray(data.permissions) ? data.permissions : [];
  } catch (e) {
    message.error(apiError(e));
  } finally {
    isLoading.value = false;
  }
});
</script>

<style scoped>
.bulk {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
}
.perm-card {
  height: 100%;
}
.perm-row {
  padding: 3px 0;
}
</style>
