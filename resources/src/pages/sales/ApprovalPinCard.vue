<template>
  <!-- Phase 4 – W2-A: the manager's discount-approval PIN (4–6 digits, stored hashed).
       Own PIN (profile): needs the account password. Another user's PIN
       (user edit, users-edit right): set or cleared without a password. -->
  <a-card style="margin-top: 16px">
    <div class="section-title" style="font-weight: 600; margin-bottom: 8px">
      {{ $t('Approval_pin_title') }}
      <a-tag v-if="hasPin" color="green" style="margin-inline-start: 8px">{{ $t('Approval_pin_is_set') }}</a-tag>
      <a-tag v-else-if="hasPin === false" style="margin-inline-start: 8px">{{ $t('Approval_pin_not_set') }}</a-tag>
    </div>
    <a-typography-paragraph type="secondary" style="margin-bottom: 12px">{{ $t('Approval_pin_hint') }}</a-typography-paragraph>
    <a-row :gutter="16">
      <a-col :xs="24" :md="userId ? 12 : 8">
        <a-form-item :label="$t('Approval_pin_new')">
          <a-input-password v-model:value="pin" inputmode="numeric" autocomplete="new-password" :maxlength="6" />
        </a-form-item>
      </a-col>
      <a-col v-if="!userId" :xs="24" :md="8">
        <a-form-item :label="$t('CurrentPassword')">
          <a-input-password v-model:value="password" autocomplete="current-password" />
        </a-form-item>
      </a-col>
    </a-row>
    <a-space>
      <a-button type="primary" :loading="saving" @click="save(false)">{{ $t('Approval_pin_save') }}</a-button>
      <a-button v-if="hasPin || userId" danger :loading="saving" @click="save(true)">{{ $t('Approval_pin_clear') }}</a-button>
    </a-space>
  </a-card>
</template>

<script setup>
import { ref, onMounted } from 'vue';
import { message } from 'ant-design-vue';
import { useI18n } from 'vue-i18n';
import http from '../../lib/http';
import { apiError } from '../../lib/apiError';

const props = defineProps({
  // Another user's PIN (user edit screen); omitted = my own PIN.
  userId: { type: [Number, String], default: null },
  // Known state for another user (the user API never returns the PIN itself).
  initialHasPin: { type: Boolean, default: null },
});

const { t } = useI18n();
const pin = ref('');
const password = ref('');
const saving = ref(false);
const hasPin = ref(props.initialHasPin);

async function save(clear) {
  if (!clear && !/^\d{4,6}$/.test(pin.value)) {
    message.error(t('Approval_pin_format'));
    return;
  }
  saving.value = true;
  try {
    const data = await http.post('approval-pin', {
      ...(props.userId ? { user_id: props.userId } : { password: password.value }),
      pin: clear ? null : pin.value,
    });
    hasPin.value = !!data?.has_pin;
    pin.value = '';
    password.value = '';
    message.success(t(clear ? 'Approval_pin_cleared' : 'Approval_pin_saved'));
  } catch (e) {
    message.error(apiError(e));
  } finally {
    saving.value = false;
  }
}

onMounted(async () => {
  if (props.userId) return;
  try {
    const data = await http.get('discount-approvals/context');
    hasPin.value = !!data?.has_pin;
  } catch (e) { /* the card still works */ }
});
</script>
