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
    // NTSA licence categories from the Third Schedule of the Traffic (Driving Schools, Driving
    // Instructors and Driving Licences) Rules, Cap. 403 (L.N. 28 of 2020, as at 31 December 2022).
    // Platform admins can rename or switch off classes without a schema change.
    'licence_classes' => [
        ['AM', 'AM Moped', 'Mopeds up to 50 cc, no passengers or load. Minimum age 16.'],
        ['A1', 'A1 Light motorcycle', 'Motorcycles above 50 cc, load up to 60 kg, one passenger. Minimum age 18.'],
        ['A2', 'A2 Motorcycle taxi, courier and three-wheeler', 'Motorcycles above 50 cc, load up to 100 kg, one passenger. Covers A1. Minimum age 18.'],
        ['A3', 'A3 Three-wheeler', 'Three-wheeled motorcycles, load up to 100 kg, up to 3 passengers. Minimum age 18.'],
        ['B1', 'B1 Light vehicle (automatic)', 'Automatic cars up to 3,500 kg, up to 7 passengers. Minimum age 18.'],
        ['B2', 'B2 Light vehicle', 'Manual or automatic cars and goods vans up to 3,500 kg. Covers B1. Minimum age 18.'],
        ['B3', 'B3 Professional (taxi)', 'Taxicabs up to 3,500 kg, up to 7 passengers. Minimum age 21.'],
        ['C1', 'C1 Light truck', 'Trucks over 3,500 kg up to 7,500 kg. Minimum age 22, B2 held for 2 years.'],
        ['C', 'C Medium truck', 'Trucks over 7,500 kg. Minimum age 24, C1 held for 2 years.'],
        ['CE', 'CE Heavy truck with trailer', 'Heavy trucks with a heavy trailer or semi-trailer, articulated vehicles. Minimum age 28, C held for 4 years.'],
        ['CD', 'CD Hazardous goods', 'Heavy goods vehicles carrying hazardous materials. Minimum age 30, CE held for 2 years.'],
        ['D1', 'D1 Van', 'Vans with up to 14 passengers. Minimum age 22.'],
        ['D2', 'D2 Minibus', 'Buses with 14 to 32 passengers. Minimum age 25, D1 held for 3 years.'],
        ['D3', 'D3 Large bus', 'Buses with 33 or more passengers. Minimum age 30, D2 held for 3 years.'],
        ['D4', 'D4 Articulated bus', 'Articulated buses. D3 held for 3 years.'],
        ['DE', 'DE Bus with trailer', 'Category D vehicles with a trailer over 750 kg.'],
        ['E', 'E Special professional', 'Professional endorsement for categories C and D (EC1, EC, ECE, ED and others). Minimum age 21.'],
        ['F', 'F Drivers with disabilities', 'Adapted vehicle the driver is tested in. Minimum age 18, medical and disability certificates.'],
        ['G', 'G Plant and equipment', 'Industrial, construction and agricultural plant such as forklifts, graders and excavators.'],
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
        ['stk', 'STK push request'],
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
        ['refund', 'Refunded'],
        ['unmatch', 'Match undone'],
        ['dismiss', 'Dismissed'],
        ['stk_push', 'M-Pesa request sent'],
        ['book', 'Booked'],
        ['reschedule', 'Moved'],
        ['complete', 'Marked done'],
        ['mark_missed', 'Marked missed'],
        ['cancel', 'Cancelled'],
        ['override_clash', 'Booked over a clash'],
        ['resolve', 'Resolved'],
        ['send_link', 'Learner link sent'],
    ],
    'mpesa_environments' => [
        ['sandbox', 'Sandbox (testing)', 'Daraja sandbox. No real money moves.'],
        ['production', 'Live', 'Real M-Pesa payments.'],
    ],
    'mpesa_shortcode_types' => [
        ['paybill', 'Paybill', 'Learners pay to a Paybill number with their learner number as the account.'],
        ['till', 'Till (Buy Goods)', 'Learners pay to a Till number; payments are matched by phone.'],
    ],
    'mpesa_callback_types' => [
        ['stk', 'STK push result'],
        ['c2b_validation', 'Paybill or Till validation'],
        ['c2b_confirmation', 'Paybill or Till payment'],
    ],
    'mpesa_stk_statuses' => [
        ['pending', 'Waiting for the PIN'],
        ['paid', 'Paid'],
        ['failed', 'Not paid'],
    ],
    'refund_methods' => [
        ['cash', 'Cash'],
        ['mpesa', 'M-Pesa'],
        ['bank', 'Bank'],
    ],
    'sms_statuses' => [
        ['queued', 'Queued'],
        ['sent', 'Sent'],
        ['delivered', 'Delivered'],
        ['failed', 'Failed'],
    ],
    'sms_types' => [
        ['receipt', 'Receipt'],
        ['reminder', 'Reminder'],
        ['alert', 'Alert'],
        ['one_time_code', 'One-time code'],
        ['other', 'Other'],
    ],
    'alert_types' => [
        ['insurance_expiry', 'Insurance expiry', 'A car\'s insurance runs out soon or has run out.'],
        ['inspection_expiry', 'Inspection expiry', 'A car\'s inspection runs out soon or has run out.'],
        ['instructor_licence_expiry', 'Instructor licence expiry', 'An instructor\'s NTSA licence runs out soon or has run out.'],
        ['school_licence_expiry', 'School licence expiry', 'The school\'s NTSA licence runs out soon or has run out.'],
        ['instructor_count', 'Too few instructors', 'A branch has fewer qualified instructors than the minimum.'],
    ],
    'lesson_types' => [
        ['practical', 'Practical', 'Driving lesson in a car of the course class.'],
        ['theory', 'Theory', 'Classroom lesson; no car.'],
        ['mock_test', 'Mock test', 'Practice NTSA test in a car.'],
    ],
    'lesson_statuses' => [
        ['booked', 'Booked'],
        ['done', 'Done'],
        ['missed', 'Missed'],
        ['cancelled', 'Cancelled'],
    ],
];
