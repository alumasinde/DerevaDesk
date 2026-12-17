# Data model

## Rules for every table

- Every tenant table carries `school_id`, and every table has `created_at`, `updated_at` and `deleted_at` for soft deletes.
- One database for all schools. Tenant scoping is done in the repository layer: every query on a tenant table filters by `school_id` (and by `branch_id` where the user is limited to one branch). See [Architecture](07-architecture.md#multi-tenancy).
- Soft deletes everywhere: repositories add `deleted_at IS NULL` by default. Nothing a school created is hard-deleted from the app.
- Changes that matter (payments, matches, enrolment status, role and permission changes, settings) write a row to `audit_log`.
- **No `ENUM` columns, anywhere.** A column that holds one of a set of values (a status, a kind, a method, a class) is a foreign key to a lookup table. Adding a value is a seed or an admin action, never a schema change, and both MariaDB and MySQL 8 treat it the same way.
- **People's names are split** into `first_name`, `middle_name` (nullable) and `last_name`. There is no single `name` column for a person. Organisations (schools, branches) keep a plain `name`.
- Booleans are `TINYINT(1)` flags (`is_active`, `is_matched`), not lookups and not `ENUM('yes','no')`.

## Lookup tables

Every lookup table has the same shape, so one repository class and one admin screen can manage them all:

| Column | Notes |
| --- | --- |
| `id` | Primary key, referenced by foreign keys |
| `code` | Stable machine key, unique, used in code and seeds (for example `overdue`). Never shown to users and never renamed |
| `name` | Label shown in the app, editable |
| `description` | Optional help text |
| `sort_order` | Order in dropdowns and filters |
| `is_active` | Hides a value from new records without breaking old ones |
| `created_at`, `updated_at`, `deleted_at` | As on every table |

Code refers to lookup values by `code`, through constants (for example `LessonStatus::DONE = 'done'`) resolved to ids once per request and cached, never by hard-coded ids.

| Lookup table | Used by | Seeded values (Proposed) |
| --- | --- | --- |
| `school_statuses` | `schools.school_status_id` | trial, active, suspended, cancelled |
| `plans` | `schools.plan_id` | starter, standard, multi_branch (with price per branch, car limit and features; see below) |
| `licence_classes` | `courses`, `vehicles`, `instructor_licence_classes` | NTSA licence categories AM to G from the Third Schedule of the Traffic (Driving Schools, Driving Instructors and Driving Licences) Rules, Cap. 403 |
| `genders` | `learners.gender_id` (optional) | female, male, prefer_not_to_say |
| `id_document_types` | `learners.id_document_type_id` | national_id, passport, alien_id, birth_certificate |
| `enrolment_statuses` | `enrolments.enrolment_status_id` | active, completed, withdrawn, on_hold |
| `payment_plan_types` | `payment_plans.payment_plan_type_id` | instalments, pay_as_you_go, full |
| `payment_methods` | `payments.payment_method_id` | mpesa_stk, mpesa_paybill, mpesa_till, cash, bank |
| `payment_statuses` | `payments.payment_status_id` | recorded, reversed, refunded |
| `match_methods` | `payments.match_method_id` | account_number, phone, manual, stk |
| `mpesa_callback_types` | `mpesa_callbacks.mpesa_callback_type_id` | stk, c2b_validation, c2b_confirmation |
| `mpesa_environments` | `mpesa_credentials.mpesa_environment_id` | sandbox, production |
| `mpesa_shortcode_types` | `mpesa_credentials.mpesa_shortcode_type_id` | paybill, till |
| `mpesa_stk_statuses` | `mpesa_stk_requests.mpesa_stk_status_id` | pending, paid, failed |
| `refund_methods` | `payment_refunds.refund_method_id` | cash, mpesa, bank |
| `lesson_types` | `lessons.lesson_type_id`, `course_lesson_plans`, `licence_class_lesson_defaults` | theory, yard, practical, mock_test (carries rule flags: `needs_vehicle`, `needs_pdl`, `counts_toward_course`; see [Lessons and fleet](12-lessons-and-fleet.md#lesson-types-and-course-plans)) |
| `lesson_statuses` | `lessons.lesson_status_id` | booked, done, missed, cancelled |
| `test_results` | `enrolments.test_result_id` | pending, passed, failed, absent |
| `alert_types` | `alerts.alert_type_id` | insurance_expiry, inspection_expiry, instructor_licence_expiry, school_licence_expiry, instructor_count |
| `sms_statuses` | `sms_log.sms_status_id` | queued, sent, delivered, failed |
| `sms_types` | `sms_log.sms_type_id` | receipt, reminder, alert, one_time_code, billing, other |
| `invoice_statuses` | `invoices.invoice_status_id` | open, paid, void |
| `invoice_line_types` | `invoice_lines.invoice_line_type_id` | subscription, sms, sms_credit, adjustment |
| `audit_actions` | `audit_log.audit_action_id` | create, update, delete, restore, login, logout, match, reverse, export, permission_change, erase, close_account, reopen, accept_terms, marketing_change, retention_erase (and others) |
| `legal_document_types` | `legal_acceptances.legal_document_type_id` | terms, privacy |
| `guardian_relationships` | `learners.guardian_relationship_id` | parent, guardian, relative |
| `permission_modules` | `permissions.permission_module_id` | one row per module in the [permission catalogue](11-roles-and-permissions.md) |

These lookups are system-wide (no `school_id`) because the app's logic depends on their codes. Platform admins can rename them and change their order, and add or switch off values on the open lists (licence classes, genders, ID documents, refund methods, guardian relationships); schools cannot add values. If a school needs its own list later (for example expense categories), that table gets a `school_id` and its own management screen.

`lesson_types` is the one lookup that carries extra columns beyond the shared shape: the flags `needs_vehicle`, `needs_pdl` and `counts_toward_course` drive booking rules (see [Lessons and fleet](12-lessons-and-fleet.md#lesson-types-and-course-plans)). Renaming and reordering work like any lookup; the flag values are set by seeds, not the admin screen, because code reads them.

## Tables and key fields

| Table | Key fields |
| --- | --- |
| schools | name, slug, NTSA licence no., licence expiry, plan, status, trial end, paid until, suspension, set-up finished, closed at, closed by, close reason, data erased at |
| branches | school_id, name, town, phone |
| users | school_id, first_name, middle_name, last_name, phone, email, password_hash, marketing_opt_in (off by default) and when it changed, erased_at |
| roles, permissions, role_permissions, user_roles | Dynamic, DB-driven RBAC (see [Roles and permissions](11-roles-and-permissions.md)) |
| instructors | user_id, branch_id, NTSA instructor licence no., expiry, active |
| vehicles | branch_id, plate, licence class, insurance expiry, inspection expiry, active |
| courses | school_id, licence class, name, price, lessons (cached total of counted plan rows), theory_hours (deprecated), weeks |
| course_lesson_plans | school_id, course_id, lesson_type_id, lesson_count, minutes_per_lesson |
| licence_class_lesson_defaults | licence_class_id, lesson_type_id, lesson_count (platform table, no `school_id`: it holds system defaults, not tenant data) |
| learners | school_id, branch_id, first_name, middle_name, last_name, phone, ID no., date of birth, provisional licence no., expiry, guardian first, middle and last name, guardian phone, guardian relationship, guardian consent at and by whom, erased at, erased by, erase reason |
| legal_acceptances | school_id, user_id, document type (terms or privacy), version, accepted_at, IP (one row per document each time an owner accepts) |
| enrolments | learner_id, course_id, start date, NTSA test date, status, balance |
| payment_plans | enrolment_id, plan type, deposit, instalment amount, count, due day |
| payments | enrolment_id, amount, method, M-Pesa receipt, paid_at, matched_by |
| mpesa_credentials | school_id, sandbox or live, Paybill or Till, encrypted Daraja keys and passkey, callback token |
| mpesa_stk_requests | enrolment_id, phone, amount, checkout request id, status, payment_id |
| mpesa_callbacks | raw payload, receipt, amount, account ref, matched, needs review, duplicate, processed_at |
| payment_refunds | payment_id, amount, method, reference, reason, refunded_at, refunded_by |
| lessons | enrolment_id, instructor_id, vehicle_id, starts_at, ends_at, type, status, score (mock tests), is_extra (booked past the course plan), note |
| alerts | school_id, type, subject_id, due_on, sent_at |
| sms_log | school_id, phone, message, provider id, status, cost, dedupe key |
| invoices | school_id, invoice number (the M-Pesa account), plan, status, period, branches, total, paid, due date |
| invoice_lines | invoice_id, line type, description, quantity, unit price, amount |
| invoice_payments | invoice_id, school_id, amount, method, M-Pesa receipt (unique), recorded by |
| billing_callbacks | raw payload of callbacks to the platform shortcode, matched invoice, needs review, duplicate |
| billing_stk_requests | school_id, invoice_id, phone, amount, status, checkout request id |
| sms_credit_entries | school_id, amount (+ granted, − used), reason, invoice_id |
| account_credit_entries | school_id, amount (+ overpaid, − used, + given back by a void), reason, invoice_id, invoice_payment_id |
| signups | school name, town, plan, owner's first, middle and last name, phone, email, password hash, SMS code hash, expiry, tries, codes sent, IP, terms and privacy versions accepted, accepted at, marketing opt-in, completed at (not tenant data: no school yet; unfinished rows are cleared after 48 hours) |
| status_samples | status component, status level, sampled at (one reading every 5 minutes, kept 90 days; no school) |
| status_incidents | title, body, status component (null = whole service), status level, incident state, started, resolved, by whom (no school) |
| support_notes | school_id, body, created_by_user_id (platform staff notes on a school, never shown to the school) |
| job_runs | job name, last started and finished, last summary or error (one row per job) |
| audit_log | school_id, user_id, action, subject, at |

## Column draft (Proposed)

A starting point for the first migrations. Types and extra columns beyond the table above are suggestions; adjust them when writing the migrations. Every `*_id` column is a foreign key. Every table also has `created_at`, `updated_at` and `deleted_at`.

| Table | Columns |
| --- | --- |
| plans | lookup shape plus `price_per_branch` DECIMAL(12,2), `max_vehicles` SMALLINT NULL, `max_branches` SMALLINT NULL, `has_compliance` TINYINT(1), `has_reports` TINYINT(1), `has_owner_dashboard` TINYINT(1) |
| schools | `id`, `name`, `slug` (unique), `ntsa_licence_no`, `licence_expires_on` DATE, `plan_id`, `school_status_id`, `trial_ends_on` DATE, `paid_until` DATE NULL, `suspended_at`, `suspension_reason`, `suspended_by_billing` TINYINT(1), `setup_completed_at` DATETIME NULL (null shows the set-up checklist), `deleted_at`, `deleted_by_user_id` NULL, `delete_reason` NULL (a deleted school is kept and can be restored) |
| branches | `id`, `school_id`, `name`, `town`, `phone` |
| users | `id`, `school_id` (NULL for platform staff), `first_name`, `middle_name` NULL, `last_name`, `phone`, `email`, `password_hash`, `is_active`, `last_login_at` |
| instructors | `id`, `school_id`, `user_id`, `branch_id`, `licence_no`, `licence_expires_on`, `is_active` |
| instructor_licence_classes | `instructor_id`, `licence_class_id` (classes an instructor may teach) |
| vehicles | `id`, `school_id`, `branch_id`, `plate`, `licence_class_id`, `make_model`, `insurance_expires_on`, `inspection_expires_on`, `is_active` |
| courses | `id`, `school_id`, `licence_class_id`, `name`, `description`, `price` DECIMAL(12,2), `lessons` SMALLINT (cached sum of counted `course_lesson_plans` rows), `theory_hours` SMALLINT (deprecated, kept for history), `weeks` SMALLINT, `is_active` |
| course_lesson_plans | `id`, `school_id`, `course_id`, `lesson_type_id`, `lesson_count` SMALLINT, `minutes_per_lesson` SMALLINT NULL (falls back to the booking default); unique on (`course_id`, `lesson_type_id`) |
| licence_class_lesson_defaults | `id`, `licence_class_id`, `lesson_type_id`, `lesson_count` SMALLINT; unique on (`licence_class_id`, `lesson_type_id`). Platform table: no `school_id`, an allowed exception to the tenant rule because it stores system defaults for new courses |
| learners | `id`, `school_id`, `branch_id`, `learner_no` (unique per school, used as the M-Pesa account), `first_name`, `middle_name` NULL, `last_name`, `gender_id` NULL, `phone`, `id_document_type_id`, `id_number`, `date_of_birth` NULL, `provisional_licence_no`, `provisional_expires_on` |
| enrolments | `id`, `school_id`, `branch_id`, `learner_id`, `course_id`, `enrolment_status_id`, `starts_on`, `test_date`, `test_result_id`, `price` DECIMAL(12,2), `discount` DECIMAL(12,2), `balance` DECIMAL(12,2) |
| payment_plans | `id`, `school_id`, `enrolment_id`, `payment_plan_type_id`, `deposit`, `instalment_amount`, `instalment_count`, `due_day` |
| payments | `id`, `school_id`, `branch_id`, `enrolment_id`, `amount` DECIMAL(12,2), `payment_method_id`, `payment_status_id`, `mpesa_receipt` (unique when set), `reference`, `paid_at`, `match_method_id`, `matched_by_user_id` NULL (NULL when matched automatically), `mpesa_callback_id` NULL, `recorded_by_user_id` |
| mpesa_credentials | `id`, `school_id` (unique), `mpesa_environment_id`, `mpesa_shortcode_type_id`, `shortcode`, `till_number` NULL, `consumer_key_enc`, `consumer_secret_enc`, `passkey_enc` NULL, `callback_token_enc`, `callback_token_hash` (unique), `is_active`, `urls_registered_at`, `last_checked_at`, `last_check_ok` |
| mpesa_stk_requests | `id`, `school_id`, `branch_id`, `enrolment_id`, `phone`, `amount`, `account_ref`, `mpesa_stk_status_id`, `merchant_request_id`, `checkout_request_id`, `result_code`, `result_desc`, `mpesa_callback_id`, `payment_id`, `requested_by_user_id`, `completed_at` |
| mpesa_callbacks | `id`, `school_id`, `mpesa_callback_type_id`, `payload` LONGTEXT, `receipt`, `amount`, `account_ref`, `phone`, `payer_name`, `shortcode`, `transaction_at`, `checkout_request_id`, `ip_address`, `is_matched`, `needs_review`, `is_duplicate`, `payment_id`, `processed_at`, `attempts`, `error`, `reviewed_by_user_id`, `reviewed_at`, `review_note` |
| payment_refunds | `id`, `school_id`, `branch_id`, `payment_id`, `enrolment_id`, `amount` DECIMAL(12,2), `refund_method_id`, `reference`, `reason`, `refunded_at`, `refunded_by_user_id` |
| lessons | `id`, `school_id`, `branch_id`, `enrolment_id`, `instructor_id`, `vehicle_id` NULL (types whose `needs_vehicle` flag is 0), `lesson_type_id`, `lesson_status_id`, `starts_at`, `ends_at`, `score` TINYINT NULL (mock tests, out of 100), `is_extra` TINYINT(1) (booked beyond the course plan, billable separately), `note`, `booked_by_user_id`, `completed_at`, `completed_by_user_id` |
| learner_links | `id`, `school_id`, `learner_id`, `token_hash` (unique), `expires_at`, `code_hash` NULL, `code_expires_at`, `code_attempts`, `verified_at`, `last_used_at`, `sent_by_user_id`; see [Lessons and fleet](12-lessons-and-fleet.md#learner-link) |
| alerts | `id`, `school_id`, `branch_id` NULL (school licence), `alert_type_id`, `subject_type` (vehicle, instructor, school, branch), `subject_id`, `subject_label`, `due_on` NULL (instructor count), `opened_at`, `first_notice_sent_at`, `final_notice_sent_at`, `resolved_at`, `resolved_by_user_id` NULL (closed by itself), `resolution_note`; see [Compliance and reports](13-compliance-and-reports.md#expiry-alerts) |
| sms_log | `id`, `school_id`, `branch_id`, `sms_type_id`, `sms_status_id`, `phone`, `message`, `masked_message` NULL (replaces `message` once a message with a code or link has left), `sender_id`, `provider`, `provider_id`, `cost` DECIMAL(10,4), `segments`, `subject_type`, `subject_id`, `dedupe_key` (unique per school), `attempts`, `error`, `queued_by_user_id`, `sent_at` |
| job_runs | `id`, `job` (unique), `last_started_at`, `last_finished_at`, `last_ok`, `last_summary`, `last_error`, `runs` (platform table, no `school_id`) |
| audit_log | `id`, `school_id`, `user_id`, `audit_action_id`, `subject_type`, `subject_id`, `details` TEXT, `ip_address`, `at` |
| settings | `id`, `school_id`, `key`, `value` TEXT (school settings such as SMS sender name, reminder days, receipt footer) |

Roles and permissions tables are in [Roles and permissions](11-roles-and-permissions.md#tables).

Notes on the draft:

- `school_id` is added to child tables such as `payments` and `lessons` even though it could be reached through a join. That keeps tenant scoping a simple `WHERE school_id = ?` in every repository and lets indexes start with `school_id`.
- `enrolments.balance` is a stored figure updated in the same transaction as each payment, so lists of balances do not need to sum payments. A nightly check recomputes it from payments and logs any difference.
- `payments.mpesa_receipt` is unique, so a callback delivered twice cannot record the same payment twice.
- `enrolments.balance` = price − discount − payments (recorded or refunded) + refunds. A refunded payment keeps its row; `payment_refunds` holds what went back.
- `sms_log.cost` keeps four decimals because providers charge fractions of a shilling (for example KES 0.8000).
- Full names are built in one place (a `PersonName` helper and a Twig filter), so the order and spacing are the same on screens, receipts and SMS. Search matches any of the three parts.

## Indexes (Proposed)

- Every tenant table: an index starting with `school_id`, plus `deleted_at` where lists filter on it.
- `learners (school_id, learner_no)` unique; `learners (school_id, phone)` for matching by phone.
- `lessons (instructor_id, starts_at)` and `lessons (vehicle_id, starts_at)` for clash checks and the day view.
- `payments (school_id, paid_at)` for the daily cash report.
- `alerts (due_on, sent_at)` for the alert job.
- `learners (school_id, last_name, first_name)` for name search and sorting.
- A unique index on `code` in every lookup table.
- `mpesa_callbacks (is_matched, processed_at)` for the matching job and the review list; `mpesa_callbacks (school_id, receipt)` for duplicates.

## MariaDB 10.11 and MySQL 8 portability

One schema and one set of queries must run on both. CI runs every migration and test on both (see [Contributing and CI](09-contributing-and-ci.md)).

- Set `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci` on every table. MySQL 8's default collation `utf8mb4_0900_ai_ci` does not exist on MariaDB 10.11, so never rely on the server default.
- Store raw JSON (M-Pesa payloads) as `LONGTEXT` and decode it in PHP. The two servers store and query `JSON` columns differently.
- Do not use MariaDB-only syntax such as `INSERT ... RETURNING` or sequences; use `PDO::lastInsertId()`.
- Avoid `INSERT ... ON DUPLICATE KEY UPDATE` with row aliases (`AS new`), which MySQL 8.0.19+ supports and MariaDB does not. Prefer a select-then-write inside a transaction, or the plain `VALUES()` form.
- Use `DATETIME` for app times and store them in UTC; convert to Africa/Nairobi when showing. Avoid `TIMESTAMP` because of its 2038 limit and session time zone conversion.
- Money is `DECIMAL(12,2)`, never `FLOAT`.
- No `ENUM` or `SET` columns: `ENUM` sorts by position rather than label, and every new value needs an `ALTER TABLE`. Use lookup tables.
- Common table expressions and window functions are fine; both servers support them.

## Migrations (Proposed)

- Plain SQL files in `database/migrations`, numbered `0001_create_schools.sql`, `0002_...`, applied in order by a small PHP runner (`bin/migrate`) that records applied files in a `migrations` table.
- Migrations only move forward. A mistake is fixed by a new migration.
- Seeds for lookup tables, the permission catalogue and the default role templates live in `database/seeds`. Seeds are idempotent: they insert by `code` and leave existing rows alone.
