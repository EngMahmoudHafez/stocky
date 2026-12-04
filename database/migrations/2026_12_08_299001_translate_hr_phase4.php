<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4 HR (W2-B) screen labels: GPS attendance, HR settings, advances,
 * bonuses/deductions, payroll runs and payslips, targets, «حسابي».
 * Upserts by (locale, key); rows the client edited (is_customized = 1) stay.
 */
return new class extends Migration
{
    private const ROWS = [
        // Permissions (role editor)
        'HR_Phase4' => ['ar' => 'الموارد البشرية: الحضور بالموقع والمرتبات والأهداف', 'en' => 'HR: GPS attendance, payroll and targets'],
        'hr_self_service' => ['ar' => 'حسابي (حضوري وإجازاتي ومرتبي)', 'en' => 'My account (own attendance, leave, payslips)'],
        'attendance_location' => ['ar' => 'عرض موقع تسجيل الحضور', 'en' => 'See attendance GPS location'],
        'hr_settings' => ['ar' => 'إعدادات الموارد البشرية ومواقع الفروع', 'en' => 'HR settings and branch locations'],
        'hr_advances' => ['ar' => 'سلف الموظفين', 'en' => 'Employee advances'],
        'hr_adjustments' => ['ar' => 'مكافآت وخصومات الموظفين', 'en' => 'Employee bonuses and deductions'],
        'hr_payroll_runs' => ['ar' => 'مسير المرتبات الشهري', 'en' => 'Monthly payroll runs'],
        'hr_targets' => ['ar' => 'الأهداف الشهرية', 'en' => 'Monthly targets'],

        // HR settings / GPS
        'HR_Settings' => ['ar' => 'إعدادات الموارد البشرية', 'en' => 'HR settings'],
        'GPS_Attendance' => ['ar' => 'الحضور بالموقع (GPS)', 'en' => 'GPS attendance'],
        'GPS_Enforce' => ['ar' => 'إلزام الحضور من جوه الفرع', 'en' => 'Require clock-in inside the branch'],
        'GPS_Enforce_Hint' => ['ar' => 'لو مفعّل: الموظف ميقدرش يسجل حضور أو انصراف غير وهو جوه دايرة الفرع. لو مقفول: التسجيل بيتقبل والموقع بيتحفظ لو موجود.', 'en' => 'On: employees can only clock in/out inside the branch circle. Off: any clock-in is accepted and the location is saved when available.'],
        'GPS_Default_Radius' => ['ar' => 'المسافة المسموحة الافتراضية', 'en' => 'Default allowed distance'],
        'GPS_Accuracy_Cap' => ['ar' => 'أقصى سماحية لدقة الموبايل', 'en' => 'Maximum GPS accuracy allowance'],
        'GPS_Accuracy_Cap_Hint' => ['ar' => 'دقة الـGPS بتتضاف للمسافة المسموحة لحد الرقم ده بس.', 'en' => 'The reported GPS accuracy is added to the allowed distance, up to this value.'],
        'GPS_Radius' => ['ar' => 'المسافة المسموحة (متر)', 'en' => 'Allowed distance (m)'],
        'Branch_Locations' => ['ar' => 'مواقع الفروع', 'en' => 'Branch locations'],
        'Branch_Locations_Hint' => ['ar' => 'افتح الصفحة دي من موبايل وانت واقف جوه الفرع، واضغط «استخدم موقعي الحالي»، وبعدين احفظ.', 'en' => 'Open this page on a phone inside the branch, press "Use my current location", then save.'],
        'Use_My_Location' => ['ar' => 'استخدم موقعي الحالي', 'en' => 'Use my current location'],
        'Show_On_Map' => ['ar' => 'على الخريطة', 'en' => 'On map'],
        'GPS_Read_Accuracy' => ['ar' => 'اتحدد الموقع بدقة حوالي {m} متر', 'en' => 'Location read, accuracy about {m} m'],
        'GPS_Not_Supported' => ['ar' => 'المتصفح ده مش بيدعم تحديد الموقع (أو الموقع مش شغال بـhttps).', 'en' => 'This browser cannot read the location (or the site is not on https).'],
        'GPS_Permission_Denied' => ['ar' => 'انت رفضت إذن الموقع. افتح إعدادات المتصفح واسمح بالموقع للموقع ده.', 'en' => 'Location permission was refused. Allow location for this site in the browser settings.'],
        'GPS_Timeout' => ['ar' => 'تحديد الموقع أخد وقت طويل. جرّب تاني وانت قريب من الشباك أو برّه.', 'en' => 'Reading the location took too long. Try again near a window or outside.'],
        'GPS_Unavailable' => ['ar' => 'مقدرناش نحدد موقعك. شغّل الـGPS وجرّب تاني.', 'en' => 'Could not read your location. Turn on GPS and try again.'],
        'GPS_Location' => ['ar' => 'الموقع', 'en' => 'Location'],
        'Payroll_Rules' => ['ar' => 'قواعد حساب المرتب', 'en' => 'Payroll rules'],
        'Absence_Deduction' => ['ar' => 'خصم أيام الغياب', 'en' => 'Deduct absent days'],
        'Absence_Deduction_Hint' => ['ar' => 'فعّلها بس لما الموظفين يبقوا بيسجلوا حضور كل يوم، وإلا كل يوم من غير تسجيل هيتحسب غياب.', 'en' => 'Turn on only once employees record attendance daily; otherwise every day without a record counts as absent.'],
        'Late_Deduction' => ['ar' => 'خصم دقايق التأخير', 'en' => 'Deduct late minutes'],
        'Late_Grace_Minutes' => ['ar' => 'دقايق سماح في اليوم', 'en' => 'Grace minutes per day'],

        // Employee form
        'Employee_Branch' => ['ar' => 'فرع الموظف', 'en' => 'Employee branch'],
        'Employee_Branch_Hint' => ['ar' => 'الفرع اللي الموظف بيسجل حضوره منه.', 'en' => 'The branch the employee clocks in at.'],
        'Employee_Login' => ['ar' => 'حساب الدخول', 'en' => 'Login account'],
        'Employee_Login_Hint' => ['ar' => 'المستخدم اللي الموظف بيدخل بيه على السيستم، عشان يشوف «حسابي» ويسجل حضوره.', 'en' => 'The user the employee signs in with, to use "My account" and clock in.'],

        // Attendance
        'Late_Time' => ['ar' => 'التأخير', 'en' => 'Late'],
        'Still_Clocked_In' => ['ar' => 'لسه في الشغل', 'en' => 'Still clocked in'],

        // My account
        'My_Account' => ['ar' => 'حسابي', 'en' => 'My account'],
        'My_Account_Not_Linked' => ['ar' => 'حسابك مش مربوط بموظف', 'en' => 'Your login is not linked to an employee'],
        'Clock_In' => ['ar' => 'تسجيل حضور', 'en' => 'Clock in'],
        'Clock_Out' => ['ar' => 'تسجيل انصراف', 'en' => 'Clock out'],
        'Clocked_In_At' => ['ar' => 'حضرت الساعة {time}', 'en' => 'Clocked in at {time}'],
        'Day_Done' => ['ar' => 'حضور {in} · انصراف {out} · {total} ساعة', 'en' => 'In {in} · Out {out} · {total} h'],
        'Not_Clocked_In' => ['ar' => 'لسه مسجلتش حضور النهارده', 'en' => 'Not clocked in today'],
        'Clock_GPS_Note' => ['ar' => 'لازم تكون جوه الفرع والـGPS شغال.', 'en' => 'You must be inside the branch with GPS on.'],
        'Clocked_In_Done' => ['ar' => 'اتسجل حضورك', 'en' => 'Clock-in saved'],
        'Clocked_Out_Done' => ['ar' => 'اتسجل انصرافك', 'en' => 'Clock-out saved'],

        // Advances, bonuses and deductions
        'Employee_Advances' => ['ar' => 'سلف الموظفين', 'en' => 'Employee advances'],
        'New_Advance' => ['ar' => 'سلفة جديدة', 'en' => 'New advance'],
        'Advances_Hint' => ['ar' => 'السلفة بتتصرف من الحساب اللي تختاره، ومش بتتسجل مصروف. بتتخصم أقساط من مسير المرتبات كل شهر، والقسط بيدخل في مصروف المرتبات بتاع الشهر ده.', 'en' => 'An advance is paid from the chosen account and is not an expense. Installments are deducted in each monthly payroll run and become part of that month\'s salary expense.'],
        'Advance_Status_active' => ['ar' => 'شغالة', 'en' => 'Active'],
        'Advance_Status_settled' => ['ar' => 'اتسددت', 'en' => 'Settled'],
        'Advance_Status_cancelled' => ['ar' => 'اتلغت', 'en' => 'Cancelled'],
        'Cancel_Advance' => ['ar' => 'إلغاء السلفة', 'en' => 'Cancel advance'],
        'Cancel_Advance_Confirm' => ['ar' => 'إلغاء السلفة {ref}؟ المبلغ هيرجع للحساب اللي اتصرف منه.', 'en' => 'Cancel advance {ref}? The amount returns to the account it was paid from.'],
        'Advance_Plan' => ['ar' => 'طريقة السداد', 'en' => 'Repayment'],
        'Installments_Count' => ['ar' => 'عدد الأقساط', 'en' => 'Installments'],
        'Installment_Amount' => ['ar' => 'قيمة القسط', 'en' => 'Installment amount'],
        'First_Deduction_Month' => ['ar' => 'أول شهر خصم', 'en' => 'First deduction month'],
        'Next_Month' => ['ar' => 'الشهر الجاي', 'en' => 'Next month'],
        'Advance_Plan_Preview' => ['ar' => '{n} قسط × {amount}', 'en' => '{n} installments × {amount}'],
        'Paid_From_Account' => ['ar' => 'اتصرفت من حساب', 'en' => 'Paid from account'],
        'Advance_Account_Hint' => ['ar' => 'اصرف من الخزنة، مش من درج كاشير وورديته مفتوحة.', 'en' => 'Pay from the treasury, not from an open cashier drawer.'],
        'Recovered' => ['ar' => 'اتخصم', 'en' => 'Recovered'],
        'Remaining' => ['ar' => 'الباقي', 'en' => 'Remaining'],
        'Approved_By' => ['ar' => 'وافق عليها', 'en' => 'Approved by'],
        'Bonuses_Deductions' => ['ar' => 'المكافآت والخصومات', 'en' => 'Bonuses and deductions'],
        'Bonus' => ['ar' => 'مكافأة', 'en' => 'Bonus'],
        'Deduction' => ['ar' => 'خصم', 'en' => 'Deduction'],
        'In_Payroll' => ['ar' => 'دخلت المسير', 'en' => 'In payroll'],
        'Payroll_Month' => ['ar' => 'شهر المرتب', 'en' => 'Payroll month'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('translations')) {
            return;
        }
        $customized = Schema::hasColumn('translations', 'is_customized')
            ? DB::table('translations')->where('is_customized', 1)->get(['locale', 'key'])->map(fn ($r) => $r->locale.'|'.$r->key)->all()
            : [];

        $rows = [];
        foreach (self::ROWS as $key => $values) {
            foreach ($values as $locale => $value) {
                if (! in_array($locale.'|'.$key, $customized, true)) {
                    $rows[] = ['locale' => $locale, 'key' => $key, 'value' => $value, 'created_at' => now(), 'updated_at' => now()];
                }
            }
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('translations')->upsert($chunk, ['locale', 'key'], ['value', 'updated_at']);
        }
    }

    public function down(): void
    {
        // Labels only; nothing to undo.
    }
};
