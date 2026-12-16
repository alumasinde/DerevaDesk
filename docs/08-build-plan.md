# Build plan

Each phase ends with something a real school can use, so pilots can start after Phase 2. Docker, CI, tests and migrations are in place from the first commit of code, following the ticket254 setup. Progress is tracked in [progress.md](../progress.md).

| Phase | Name | Delivers |
| --- | --- | --- |
| 0 | Validate | Talk to five owners, confirm the pain and the price, and sign two pilot schools |
| 1 | Core | Tenants, branches, users and RBAC; courses, learners and enrolments; manual payments and receipts |
| 2 | Money | Daraja STK push and Paybill/Till callbacks, matching, SMS receipts and balance reminders. Pilots start here |
| 3 | Lessons and fleet | Booking with clash checks, the instructor phone view, cars and instructors |
| 4 | Compliance and reports | Expiry alerts, the two-instructor check, daily cash and balances reports, CSV export |
| 5 | Self-serve | Public sign-up, plans and billing by M-Pesa, trial handling, and a status page |

## Phase 0: Validate

- Visit five driving school owners in Nairobi and Kiambu and ask the questions in the [product overview](01-product-overview.md#questions-to-ask-five-owners-before-building).
- Confirm the price range and who decides to pay.
- Sign two pilot schools: free for three months in exchange for feedback and a reference.

Exit: two signed pilots and notes from five owners. If owners will not pay monthly, revisit pricing before Phase 1 (see [risks](10-risks-and-open-questions.md)).

## Phase 1: Core

Work list (Proposed order):

1. Docker Compose dev setup (app, MariaDB 10.11, MySQL 8, Mailpit, Tailwind watcher) and the GitHub Actions workflow, before any feature code.
2. Project skeleton: front controller, router, PDO, `.env` with configurable names, Twig with the `app` global, Tailwind build with the brand tokens, error pages, Monolog, CI on MariaDB and MySQL 8.
3. Migrations runner and the first tables: lookup tables and their seeds, schools, branches, users (split names), RBAC tables with the permission catalogue and role templates, settings, audit_log.
4. Login, sessions, CSRF, rate limits, tenant middleware, permission middleware, and the owner's role editor (create roles, tick permissions, assign by branch).
5. Component library: button, search, table, form fields, feedback.
6. Courses, learners, enrolments and payment plans.
7. Manual payments (cash, bank) with receipts and balances.

Exit: a pilot school can enrol learners and record cash payments.

## Phase 2: Money

- Daraja STK push from the learner record.
- Paybill and Till (C2B) callbacks saved raw, matched by account number or phone.
- Review list for unmatched payments.
- SMS sender interface, SMS receipts, balance due and overdue reminders, `sms_log`.

Exit: pilots go live. Fees come in by M-Pesa and show on balances with an SMS receipt.

## Phase 3: Lessons and fleet

- Cars and instructors.
- Lesson booking with clash checks on instructor and car, and travel buffers.
- Diary by instructor or by car.
- Instructor phone view: today, mark done with a note, call or WhatsApp the learner.
- Learner link with one-time SMS code: balance, pay by STK push, lessons left, next lesson and test date (Proposed: the spec does not place this in a phase).

## Phase 4: Compliance and reports

- Expiry alerts 30 and 7 days ahead for insurance, inspection, instructor and school licences.
- Two-instructors-per-branch check.
- Owner dashboard as described in [UX and dashboard](04-ux-and-dashboard.md#owner-dashboard).
- Daily cash report, balances owed, lessons per instructor, CSV export.
- Rules: [Compliance and reports](13-compliance-and-reports.md).

## Phase 5: Self-serve

- Public sign-up with SMS confirmation and the 15-minute set-up flow.
- Plans, 30-day trials, billing by M-Pesa, suspension when unpaid.
- Platform admin portal: schools, plans, trials, SMS credit, support, system health.
- Public status page for the app, M-Pesa callbacks and SMS sending.

## After Phase 5

The [later features](03-features.md#later-features) list, in the order paying schools ask for them.
