<template>
  <div class="page">
    <PageHeader :title="$t('Payslip')" :breadcrumb="[isSelf ? $t('My_Account') : $t('Payroll_Runs'), $t('Payslip')]">
      <template #actions>
        <a-space>
          <a-radio-group v-model:value="format" size="small">
            <a-radio-button value="a4">A4</a-radio-button>
            <a-radio-button value="receipt">{{ $t('Receipt_80mm') }}</a-radio-button>
          </a-radio-group>
          <a-button type="primary" :disabled="!slip" @click="print">
            <template #icon><PrinterOutlined /></template>{{ $t('print') }}
          </a-button>
        </a-space>
      </template>
    </PageHeader>

    <a-spin :spinning="loading">
      <div v-if="slip" id="payslip" :class="['payslip', format]" dir="rtl">
        <div class="head">
          <img v-if="slip.company.logo" :src="`/images/${slip.company.logo}`" alt="" class="logo" />
          <div class="company">{{ slip.company.name }}</div>
          <div class="title">{{ $t('Payslip') }} — {{ slip.run.month }}</div>
          <div v-if="slip.run.status !== 'paid'" class="draft">{{ $t('Run_Status_' + slip.run.status) }}</div>
        </div>

        <table class="info">
          <tr><th>{{ $t('Employee') }}</th><td>{{ slip.employee.name }}</td></tr>
          <tr v-if="slip.employee.designation"><th>{{ $t('Designation') }}</th><td>{{ slip.employee.designation }}</td></tr>
          <tr v-if="slip.employee.branch"><th>{{ $t('Branch') }}</th><td>{{ slip.employee.branch }}</td></tr>
          <tr><th>{{ $t('Reference') }}</th><td>{{ slip.run.Ref }}<span v-if="slip.line.payroll_ref"> / {{ slip.line.payroll_ref }}</span></td></tr>
          <tr v-if="slip.run.paid_date"><th>{{ $t('Paid_On') }}</th><td>{{ slip.run.paid_date }}</td></tr>
        </table>

        <table class="days">
          <tr>
            <th>{{ $t('Working_Days') }}</th><th>{{ $t('Present_Days') }}</th><th>{{ $t('Leave') }}</th>
            <th>{{ $t('Holidays') }}</th><th>{{ $t('Absent_Days') }}</th>
          </tr>
          <tr>
            <td>{{ L.working_days }}</td><td>{{ L.present_days }}</td><td>{{ L.leave_days }}</td>
            <td>{{ L.holiday_days }}</td><td>{{ L.absent_days }}</td>
          </tr>
        </table>

        <table class="amounts">
          <tr><th>{{ $t('Basic_salary') }}</th><td>{{ money(L.base_salary) }}</td></tr>
          <tr v-for="(a, i) in bonuses" :key="'b' + i" class="plus"><th>{{ $t('Bonus') }}: {{ a.reason }}</th><td>+ {{ money(a.amount) }}</td></tr>
          <tr v-if="L.target_bonus > 0" class="plus"><th>{{ $t('Target_Bonus') }}</th><td>+ {{ money(L.target_bonus) }}</td></tr>
          <tr v-if="L.manual_adjustment > 0" class="plus"><th>{{ $t('Manual_Adjustment') }}</th><td>+ {{ money(L.manual_adjustment) }}</td></tr>
          <tr v-if="L.not_employed_deduction > 0" class="minus"><th>{{ $t('Not_Employed_Days', { n: L.not_employed_days }) }}</th><td>− {{ money(L.not_employed_deduction) }}</td></tr>
          <tr v-if="L.absence_deduction > 0" class="minus"><th>{{ $t('Absence_Days_Deduction', { n: L.absent_days }) }}</th><td>− {{ money(L.absence_deduction) }}</td></tr>
          <tr v-if="L.late_deduction > 0" class="minus"><th>{{ $t('Late_Minutes_Deduction', { n: L.late_minutes }) }}</th><td>− {{ money(L.late_deduction) }}</td></tr>
          <tr v-for="(a, i) in deductions" :key="'d' + i" class="minus"><th>{{ $t('Deduction') }}: {{ a.reason }}</th><td>− {{ money(a.amount) }}</td></tr>
          <tr v-if="L.manual_adjustment < 0" class="minus"><th>{{ $t('Manual_Adjustment') }}</th><td>− {{ money(-L.manual_adjustment) }}</td></tr>
          <tr v-if="L.advance_deduction > 0" class="minus"><th>{{ $t('Advance_Installment') }}</th><td>− {{ money(L.advance_deduction) }}</td></tr>
          <tr class="net"><th>{{ $t('Net_Pay') }}</th><td>{{ money(L.net_pay) }}</td></tr>
        </table>
        <p v-if="L.note" class="note">{{ L.note }}</p>

        <div class="sign">
          <div>{{ $t('Employee_Signature') }}</div>
          <div>{{ $t('Manager_Signature') }}</div>
        </div>
      </div>
    </a-spin>
  </div>
</template>

<script setup>
/**
 * Phase 4 – W2-B. Payslip print. HR: GET hr/payroll-lines/{id}/payslip;
 * «حسابي»: GET hr/me/payslips/{id} (own lines only). A4 or 80 mm receipt.
 */
import { ref, computed, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import { message } from 'ant-design-vue';
import { PrinterOutlined } from '@ant-design/icons-vue';
import PageHeader from '../../components/PageHeader.vue';
import { useFormat } from '../../composables/useFormat';
import http from '../../lib/http';
import { apiError } from '../../lib/apiError';

const { money } = useFormat();
const route = useRoute();
const isSelf = computed(() => route.name === 'my-payslip');

const loading = ref(true);
const slip = ref(null);
const format = ref('a4');
const L = computed(() => slip.value?.line || {});
const bonuses = computed(() => (slip.value?.adjustments || []).filter(a => a.type === 'bonus'));
const deductions = computed(() => (slip.value?.adjustments || []).filter(a => a.type === 'deduction'));

function print() {
  window.print();
}

onMounted(async () => {
  try {
    slip.value = await http.get(isSelf.value ? `hr/me/payslips/${route.params.id}` : `hr/payroll-lines/${route.params.id}/payslip`);
  } catch (e) {
    message.error(apiError(e));
  } finally {
    loading.value = false;
  }
});
</script>

<style scoped>
.payslip { background: #fff; color: #000; margin: 0 auto; padding: 24px; font-size: 14px; }
.payslip.a4 { max-width: 760px; }
.payslip.receipt { max-width: 300px; padding: 8px; font-size: 12px; }
.head { text-align: center; margin-bottom: 12px; }
.logo { max-height: 56px; max-width: 160px; }
.company { font-size: 18px; font-weight: 700; }
.title { font-size: 16px; margin-top: 4px; }
.draft { display: inline-block; margin-top: 4px; padding: 0 8px; border: 1px dashed #999; }
table { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
th, td { border: 1px solid #ddd; padding: 6px 8px; text-align: start; }
.receipt th, .receipt td { padding: 3px 4px; border-color: #bbb; }
.days th, .days td { text-align: center; }
.amounts td { text-align: end; white-space: nowrap; }
.plus td { color: #237804; }
.minus td { color: #a8071a; }
.net th, .net td { font-size: 16px; font-weight: 700; background: #fafafa; }
.note { font-size: 12px; color: #555; }
.sign { display: flex; justify-content: space-between; margin-top: 40px; }
.sign div { border-top: 1px solid #000; padding-top: 4px; min-width: 40%; text-align: center; }
.receipt .sign { margin-top: 24px; font-size: 11px; }

@media print {
  :global(.ant-layout-sider),
  :global(.ant-layout-header),
  :global(.page-header) {
    display: none !important;
  }
  .payslip { padding: 0; }
  .plus td, .minus td { color: #000; }
}
</style>
