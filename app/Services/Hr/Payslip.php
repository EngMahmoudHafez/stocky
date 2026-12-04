<?php

declare(strict_types=1);

namespace App\Services\Hr;

use App\Models\PayrollRunLine;
use Illuminate\Support\Facades\DB;

/** Payslip data for one payroll run line (HR print and «حسابي»). */
class Payslip
{
    public static function present(PayrollRunLine $line): array
    {
        $line->loadMissing('run', 'employee.designation', 'employee.department');
        $employee = $line->employee;
        $settings = DB::table('settings')->whereNull('deleted_at')->first(['CompanyName', 'company_name_ar', 'CompanyPhone', 'CompanyAdress', 'logo']);
        $branch = $employee?->warehouse_id ? DB::table('warehouses')->where('id', $employee->warehouse_id)->value('name') : null;
        $payrollRef = $line->payroll_id ? DB::table('payrolls')->where('id', $line->payroll_id)->value('Ref') : null;
        $adjustments = DB::table('employee_adjustments')->whereIn('id', $line->details['adjustment_ids'] ?? [])
            ->get(['type', 'amount', 'reason']);

        return [
            'company' => [
                'name' => $settings->company_name_ar ?: ($settings->CompanyName ?? ''),
                'phone' => $settings->CompanyPhone ?? null,
                'address' => $settings->CompanyAdress ?? null,
                'logo' => $settings->logo ?? null,
            ],
            'run' => [
                'id' => $line->run->id,
                'Ref' => $line->run->Ref,
                'month' => substr((string) $line->run->month, 0, 7),
                'status' => $line->run->status,
                'paid_date' => $line->run->paid_date ? substr((string) $line->run->paid_date, 0, 10) : null,
            ],
            'employee' => [
                'id' => $employee?->id,
                'name' => $employee?->username,
                'designation' => $employee?->designation?->designation,
                'department' => $employee?->department?->department,
                'branch' => $branch,
            ],
            'line' => collect($line->toArray())->except(['details'])->all() + [
                'earned' => $line->earned(),
                'payroll_ref' => $payrollRef,
            ],
            'adjustments' => $adjustments,
            'targets' => $line->details['targets'] ?? [],
        ];
    }
}
