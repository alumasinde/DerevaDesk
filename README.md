# DerevaDesk

DerevaDesk is a web app that runs a Kenyan driving school: enrolments, fees paid in M-Pesa instalments, lesson bookings, and NTSA compliance. It is sold per branch per month to private driving schools, starting with schools that have one to three branches in Nairobi and Kiambu.

> **Status:** Phases 1 to 3 are built: schools, branches, staff with dynamic roles and granular permissions, courses, learners, enrolments and payments (phase 1); M-Pesa, SMS and refunds (phase 2); cars, instructors, lesson booking with clash checks, the diary, the instructor's phone view and the learner's own link (phase 3). See [progress.md](progress.md) and, to run it, [Contributing and CI](docs/09-contributing-and-ci.md#local-setup).

## Run it locally

Without Docker (Windows, Linux or macOS), with PHP 8.2+, Composer and a local MariaDB or MySQL 8 (Laragon, XAMPP, apt or Homebrew):

```bash
composer install
composer setup -- --demo   # .env, APP_KEY, databases, migrations, seeds, demo school, styles
composer dev               # http://127.0.0.1:8080: web server, background jobs and Tailwind watcher
```

Sign in with phone `0700000001`, password `demo-password-123`. If `composer setup` stops at the database step, set the `DB_*` lines in `.env` (Laragon and XAMPP: `DB_USERNAME=root`, empty `DB_PASSWORD`) and run it again. With Docker instead: `cp .env.example .env`, `make up`, `make install`, `make migrate`, `make demo`. Every script and option is in [Contributing and CI](docs/09-contributing-and-ci.md#without-docker).

## Why it exists

Most of Kenya's 1,391 driving schools are small. They track learners in exercise books and WhatsApp, chase fee balances by phone, and now face new NTSA rules on instructors and insurance. DerevaDesk bets that a cheap, phone-friendly tool that collects fees and keeps a school compliant is worth a monthly fee to the owner.

## What the MVP does

1. **Enrol and bill:** course packages per licence class (A to G), learners, enrolments, provisional licence and NTSA test dates.
2. **Collect fees:** instalment plans, M-Pesa STK push, Paybill and Till matching, SMS receipts and balance reminders.
3. **Schedule lessons:** booking by instructor, car and time slot with clash checks; instructors mark lessons done from a phone.
4. **Stay compliant:** instructor licences, car insurance and inspection expiries, and the two-instructors-per-branch check, with alerts 30 and 7 days ahead.

## Stack

| Area | Choice |
| --- | --- |
| Backend | Vanilla PHP 8.2, front-controller regex router, PDO, `.env` config |
| Views | Twig with a shared component library |
| CSS | Tailwind (CLI build) plus a small custom CSS file |
| No page reloads | HTMX swaps only the part of the page that changed |
| Database | MariaDB 10.11 and MySQL 8, one schema that runs on both |
| Composer | Twig, phpdotenv, Monolog, PHPUnit, an SMS client; nothing heavier |
| Local runs | `composer dev` with PHP's built-in server and a local MariaDB or MySQL, or Docker Compose (PHP 8.2 with Apache, MariaDB 10.11, MySQL 8, Mailpit); the Docker image is also production |
| CI | GitHub Actions: lint, migrate and test on MariaDB and MySQL 8, Tailwind build, Docker image build |

Code follows Repository → Service → Controller layers, with SQL only in repositories, CSRF on every state-changing route, and soft deletes everywhere. Other house rules:

- No `ENUM` columns: sets of values live in lookup tables with foreign keys.
- People's names are stored as `first_name`, `middle_name` and `last_name`.
- Roles are dynamic per school, built from granular `module.action` permissions.
- Product name, company name, support contacts and SMS sender ID come from `.env`, never hard-coded.

## Docs

| Doc | What it covers |
| --- | --- |
| [Product overview](docs/01-product-overview.md) | Problem, market, competition, pricing, go to market |
| [Users, roles and portals](docs/02-users-roles-portals.md) | The five school roles and the seven portals |
| [Features](docs/03-features.md) | MVP scope and later features |
| [UX and dashboard](docs/04-ux-and-dashboard.md) | UX rules, the owner dashboard, per-portal screens |
| [UI components](docs/05-ui-components.md) | Reusable Twig components, HTMX patterns, error pages, brand colours and fonts |
| [Data model](docs/06-data-model.md) | Tables, lookup tables, key fields, MariaDB and MySQL 8 portability rules |
| [Architecture and conventions](docs/07-architecture.md) | Layers, routing, multi-tenancy, M-Pesa flow, jobs, security, speed |
| [Build plan](docs/08-build-plan.md) | Phases 0 to 5 and what each delivers |
| [Contributing and CI](docs/09-contributing-and-ci.md) | Local setup with or without Docker, coding rules, commits, GitHub Actions, releases |
| [Risks and open questions](docs/10-risks-and-open-questions.md) | Risks with fallbacks, open questions, sources |
| [Roles and permissions](docs/11-roles-and-permissions.md) | Dynamic roles, scopes, and the full permission catalogue |
| [Lessons and fleet](docs/12-lessons-and-fleet.md) | Cars, instructors, booking with clash checks and travel buffers, diary, instructor view, learner link |
| [Compliance and reports](docs/13-compliance-and-reports.md) | Expiry alerts, instructors per branch, dashboards, reports, CSV exports, plan car limit |
| [Self-serve and billing](docs/14-self-serve-and-billing.md) | Plans, trials, invoices, M-Pesa billing, suspension, platform portal, sign-up, status page |
| [Privacy and consent](docs/15-privacy-and-consent.md) | Terms and privacy pages, consent on sign-up, guardian consent, erasing a learner, closing an account, retention, encrypted backups |

The [docs index](docs/README.md) lists the same files with a reading order.

## Progress

See [progress.md](progress.md) for every phase and feature as a checklist.

## Repository rules

- Work lands on `main` directly. There are no feature branches for now.
- Docs come first: a change to scope, data or architecture updates the matching doc in the same commit.
- A finished feature is ticked in `progress.md` in the same commit.
