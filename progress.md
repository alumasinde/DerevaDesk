# DerevaDesk progress

Tracks every phase and feature from the [build plan](docs/08-build-plan.md). Tick an item only when it works end to end on `main` with tests passing in CI, and update this file in the same commit as the code.

**Status (16 Dec 2026):** docs written; no application code yet. Next: Phase 0 validation and the Phase 1 foundation.

Legend: `[x]` done · `[ ]` not started. Add `(in progress)` after an item while it is being built.

## Docs

- [x] README and docs index
- [x] Product overview, users and portals, features, UX and dashboard
- [x] UI components, data model, architecture, build plan, contributing and CI
- [x] Lookup tables instead of ENUMs; first, middle and last names
- [x] Dynamic roles and permission catalogue
- [x] Configurable names in `.env`
- [ ] Brand palette, fonts and theme confirmed (proposed, awaiting decision)
- [x] Docker and CI plan
- [x] This progress file

## Foundation: Docker and CI

DerevaDesk runs in Docker for local development and CI, with GitHub Actions for CI from the first commit of code. See [Contributing and CI](docs/09-contributing-and-ci.md#docker).

- [ ] `Dockerfile` for the app: PHP 8.2 with Apache, `pdo_mysql`, `intl`, `mbstring`, `opcache`, Composer
- [ ] `docker-compose.yml`: app, MariaDB 10.11, MySQL 8 (profile), Mailpit, Tailwind watcher
- [ ] `.env.example` with configurable names and Docker database settings
- [ ] `make` or `bin/` shortcuts: up, down, migrate, seed, test, shell
- [ ] GitHub Actions: Composer validate, PHP lint, migrate and PHPUnit on MariaDB 10.11 and MySQL 8
- [ ] GitHub Actions: Tailwind build with the pinned CLI version
- [ ] GitHub Actions: Docker image build check
- [ ] Production image and deploy script for the VPS
- [ ] Daily database backup off the server

## Phase 0: Validate

- [ ] Visit five driving school owners in Nairobi and Kiambu
- [ ] Record answers to the six owner questions
- [ ] Confirm price range and who decides to pay
- [ ] Sign two pilot schools (free for three months for feedback and a reference)

## Phase 1: Core

- [ ] Front controller and regex router with named routes
- [ ] PDO database layer, config from `.env`, Twig with the `app` global
- [ ] Error pages 403, 404, 419, 429, 500, 503 with reference codes; Monolog logging
- [ ] Migrations runner and idempotent seeds
- [ ] Lookup tables and seeds (statuses, types, methods, licence classes)
- [ ] Schools, branches, users, settings, audit log
- [ ] Login, sessions, CSRF, rate limits
- [ ] Tenant middleware and repository scoping by `school_id` and branch
- [ ] Permission catalogue, role templates, permission middleware
- [ ] Owner's role editor: create roles, tick permissions, assign by branch
- [ ] Staff management
- [ ] Component library: button, search, table, form fields, feedback
- [ ] Tailwind build with brand tokens
- [ ] Courses per licence class with prices
- [ ] Learners (first, middle, last name) with learner numbers
- [ ] Enrolments and payment plans (deposit and instalments, pay as you go)
- [ ] Manual payments (cash, bank), receipts and balances
- [ ] Tenant isolation tests

**Exit:** a pilot school can enrol learners and record cash payments.

## Phase 2: Money

- [ ] Encrypted Daraja credentials per school
- [ ] STK push from the learner record
- [ ] Paybill and Till callbacks saved raw in `mpesa_callbacks`
- [ ] Matching job by account number or phone, idempotent on M-Pesa receipt
- [ ] Review list for unmatched payments, manual match with audit
- [ ] SMS sender interface and provider, `sms_log` with cost per school
- [ ] SMS receipts
- [ ] Balance due and overdue reminders
- [ ] Cron runner with job lock

**Exit:** pilots go live; M-Pesa fees show on balances with an SMS receipt.

## Phase 3: Lessons and fleet

- [ ] Vehicles with plate, class, insurance and inspection expiry
- [ ] Instructors with licence number, expiry and classes taught
- [ ] Lesson booking with clash checks on instructor and car, and travel buffers
- [ ] Diary by instructor and by car, with drag and drop
- [ ] Instructor phone view: today, mark done with note, call or WhatsApp learner
- [ ] Learner link with one-time SMS code: balance, pay by STK push, lessons left, next lesson, test date

## Phase 4: Compliance and reports

- [ ] Expiry alerts 30 and 7 days ahead (insurance, inspection, instructor and school licences)
- [ ] Two-instructors-per-branch check
- [ ] Owner dashboard: top numbers, needs action, today, trends, branch table
- [ ] Branch manager dashboard
- [ ] Daily cash report, balances owed, lessons per instructor
- [ ] CSV export of learners and payments

## Phase 5: Self-serve

- [ ] Public sign-up with SMS confirmation and guided 15-minute set-up
- [ ] Plans, 30-day trials, billing by M-Pesa, suspension when unpaid
- [ ] Platform admin portal: schools, plans, trials, SMS credit, support, system health
- [ ] Public status page: app, M-Pesa callbacks, SMS sending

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
