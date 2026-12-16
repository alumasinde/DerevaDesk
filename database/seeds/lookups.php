<?php

declare(strict_types=1);

// Lookup values, inserted by `code` and left alone if they already exist.
// Platform admins can rename them later; code never changes.
// Format: table => [[code, name, description?], ...] in display order.

return [
    'school_statuses' => [
        ['trial', 'Trial'],
        ['active', 'Active'],
        ['suspended', 'Suspended'],
        ['cancelled', 'Cancelled'],
    ],
    // NTSA classes under the current curriculum. To confirm against NTSA's own list before
    // the first pilot; platform admins can add or rename classes without a schema change.
    'licence_classes' => [
        ['A1', 'A1 Moped', 'Mopeds'],
        ['A2', 'A2 Motorcycle', 'Light motorcycles'],
        ['A3', 'A3 Motorcycle taxi or courier', 'Commercial motorcycles'],
        ['B1', 'B1 Light vehicle (automatic)', 'Cars, automatic'],
        ['B2', 'B2 Light vehicle (manual)', 'Cars, manual'],
        ['B3', 'B3 Professional light vehicle', 'Taxis and light commercial'],
        ['C1', 'C1 Light truck', 'Light trucks'],
        ['C', 'C Medium truck', 'Medium trucks'],
        ['CE', 'CE Heavy truck with trailer', 'Prime movers and trailers'],
        ['D1', 'D1 Van', 'Passenger vans'],
        ['D2', 'D2 Minibus', 'Minibuses'],
        ['D3', 'D3 Bus', 'Large buses'],
        ['F', 'F Persons with disabilities', 'Adapted vehicles'],
        ['G', 'G Industrial and construction', 'Plant and machinery'],
    ],
    'genders' => [
        ['female', 'Female'],
        ['male', 'Male'],
        ['prefer_not_to_say', 'Prefer not to say'],
    ],
    'id_document_types' => [
        ['national_id', 'National ID'],
        ['passport', 'Passport'],
        ['alien_id', 'Alien ID'],
        ['birth_certificate', 'Birth certificate'],
    ],
    'enrolment_statuses' => [
        ['active', 'Active'],
        ['on_hold', 'On hold'],
        ['completed', 'Completed'],
        ['withdrawn', 'Withdrawn'],
    ],
    'payment_plan_types' => [
        ['instalments', 'Deposit and instalments'],
        ['pay_as_you_go', 'Pay as you go'],
        ['full', 'Pay in full'],
    ],
    'payment_methods' => [
        ['cash', 'Cash'],
        ['bank', 'Bank'],
        ['mpesa_stk', 'M-Pesa (STK push)'],
        ['mpesa_paybill', 'M-Pesa Paybill'],
        ['mpesa_till', 'M-Pesa Till'],
    ],
    'payment_statuses' => [
        ['recorded', 'Recorded'],
        ['reversed', 'Reversed'],
        ['refunded', 'Refunded'],
    ],
    'match_methods' => [
        ['account_number', 'Account number'],
        ['phone', 'Phone'],
        ['manual', 'Manual'],
    ],
    'test_results' => [
        ['pending', 'Pending'],
        ['passed', 'Passed'],
        ['failed', 'Failed'],
        ['absent', 'Absent'],
    ],
    'audit_actions' => [
        ['create', 'Created'],
        ['update', 'Updated'],
        ['delete', 'Deleted'],
        ['restore', 'Restored'],
        ['login', 'Logged in'],
        ['logout', 'Logged out'],
        ['login_failed', 'Failed login'],
        ['match', 'Matched'],
        ['reverse', 'Reversed'],
        ['export', 'Exported'],
        ['permission_change', 'Permissions changed'],
        ['role_assign', 'Role assigned'],
        ['role_revoke', 'Role removed'],
        ['password_reset', 'Password reset'],
        ['password_change', 'Password changed'],
    ],
];
