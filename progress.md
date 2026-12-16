# DerevaDesk progress

Tracks every phase and feature from the [build plan](docs/08-build-plan.md). Tick an item only when it works end to end on `main` with tests passing in CI, and update this file in the same commit as the code.

**Status (16 Dec 2026):** Docker, CI, Phase 1 (core), Phase 2 (M-Pesa, SMS, refunds), Phase 3 (cars, instructors, lessons, diary, instructor view, learner link) and Phase 4 (compliance alerts, dashboards, reports, CSV exports) are built and tested on MariaDB 10.11 and MySQL 8, against a faked Daraja and SMS provider. Going live needs each school's Daraja keys and an SMS provider account. `bin/seed --demo` adds a demo school with fake people, DEMO plates and lessons, and three fake platform staff. Phase 5 (self-serve) is built too: plan limits and features, public sign-up with an SMS code and a set-up checklist, 30-day trials, subscription invoices paid by M-Pesa to the platform's own shortcode (from `.env`), suspension when unpaid, the platform admin portal (with platform staff, platform roles, lookup lists, and adding, deleting and restoring schools) and a public status page. Going live with billing also needs the platform's Daraja keys. Next: Phase 0 visits and a Daraja sandbox run with real sandbox keys.

Legend: `[x]` done · `[ ]` not started. Add `(in progress)` after an item while it is being built.

## Docs

- [x] README and docs index
- [x] Product overview, users and portals, features, UX and dashboard
- [x] UI components, data model, architecture, build plan, contributing and CI
- [x] Lookup tables instead of ENUMs; first, middle and last names
- [x] Dynamic roles and permission catalogue
- [x] Configurable names in `.env`
- [x] Brand palette, fonts and theme confirmed (final, 16 Dec 2026)
- [x] Docker and CI plan
- [x] This progress file

## Foundation: Docker and CI

DerevaDesk runs in Docker for local development and CI, with GitHub Actions for CI from the first commit of code. See [Contributing and CI](docs/09-contributing-and-ci.md#docker).

- [x] `Dockerfile` for the app: PHP 8.2 with Apache, `pdo_mysql`, `intl`, `mbstring`, `opcache`, Composer
- [x] `docker-compose.yml`: app, MariaDB 10.11, MySQL 8 (profile), Mailpit, Tailwind watcher
- [x] `.env.example` with configurable names and Docker database settings
- [x] `make` or `bin/` shortcuts: up, down, migrate, seed, test, shell
- [x] GitHub Actions: Composer validate, PHP lint, migrate and PHPUnit on MariaDB 10.11 and MySQL 8
- [x] GitHub Actions: Tailwind build with the pinned CLI version
- [x] Local runs without Docker: `composer setup`, `composer dev` (built-in server, background jobs, Tailwind watcher) and scripts for serve, migrate, seed, cron, css, test and lint, on Windows, Linux and macOS
- [x] GitHub Actions: Docker image build check
- [x] Production image and deploy script for the VPS
- [x] Daily database backup off the server

## Phase 0: Validate

- [ ] Visit five driving school owners in Nairobi and Kiambu
- [ ] Record answers to the six owner questions
- [ ] Confirm price range and who decides to pay
- [ ] Sign two pilot schools (free for three months for feedback and a reference)

## Phase 1: Core

- [x] Front controller and regex router with named routes
- [x] PDO database layer, config from `.env`, Twig with the `app` global
- [x] Error pages 403, 404, 419, 429, 500, 503 with reference codes; Monolog logging
- [x] Migrations runner and idempotent seeds
- [x] Lookup tables and seeds (statuses, types, methods, licence classes)
- [x] Schools, branches, users, settings, audit log
- [x] Login, sessions, CSRF, rate limits
- [x] Tenant middleware and repository scoping by `school_id` and branch
- [x] Permission catalogue, role templates, permission middleware
- [x] Owner's role editor: create roles, tick permissions, assign by branch
- [x] Staff management
- [x] Component library: button, search, table, form fields, feedback
- [x] Tailwind build with brand tokens
- [x] Courses per licence class with prices
- [x] Learners (first, middle, last name) with learner numbers
- [x] Enrolments and payment plans (deposit and instalments, pay as you go)
- [x] Manual payments (cash, bank), receipts and balances
- [x] Tenant isolation tests

**Exit:** a pilot school can enrol learners and record cash payments.

## Phase 2: Money

- [x] Encrypted Daraja credentials per school
- [x] STK push from the learner record
- [x] Paybill and Till callbacks saved raw in `mpesa_callbacks`
- [x] Matching job by account number or phone, idempotent on M-Pesa receipt
- [x] Review list for unmatched payments, manual match with audit
- [x] SMS sender interface and provider, `sms_log` with cost per school
- [x] SMS receipts
- [x] Balance due and overdue reminders
- [x] Cron runner with job lock
- [x] Refunds against a payment, partial or full, with audit
- [ ] Tried end to end on the Daraja sandbox with real sandbox keys (needs a Daraja account)

**Exit:** pilots go live; M-Pesa fees show on balances with an SMS receipt.

## Phase 3: Lessons and fleet

- [x] Vehicles with plate, class, insurance and inspection expiry
- [x] Instructors with licence number, expiry and classes taught
- [x] Lesson booking with clash checks on instructor and car, and travel buffers
- [x] Diary by instructor and by car, with drag and drop
- [x] Instructor phone view: today, mark done with note, call or WhatsApp learner
- [x] Learner link with one-time SMS code: balance, pay by STK push, lessons left, next lesson, test date

## Phase 4: Compliance and reports

- [x] Expiry alerts 30 and 7 days ahead (insurance, inspection, instructor and school licences)
- [x] Two-instructors-per-branch check
- [x] Plan car limit enforced when adding or restoring a car
- [x] SMS with a code or link keeps only the masked copy, also when sent later from the queue
- [x] Owner dashboard: top numbers, needs action, today, trends, branch table
- [x] Branch manager dashboard
- [x] Daily cash report, balances owed, lessons per instructor
- [x] CSV export of learners and payments (and of each report)

## Phase 5: Self-serve

- [x] Plan branch limit and plan features (compliance, reports, owner dashboard) enforced for every role
- [x] Public sign-up with SMS confirmation and guided 15-minute set-up
- [x] Plans, 30-day trials, billing by M-Pesa, suspension when unpaid (see docs/14-self-serve-and-billing.md)
- [x] Platform admin portal: schools, plans, trials, SMS credit, support, system health
- [x] Platform portal: platform staff and platform roles with granular permissions
- [x] Platform portal: lookup lists (rename, reorder, add and switch off values on open lists)
- [x] Platform portal: add a school, delete it safely (typed name, reason, soft delete, logged) and restore it
- [x] Public status page: app, M-Pesa callbacks, SMS sending

## Privacy and consent

- [x] Terms of service and privacy policy pages at /terms and /privacy, filled in from .env (empty values show as marked placeholders)
- [x] Unticked consent box on sign-up; the versions each owner accepted are recorded, and a copy of the links goes by SMS
- [x] Owners accept a new version once when LEGAL_TERMS_VERSION or LEGAL_PRIVACY_VERSION changes
- [x] Marketing messages are opt-in (unticked on sign-up), with a switch on each user's account page
- [x] Learners under 18 need a parent or guardian on record and their consent
- [x] Erase a learner's personal details on request (typed learner number, reason, logged; payments and receipts kept)
- [x] Owner closes the school's account (typed name, reason, logged); platform staff can reopen it while the data is kept
- [x] Retention job erases a closed school's personal details after RETENTION_DAYS_AFTER_CLOSURE (off when empty)
- [x] Database backups encrypted with AES-256; bin/decrypt-backup restores them
- [ ] Fill in the legal placeholders in .env and set the first versions (owner's decision; see docs/15-privacy-and-consent.md)

## Production audit (16 December 2026)

- [x] Security and bug review of the whole codebase; findings and fixes in docs/AUDIT-2026-12-16.md
- [ ] Set TRUSTED_PROXIES and MPESA_ALLOWED_IPS on the server, then run bin/preflight
- [ ] Daraja sandbox run end to end, a browser look-through, and a lawyer's read of the legal texts

## Later features

- [ ] Online theory tests in English and Swahili
- [ ] Public enrolment page per school with M-Pesa deposit
- [ ] Instructor pay and monthly payslips
- [ ] Fuel and car expense log with cost per lesson
- [ ] Lead tracking (Facebook, WhatsApp, walk-ins)
- [ ] Certificates and completion letters as PDF
- [ ] eCitizen helper, if NTSA allows it
- [ ] WhatsApp reminders
- [ ] Dark mode and keyboard shortcuts for office staff
