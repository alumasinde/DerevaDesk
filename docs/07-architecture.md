# Architecture and conventions

## Stack

The stack is vanilla PHP 8.2 with Twig views, Tailwind CSS, and MariaDB or MySQL 8, with Composer for a few libraries. It follows the usual Repository, Service and Controller layers, and the ticket254 code (auth, CSRF, RBAC, CI, status page) can seed it.

| Area | Choice |
| --- | --- |
| Backend | Vanilla PHP 8.2, front-controller router, PDO, `.env` config |
| Views | Twig, with a shared component library |
| CSS | Tailwind built by its CLI, plus a small custom CSS file |
| No page reloads | HTMX: forms, search, filters and paging swap only the part that changed |
| Database | MariaDB 10.11 and MySQL 8, one schema that runs on both |
| Composer | Twig, phpdotenv, Monolog, PHPUnit, an SMS client; nothing heavier |
| Docker | Docker Compose for development; one app image (PHP 8.2 with Apache) used in CI and production |
| CI | GitHub Actions: lint, migrate and test on MariaDB and MySQL 8, Tailwind build, Docker image build |

No framework. Adding a Composer package beyond this list needs a reason written in the commit message.

## Layers

Requests flow one way:

```
public/index.php -> Router -> Middleware -> Controller -> Service -> Repository -> PDO
                                                 |
                                                 v
                                            Twig view
```

| Layer | Does | Does not |
| --- | --- | --- |
| Router | Matches method and path with regex routes, builds the request, runs middleware | Know about the database |
| Middleware | Session, tenant resolution, auth, permission checks, CSRF, rate limits | Hold business rules |
| Controller | Reads input, calls one or more services, picks a full page or an HTMX fragment | Contain SQL or business rules |
| Service | Business rules and transactions: enrol, record payment, match callback, book lesson | Echo output or read `$_POST` |
| Repository | All SQL, always scoped by `school_id`, soft-delete aware | Make business decisions |

SQL lives only in repositories. A controller never builds a query.

## Directory layout (Proposed)

```
public/
  index.php            front controller
  assets/              built CSS, vendored HTMX, images
app/
  Core/                Router, Request, Response, Database (PDO singleton), View, Session, Csrf, Config
  Middleware/          Auth, Tenant, Permission, Csrf, RateLimit
  Controllers/         Platform/, Owner/, Branch/, Instructor/, Learner/, Public/
  Services/            EnrolmentService, PaymentService, MpesaService, LessonService, ComplianceService, SmsService ...
  Repositories/        one per table or aggregate
  Jobs/                Reminders, ExpiryAlerts, MpesaMatcher, BalanceCheck
  Support/             Money, Phone, Dates helpers
config/                app.php, routes.php
database/
  migrations/          numbered SQL files
  seeds/               roles, permissions, licence classes
resources/
  views/               layouts, components, pages, partials, errors
  css/app.css          Tailwind entry file
bin/
  migrate              runs migrations
  cron                 runs due jobs, called every minute by cron
storage/
  logs/                Monolog files
  cache/twig/          compiled Twig templates
tests/
  Unit/  Integration/
.env.example
composer.json
```

## Routing

- One front controller, `public/index.php`. The router holds a list of `[method, regex, handler, middleware]` entries from `config/routes.php`.
- Routes are named so views build URLs with `path('learners.show', {...})` instead of hard-coded strings.
- Every state-changing route (POST, PUT, PATCH, DELETE) runs the CSRF middleware. There are no exceptions except the M-Pesa callback URLs, which are protected as described below.

## Multi-tenancy

One database, `school_id` on every row, scoped in the repository layer. Schools use a path or subdomain, like `app.example.co.ke/s/{slug}`.

- The tenant middleware resolves the school from the path or subdomain and stores it on the request. A logged-in user whose `school_id` does not match is refused with 404, so other schools' URLs reveal nothing.
- Repositories receive the current school from a tenant context and add `school_id = ?` to every query. A repository method without tenant scoping must be named for it (for example `findAcrossSchoolsForPlatform`) and used only in the platform admin portal.
- Users whose role assignment is scoped to one branch (managers, clerks) also get `branch_id = ?` added in the repository. See [Roles and permissions](11-roles-and-permissions.md).
- Integration tests create two schools and check that every list and lookup in one school returns nothing from the other.

## Configuration

- `.env` read by phpdotenv; `.env.example` is committed with every key and no secrets.
- Secrets per school (Daraja consumer key and secret, passkey, shortcode) are stored encrypted in the database with a key from `.env`, never in plain text and never in logs.

### Configurable names

No product name, company name, contact detail or sender ID is hard-coded in PHP, Twig, SMS templates or error pages. They come from `.env`, so the same code can be rebranded or white-labelled by editing one file.

```dotenv
# Identity
APP_NAME="DerevaDesk"
APP_TAGLINE="Run your driving school from your phone"
APP_COMPANY_NAME="AlbaTech Solutions"
APP_URL="https://app.example.co.ke"
APP_STATUS_URL="https://status.example.co.ke"
APP_ENV=production
APP_DEBUG=false
APP_KEY=

# Contact shown to schools and learners
SUPPORT_EMAIL="support@example.co.ke"
SUPPORT_PHONE="+254700000000"
SUPPORT_WHATSAPP="+254700000000"
SUPPORT_HOURS="Mon to Sat, 8am to 6pm"

# Mail
MAIL_FROM_NAME="${APP_NAME}"
MAIL_FROM_ADDRESS="no-reply@example.co.ke"

# SMS (log only writes to the log; africastalking really sends)
SMS_PROVIDER=africastalking
SMS_SENDER_ID="DEREVADESK"
SMS_SIGNATURE="${APP_NAME}"
AT_USERNAME=
AT_API_KEY=
AT_ENVIRONMENT=production
REMINDER_SEND_FROM_HOUR=8
REMINDER_SEND_TO_HOUR=19
# Compliance: days before an expiry when SMS notices go out (the first opens the alert),
# and the qualified instructors each branch needs
ALERT_DAYS_AHEAD="30,7"
MIN_INSTRUCTORS_PER_BRANCH=2
EXPORT_MAX_ROWS=50000

# M-Pesa (each school's own Daraja keys are entered in Settings, not here)
MPESA_SANDBOX_URL="https://sandbox.safaricom.co.ke"
MPESA_PRODUCTION_URL="https://api.safaricom.co.ke"
MPESA_CALLBACK_BASE_URL=
MPESA_ALLOWED_IPS=
MPESA_HTTP_TIMEOUT=20

# Branding
BRAND_LOGO_PATH="/assets/brand/logo.svg"
BRAND_ICON_PATH="/assets/brand/icon.svg"
BRAND_THEME_COLOR="#1F52CC"

# Locale
APP_TIMEZONE="Africa/Nairobi"
APP_LOCALE=en
APP_CURRENCY=KES

# Database
DB_DRIVER=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=derevadesk
DB_USERNAME=
DB_PASSWORD=
```

Rules:

- A `Config` class reads these once and exposes them; the View class adds them to Twig as the global `app` (`{{ app.name }}`, `{{ app.support_email }}`), so templates never read `$_ENV` directly.
- Page titles, the login screen, emails, SMS footers, receipts, error pages and the status page all use these values.
- Values that differ per school (school name, SMS sender name if the school has its own, receipt footer) live in the school's `settings`, and fall back to the `.env` values when empty.
- `BRAND_THEME_COLOR` sets the `<meta name="theme-color">` for the Android browser bar; the full palette is in [UI components](05-ui-components.md#brand-and-theme).
- The example values here are placeholders. Real domains, sender ID and contacts go in the server's `.env` only.

## M-Pesa payments

Each school uses its own Paybill or Till, so money never passes through the platform's account. That keeps the platform out of payment licensing.

M-Pesa payments follow one path:

1. The learner pays by STK push, or to the school's Paybill or Till with their learner number as the account.
2. Daraja sends a callback; the raw payload is saved in `mpesa_callbacks` first.
3. A job matches it to an enrolment by account number or phone, records the payment and updates the balance.
4. The learner gets an SMS receipt; unmatched payments go to a review list for the clerk.

Rules for this path:

- The callback endpoint does nothing but validate the shape, save the raw payload and answer Daraja quickly. Matching happens in the job, so a slow database or SMS provider never makes Daraja retry or give up.
- Callback URLs include a long random token per school, so a guessed URL cannot post fake payments.
- The M-Pesa receipt number is unique in `payments`. A callback delivered twice is saved twice in `mpesa_callbacks` but records one payment.
- Recording a payment and updating `enrolments.balance` happen in one database transaction.
- A payment that cannot be matched is never guessed. It waits in the review list until a clerk assigns it, and the assignment is written to `audit_log` with `matched_by` set to the clerk.

### How it is built

- **Credentials.** Each school enters its own Daraja app keys (consumer key, consumer secret, and the passkey for STK push) under Settings > M-Pesa. They are stored in `mpesa_credentials`, encrypted with libsodium using a key derived from `APP_KEY` (`App\Core\Encrypter`). Pages only ever show the last four characters. A blank field on save keeps the stored value. Changing `APP_KEY` means every school re-enters its keys.
- **Callback URLs.** Saving credentials creates a 40-character random token per school, stored encrypted and as an HMAC hash for lookup. The URLs are `/hooks/{token}/stk`, `/hooks/{token}/c2b/confirm` and `/hooks/{token}/c2b/validate` on `MPESA_CALLBACK_BASE_URL` (or `APP_URL`). They avoid the words "mpesa" and "safaricom", which Daraja refuses in URLs, and must be HTTPS before "Register URLs" will send them to Daraja. `MPESA_ALLOWED_IPS` can limit who may post.
- **Callbacks** (`MpesaHookController`, `MpesaCallbackService`) need no session or CSRF token; the school comes from the token. They check the shape, save the raw payload with the fields parsed out (`App\Mpesa\CallbackParser`), and answer `{"ResultCode":0}`. Validation callbacks are saved and always accepted; the school sorts out any odd payment afterwards.
- **Matching** (`MpesaMatcher`, run by `MpesaMatcherJob` every minute): an STK result goes to the enrolment that asked for it. A Paybill payment matches by account number (the learner number, with or without the school prefix and zero padding). A Till payment, or a Paybill payment with an unknown account, matches by phone only when exactly one learner has that phone. Daraja often masks the phone, in which case it goes to review. The money goes to the learner's oldest open enrolment that still owes; with none owing, to their single active enrolment as credit. A receipt already recorded marks the callback as a duplicate. A shortcode that isn't the school's goes to review. Failures are retried up to five times.
- **Review list** (`/mpesa`): match to an enrolment, dismiss with a note (money that isn't fees), or undo a match from the payment page. Each is written to `audit_log`. Undoing reverses the payment and frees the receipt so it can be matched again.
- **STK push** (`/enrolments/{id}/stk`): whole shillings only, never more than the balance, rate limited. The page polls every five seconds until the result arrives. Requests still waiting after 15 minutes are marked not paid.
- **Daraja client** (`App\Mpesa\DarajaClient`) talks to `MPESA_SANDBOX_URL` or `MPESA_PRODUCTION_URL` through the `HttpClient` interface (cURL in production, a scripted fake in tests). The OAuth token is cached until it expires.

## Refunds

A refund gives money back against one payment (`payment_refunds`): amount, how it went back (cash, M-Pesa, bank), reference and reason. Partial refunds add up to at most the payment; a payment refunded in full moves to the `refunded` status. The balance goes up by the refund. A payment with refunds can't be reversed. Refunds need `payments.refund` and are audited. Sending money back through M-Pesa (B2C) is not built: the school sends it from its own M-Pesa and records it here.

## SMS

A provider such as Africa's Talking sits behind one `SmsSender` interface, with every message logged in `sms_log` and costed per school. Swapping providers means one new class. Messages are queued and sent by the job runner, so a slow provider never slows a page.

- `SMS_PROVIDER=log` (the default, used in development and tests) only writes messages to the log. `SMS_PROVIDER=africastalking` sends through Africa's Talking with `AT_USERNAME`, `AT_API_KEY` and `AT_ENVIRONMENT`. The sender ID (`SMS_SENDER_ID`) is only sent in production, where it must be approved.
- Receipts are queued when a payment is recorded (by hand or from M-Pesa), once per payment, when the school has them switched on. Staff with `payments.resend_receipt` can send one again.
- Reminders come from each enrolment's payment plan: one "due" SMS from `reminder_days_before` days before each instalment, and one "overdue" SMS `reminder_days_after` days after, only while that instalment is unpaid and only for a week after. A dedupe key per enrolment, instalment and stage means each goes once. They are queued between `REMINDER_SEND_FROM_HOUR` and `REMINDER_SEND_TO_HOUR`.
- The SMS settings page sets the name messages start with, and switches receipts and reminders on or off. The SMS log page shows each message, its status and cost, and the month's totals.
- Failed sends that may work later are retried up to three times.

## Background jobs

Cron runs reminders, expiry alerts and M-Pesa reconciliation every few minutes. One crontab line calls `bin/cron` every minute; it runs whichever jobs are due and uses a lock so two runs never overlap.

| Job | Does |
| --- | --- |
| MpesaMatcher | Matches new callbacks, records payments, queues receipts |
| Reminders | Sends balance due and overdue SMS, once per instalment per stage |
| ExpiryAlerts | Raises alerts 30 and 7 days before insurance, inspection, instructor or school licence expiry, and when a branch drops below two active instructors |
| SmsQueue | Sends queued SMS and records status and cost |
| BalanceCheck | Nightly: recomputes balances from payments and refunds and logs any difference |
| BillingMatcher | Every minute: places subscription payments on invoices (Phase 5) |
| Billing | Hourly: issues invoices, sends reminders, suspends unpaid schools, clears unconfirmed sign-ups (Phase 5) |
| Status | Every 5 minutes: takes a reading of the app, M-Pesa callbacks and SMS sending for the status page (Phase 5) |

`bin/cron` runs the jobs that are due (`bin/cron sms_queue` runs one by name), records each run in `job_runs`, and holds `storage/cron.lock` so runs never overlap. In Docker the `cron` service calls it every minute; on a plain server, one crontab line does: `* * * * * php /path/to/bin/cron`. ExpiryAlerts comes with Phase 3 and 4.

## Security

- Passwords with `password_hash()` (bcrypt or Argon2id) and `password_verify()`.
- Sessions: `HttpOnly`, `Secure`, `SameSite=Lax` cookies; session ID regenerated at login.
- CSRF token on every state-changing route, checked by middleware.
- Rate limits on login, one-time codes, STK push and public forms, answered with 429.
- Learner links are signed tokens plus a one-time SMS code; the page shows only that learner's data.
- Output escaping is Twig's default autoescape; `|raw` is not allowed in views without a review comment.
- Personal data (ID numbers, phones) is limited by role, kept out of logs, and backed up encrypted, in line with the Kenya Data Protection Act.

## Speed

Speed targets: under 200 ms server time on main pages, no query without an index on large tables, no N+1 queries, and compressed, cached assets.

- Lists always page in SQL (`LIMIT`), never in PHP.
- Repositories load related rows in one query per relation, never one query per row.
- Twig templates are compiled to `storage/cache/twig` in production.
- Static assets get long cache headers and a hash in the file name, and the web server compresses them.
- A slow-query log is on in staging and checked before each release.

## Hosting

One VPS to start, running the app image with Docker Compose, with daily database backups off the server. The database can run in a container with a named volume or as a managed MariaDB or MySQL 8 server; the app only needs the `DB_*` values in `.env`. Front end is server-rendered pages that work on a cheap Android phone; there is no app to install.

## Logging and errors

- Monolog writes to `storage/logs`, one file per day, with the request's reference code, school and user on every line.
- Unhandled errors return the shared error page with the reference code (see [UI components](05-ui-components.md#error-pages)).
- `APP_DEBUG=true` is allowed only locally; production never shows stack traces.
