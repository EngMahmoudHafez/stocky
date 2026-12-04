<?php

// Phase 4 – W2-B: HR messages (GPS attendance, advances, payroll runs, targets, self-service)
return [
    'forbidden' => 'You do not have permission for this action.',
    'not_linked' => 'Your login is not linked to an employee. Ask a manager to link it from the employee screen.',
    'user_already_linked' => 'This user is already linked to another employee (:name).',

    'already_clocked_today' => 'You already clocked in and out today.',
    'gps_no_branch' => 'The employee has no branch, so GPS attendance is not possible. Ask a manager to set your branch.',
    'gps_branch_no_location' => 'Branch ":branch" has no saved location. A manager must save it first.',
    'gps_required' => 'Allow the browser to read your location to clock in.',
    'gps_outside' => 'You are about :distance m from branch ":branch"; the allowed distance is :radius m. Clock in from inside the branch.',

    'insufficient_balance' => 'The account balance is not enough for this amount.',
    'advance_installments_invalid' => 'Enter the number of installments or the installment amount.',
    'advance_has_recoveries' => 'Installments of this advance were already deducted in payroll, so it cannot be cancelled or edited.',
    'adjustment_locked' => 'This item is part of an approved payroll run and cannot be changed.',

    'run_exists' => 'A payroll run for the same month and branch already exists.',
    'run_locked' => 'This run is approved and cannot be edited. You can only unapprove it before paying.',
    'run_not_draft' => 'The run must be a draft.',
    'run_not_approved' => 'Approve the run before paying it.',
    'run_already_paid' => 'This run was already paid.',
    'run_empty' => 'This run has no employees.',
    'employee_in_other_run' => 'Employee :name is already in another run for this month.',
    'payroll_from_run' => 'This salary was paid by payroll run :ref and cannot be edited or deleted here.',
    'advance_deduction_too_big' => 'The advance deduction is more than the employee still owes (:remaining).',

    'target_exists' => 'A target already exists for this month.',
    'target_scope_invalid' => 'Choose an employee or a branch for the target.',
    'target_percent_branch' => 'A branch bonus must be a fixed amount per employee.',

    'leave_not_pending' => 'Only a request still under review can be cancelled.',
    'leave_insufficient' => 'Not enough leave balance (:remaining days left).',
    'leave_no_working_days' => 'This period has none of your working days.',
];
