<?php

return [

    /*
    |--------------------------------------------------------------------------
    | API gating of switched-off modules
    |--------------------------------------------------------------------------
    |
    | App\Http\Middleware\EnsureModuleEnabled answers 403 for /api/<prefix>...
    | when settings.module_flags has that module key set to false (System
    | Settings → Modules). Keys match resources/src/config/modules.js; a
    | missing key or an empty map means enabled.
    |
    | Deliberately conservative: only stand-alone verticals whose endpoints
    | are not called by POS, sales, purchases, inventory, accounting, HR,
    | reports or the online store. Do NOT add core keys (accounting, Store,
    | hrm, promotions, commissions, EWallet, woocommerce, subscriptions,
    | documents, bookings, service) without checking every caller.
    |
    | Map: first path segment after /api/ => module key.
    |
    */

    'gated_api_prefixes' => [
        'hospital' => 'hospital',
        'school' => 'school',
        'fleet' => 'fleet',
        'mrp' => 'manufacturing',
        'recruit' => 'recruit',
        'meeting' => 'meeting',
        'marketing' => 'marketing',

        'projects' => 'projects',
        'project_milestones' => 'projects',
        'project_time_logs' => 'projects',
        'project_discussions' => 'projects',
        'project_documents' => 'projects',
        'project_issues' => 'projects',
        'tasks' => 'projects',
        'tasks_kanban' => 'projects',
        'task_change_status' => 'projects',
        'task_discussions' => 'projects',
        'task_documents' => 'projects',

        'assets' => 'assets',
        'assets_category' => 'assets',
        'assets_warehouses' => 'assets',
        'asset_assignments' => 'assets',
        'asset_maintenances' => 'assets',
        'asset_transfers' => 'assets',
    ],

];
