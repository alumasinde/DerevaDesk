# Contributing and CI

## Branches and commits

- All work goes straight to `main`. No other branches are used for now.
- Small commits with a clear message: a short summary line (under 72 characters), a blank line, then what changed and why.
- A change to scope, data or architecture updates the matching doc in `docs/` in the same commit.
- `main` must stay green: CI runs on every push.

## Docker

DerevaDesk uses Docker for local development and CI, so every developer and every CI run uses the same PHP version, extensions and databases. The files are added in Phase 1, before any feature code.

### Services

| Service | Image | Purpose |
| --- | --- | --- |
| `app` | Built from `Dockerfile`: `php:8.2-apache-bookworm` with `pdo_mysql`, `intl`, `mbstring`, `opcache`, Composer; document root `public/` | Runs the app on http://localhost:8080 |
| `mariadb` | `mariadb:10.11` | Default database, named volume `mariadb-data` |
| `mysql` | `mysql:8.0` (Compose profile `mysql`) | Second database for portability checks, named volume `mysql-data` |
| `mailpit` | `axllent/mailpit` | Catches outgoing mail locally, web UI on port 8025 |
| `tailwind` | Small image with the pinned Tailwind standalone CLI | Rebuilds `public/assets/app.css` on change |
| `cron` | Same image as `app` | Runs `bin/cron` every minute (M-Pesa matching, SMS queue, reminders, balance checks) |

SMS and M-Pesa use sandbox settings in `.env` locally: Africa's Talking sandbox and the Daraja sandbox. Daraja callbacks need a public URL, so use a tunnel during M-Pesa work.

### Local setup

```bash
git clone https://github.com/alumasinde/DerevaDesk.git
cd DerevaDesk
cp .env.example .env               # DB_HOST=mariadb for Docker
docker compose up -d               # app, mariadb, mailpit, tailwind
docker compose exec app composer install
docker compose exec app php bin/migrate
docker compose exec app php bin/seed --demo   # optional: a demo school with made-up people
# open http://localhost:8080 and log in with phone 0700000001, password demo-password-123

make test          # PHPUnit on MariaDB, in the derevadesk_test database
make test-mysql    # the same on MySQL 8
```

Shortcuts (`make up`, `make migrate`, `make seed`, `make demo`, `make test`, `make shell`) wrap these commands. The demo school uses only invented names, `0700 000 xxx` numbers and DEMO number plates, with two instructors, four cars and lessons from yesterday to later this week, and `bin/seed --demo` refuses to run when `APP_ENV=production`.

### Without Docker

Requirements: PHP 8.2 with `pdo_mysql`, `mbstring`, `intl` and `openssl`; Composer; MariaDB 10.11 or MySQL 8; the Tailwind standalone CLI.

```bash
composer install
cp .env.example .env          # set DB_* and APP_KEY
php bin/migrate && php bin/seed
./tailwindcss -i resources/css/app.css -o public/assets/app.css --watch
php -S localhost:8000 -t public public/index.php
```

## Coding rules

- PHP 8.2, `declare(strict_types=1);` in every file, PSR-12 style, PSR-4 autoloading through Composer.
- Repository → Service → Controller, with SQL only in repositories (see [Architecture](07-architecture.md#layers)).
- Every repository query on a tenant table is scoped by `school_id`.
- Prepared statements only. No values concatenated into SQL.
- CSRF on every state-changing route.
- Soft deletes; no hard deletes from the app.
- No `ENUM` or `SET` columns. A set of values is a lookup table with a foreign key, referenced in code by its `code` through constants.
- People's names are `first_name`, `middle_name`, `last_name`; full names are built only by the `PersonName` helper or its Twig filter.
- Every route and service action checks a permission code from the [catalogue](11-roles-and-permissions.md), never a role name. A new action means a new permission in the seed.
- No product name, company name, contact or sender ID typed into code or templates; use `{{ app.* }}` values from `.env` or the school's settings.
- Colours come from the brand tokens in `resources/css/app.css`, never raw hex values in templates.
- Reuse components from `resources/views/components` instead of styling a page by hand.
- Queries must work on both MariaDB 10.11 and MySQL 8 (see [Data model](06-data-model.md#mariadb-1011-and-mysql-8-portability)).

## Tests

- PHPUnit, with `tests/Unit` for services and helpers and `tests/Integration` for repositories and HTTP flows against a real database.
- Every service rule that touches money (payments, balances, matching, plans) has a test.
- Tenant isolation tests: two schools, and nothing from one is visible in the other.
- M-Pesa callbacks are tested with saved sample payloads, including duplicates and unmatched ones.

## CI (GitHub Actions)

The workflow is [`.github/workflows/ci.yml`](../.github/workflows/ci.yml). It runs on every push to `main` and on pull requests, in three jobs:

| Job | What it checks |
| --- | --- |
| Tests (MariaDB 10.11 and MySQL 8.0, side by side) | `composer validate --strict`, PHP syntax, `bin/migrate` twice (migrations are idempotent), `bin/seed` twice plus `bin/seed --demo`, then PHPUnit |
| Tailwind build | Builds `public/assets/app.css` with the pinned standalone CLI (`v4.1.18`, the same version as the Dockerfile) |
| Production image | `docker build --target production`, then starts the image without a database: `/login` must answer 200 and `/health` must answer 503 |

Locally, `make test` and `make test-mysql` run the same PHPUnit suite inside Docker against a separate `derevadesk_test` database, which the database containers create on first start (`docker/db-init`). If your database volume is older than that file, create it once with `docker compose exec mariadb mariadb -uroot -proot -e "CREATE DATABASE derevadesk_test; GRANT ALL ON derevadesk_test.* TO 'derevadesk'@'%'"`.

Integration tests migrate and seed the test database once per run, then wrap each test in a transaction that is rolled back, so tests never see each other's rows. HTTP tests drive the real kernel with an array session, so login, CSRF, permissions and HTMX responses are tested end to end.

## Deploying

One VPS runs [`docker-compose.prod.yml`](../docker-compose.prod.yml): the production image and MariaDB 10.11 on a named volume, with the app on `127.0.0.1:${APP_PORT}` behind a TLS reverse proxy such as Caddy or Nginx. To use a managed database instead, remove the `mariadb` service and set `DB_HOST` in `.env`.

- First time: clone the repository to the server (for example `/srv/derevadesk`), copy `.env.example` to `.env`, set `APP_ENV=production`, `APP_DEBUG=false`, a random `APP_KEY`, strong database passwords and `APP_URL`, then run `bin/deploy`.
- Each deploy: `bin/deploy` pulls `main` (fast-forward only), builds the image, backs up the database, runs `bin/migrate` and `bin/seed` in one-off containers, restarts `app` and waits for `/health`.
- Open a school: `docker compose -f docker-compose.prod.yml run --rm app php bin/create-school --name="..." --owner-first=... --owner-last=... --owner-phone=...` (the owner's password is asked for on the terminal). Schools can also sign up themselves at `/signup` (`SIGNUP_ENABLED`).
- Add platform staff: `docker compose -f docker-compose.prod.yml run --rm app php bin/create-platform-user --first=... --last=... --phone=... --role=platform_admin` (roles `platform_admin`, `platform_support`, `platform_billing`; the password is asked for on the terminal, or read from `PLATFORM_USER_PASSWORD`, and must be changed at first sign-in). After the first admin, add the rest from **Platform staff** in the portal.
- Maintenance: turn it on from **Health** in the platform portal, or create `storage/maintenance` inside the app container, to show the 503 page during long migrations; turn it off or delete the file to come back. Sign-in, `/health`, the status page, Daraja callbacks and the platform portal stay open.

## Backups

`bin/backup-db` dumps the database with `--single-transaction`, gzips it, encrypts it with AES-256 using the key in `BACKUP_ENCRYPTION_KEY_FILE`, and writes it to `BACKUP_DIR` (default `storage/backups`, readable only by the owner) as `.sql.gz.enc`. It keeps `BACKUP_KEEP_DAYS` days of local copies and, when `BACKUP_REMOTE` is set, copies each file off the server with [rclone](https://rclone.org) (for example to Backblaze B2 or S3). Run it daily from cron:

```
15 0 * * * /srv/derevadesk/bin/backup-db >> /var/log/derevadesk-backup.log 2>&1
```

00:15 UTC is 03:15 in Nairobi. `bin/deploy` also takes a backup before every migration, so it stops too until a key is set.

Set up the key once on the server, and keep a copy somewhere safe off it (a password manager, for example). Without the key no backup can be restored:

```
openssl rand -base64 48 > /srv/derevadesk-backup.key && chmod 600 /srv/derevadesk-backup.key
```

Then set `BACKUP_ENCRYPTION_KEY_FILE=/srv/derevadesk-backup.key` in `.env`. `bin/backup-db` refuses to run without a key; on a laptop you can set `BACKUP_ALLOW_UNENCRYPTED=true` instead, never in production.

`bin/decrypt-backup FILE [KEY_FILE]` writes a backup's SQL to standard output. Test a restore every month:

```
bin/decrypt-backup storage/backups/derevadesk-20270101T001500Z.sql.gz.enc | mariadb -u root -p derevadesk_restore_check
```
