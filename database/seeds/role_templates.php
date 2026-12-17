<?php

declare(strict_types=1);

// Default role templates, copied into each school when it is created.
// Schools edit their copies freely, except the locked owner role, which always
// holds every school permission. Platform roles are for the DerevaDesk team.
//
// permissions:
//   '*'                         every school permission
//   ['only' => [codes]]         exactly these codes (a code ending in '.*' means the whole module)
//   ['all_except' => [codes]]   every school permission except these (wildcards allowed)
//   ['platform' => [codes]]     platform permissions (wildcards allowed)

return [
    'owner' => [
        'name' => 'Owner',
        'description' => 'Runs the whole school: money, branches, staff, roles and settings.',
        'all_branches' => true,
        'locked' => true,
        'platform' => false,
        'permissions' => '*',
    ],
    'branch_manager' => [
        'name' => 'Branch manager',
        'description' => 'Runs one branch: enrolments, payments, lessons, cars and staff.',
        'all_branches' => false,
        'locked' => false,
        'platform' => false,
        'permissions' => ['all_except' => [
            'roles.create', 'roles.update', 'roles.delete',
            'subscription.*', 'mpesa.credentials_manage', 'audit.*', 'learners.erase',
            'settings.manage', 'settings.branding_manage', 'settings.reminders_manage', 'settings.setup',
            'branches.create', 'branches.delete', 'branches.restore',
            'dashboard.view_all_branches', 'diary.view_all_branches', 'compliance.school_licence_update',
            'public_page.manage',
        ]],
    ],
    'accounts_clerk' => [
        'name' => 'Accounts clerk',
        'description' => 'Records and matches payments, issues receipts and chases balances.',
        'all_branches' => false,
        'locked' => false,
        'platform' => false,
        'permissions' => ['only' => [
            'dashboard.view', 'learners.view', 'learners.view_contact', 'enrolments.view', 'payment_plans.view',
            'payments.view', 'payments.record', 'payments.edit_reference', 'payments.resend_receipt', 'payments.export',
            'mpesa.stk_push', 'mpesa.callbacks_view', 'mpesa.match', 'reports.cash_daily', 'reports.balances',
            'applications.view', 'applications.admit', 'applications.reject', 'enquiries.view', 'enquiries.update',
        ]],
    ],
    'instructor' => [
        'name' => 'Instructor',
        'description' => 'Sees their own lessons, marks them done and adds notes.',
        'all_branches' => false,
        'locked' => false,
        'platform' => false,
        'permissions' => ['only' => [
            'dashboard.view_own', 'lessons.view_own', 'lessons.complete_own', 'lessons.note_own', 'learners.view_contact',
        ]],
    ],
    'viewer' => [
        'name' => 'Viewer',
        'description' => 'Read-only dashboards and reports, without personal ID numbers.',
        'all_branches' => true,
        'locked' => false,
        'platform' => false,
        'permissions' => ['only' => [
            'dashboard.view', 'dashboard.view_all_branches', 'branches.view', 'staff.view', 'courses.view',
            'learners.view', 'enrolments.view', 'payment_plans.view', 'payments.view', 'lessons.view',
            'diary.view_branch', 'diary.view_all_branches', 'instructors.view', 'vehicles.view',
            'compliance.view', 'compliance.alerts_view', 'reports.cash_daily', 'reports.balances',
            'reports.lessons_per_instructor', 'reports.collections_trend', 'reports.pass_rates',
            'applications.view', 'enquiries.view',
        ]],
    ],

    'platform_admin' => [
        'name' => 'Platform admin',
        'description' => 'Full access to the platform admin portal.',
        'all_branches' => true,
        'locked' => true,
        'platform' => true,
        'permissions' => ['platform' => ['platform.*']],
    ],
    'platform_support' => [
        'name' => 'Support',
        'description' => 'Views schools, keeps support notes and opens a school as support.',
        'all_branches' => true,
        'locked' => false,
        'platform' => true,
        'permissions' => ['platform' => ['platform.schools.view', 'platform.schools.impersonate', 'platform.support.*']],
    ],
    'platform_billing' => [
        'name' => 'Billing',
        'description' => 'Plans, invoices, trials and SMS credit.',
        'all_branches' => true,
        'locked' => false,
        'platform' => true,
        'permissions' => ['platform' => ['platform.schools.view', 'platform.schools.change_plan', 'platform.plans.*', 'platform.invoices.*', 'platform.payments.*', 'platform.trials.extend', 'platform.sms_credit.*']],
    ],
];
