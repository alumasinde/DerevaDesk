# Contributing and CI

## Branches and commits

- All work goes straight to `main`. No other branches are used for now.
- Small commits with a clear message: a short summary line (under 72 characters), a blank line, then what changed and why.
- A change to scope, data or architecture updates the matching doc in `docs/` in the same commit.
- `main` must stay green: CI runs on every push.

## Docker

DerevaDesk uses Docker for local development and CI, so every developer and every CI run uses the same PHP version, extensions and databases. The files are added in Phase 1, before any feature code.

### Services (Proposed)

| Service | Image | Purpose |
| --- | --- | --- |
| `app` | Built from `Dockerfile`: `php:8.2-apache` with `pdo_mysql`, `intl`, `mbstring`, `opcache`, Composer; document root `public/` | Runs the app on http://localhost:8080 |
| `mariadb` | `mariadb:10.11` | Default database, named volume `mariadb-data` |
| `mysql` | `mysql:8.0` (Compose profile `mysql`) | Second database for portability checks, named volume `mysql-data` |
| `mailpit` | `axllent/mailpit` | Catches outgoing mail locally, web UI on port 8025 |
| `tailwind` | Small image with the pinned Tailwind standalone CLI | Rebuilds `public/assets/app.css` on change |
| `cron` | Same image as `app` | Runs `bin/cron` every minute |

SMS and M-Pesa use sandbox settings in `.env` locally: Africa's Talking sandbox and the Daraja sandbox. Daraja callbacks need a public URL, so use a tunnel during M-Pesa work.

### Local setup

```bash
git clone https://github.com/alumasinde/DerevaDesk.git
cd DerevaDesk
cp .env.example .env               # DB_HOST=mariadb for Docker
docker compose up -d               # app, mariadb, mailpit, tailwind, cron
docker compose exec app composer install
docker compose exec app php bin/migrate
docker compose exec app php bin/seed
# open http://localhost:8080

# run tests against MySQL 8 as well
docker compose --profile mysql up -d mysql
docker compose exec -e DB_HOST=mysql app vendor/bin/phpunit
```

Shortcuts (`make up`, `make test`, `make migrate`, `make shell`) wrap these commands.

### Without Docker

Requirements: PHP 8.2 with `pdo_mysql`, `mbstring`, `intl` and `openssl`; Composer; MariaDB 10.11 or MySQL 8; the Tailwind standalone CLI.

```bash
composer install
cp .env.example .env          # set DB_* and APP_KEY
php bin/migrate && php bin/seed
./tailwindcss -i resources/css/app.css -o public/assets/app.css --watch
php -S localhost:8000 -t public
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

CI runs lint, migrations and tests on MariaDB and MySQL 8, builds Tailwind, and checks the Docker image builds. A proposed workflow shape:

```yaml
name: CI
on: [push, pull_request]
jobs:
  test:
    runs-on: ubuntu-latest
    strategy:
      matrix:
        db:
          - { image: 'mariadb:10.11', name: mariadb }
          - { image: 'mysql:8.0', name: mysql }
    services:
      db:
        image: ${{ matrix.db.image }}
        env:
          MYSQL_ROOT_PASSWORD: root
          MYSQL_DATABASE: derevadesk_test
          MARIADB_ROOT_PASSWORD: root
          MARIADB_DATABASE: derevadesk_test
        ports: ['3306:3306']
        options: >-
          --health-cmd="mysqladmin ping -h 127.0.0.1 -proot"
          --health-interval=5s --health-retries=20
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with: { php-version: '8.2', extensions: 'pdo_mysql, mbstring, intl' }
      - run: composer validate --strict
      - run: composer install --no-interaction --prefer-dist
      - run: find app config bin public tests -name '*.php' -print0 | xargs -0 -n1 php -l
      - run: php bin/migrate
        env: { DB_HOST: 127.0.0.1, DB_DATABASE: derevadesk_test, DB_USERNAME: root, DB_PASSWORD: root }
      - run: vendor/bin/phpunit
        env: { DB_HOST: 127.0.0.1, DB_DATABASE: derevadesk_test, DB_USERNAME: root, DB_PASSWORD: root }
  assets:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - run: curl -sLo tailwindcss https://github.com/tailwindlabs/tailwindcss/releases/latest/download/tailwindcss-linux-x64 && chmod +x tailwindcss
      - run: ./tailwindcss -i resources/css/app.css -o public/assets/app.css --minify
```

A third job checks that the Docker image still builds:

```yaml
  docker:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - run: docker build --target production -t derevadesk:ci .
```

The workflow file is added in Phase 1 with the first code. Pin the Tailwind CLI version once one is chosen, rather than downloading `latest`.

## Releases (Proposed)

- Build the production image (multi-stage `Dockerfile`: Composer install with `--no-dev`, Tailwind build, then a slim PHP 8.2 Apache image with only `app`, `public`, `vendor` and `resources/views`).
- Deploy from `main` to the VPS: pull the new image, back up the database, run migrations in a one-off container, then restart `app` and `cron` with Docker Compose.
- Maintenance mode (503 page) during migrations that lock large tables.
- `storage/logs` and uploaded files live on named volumes so a new image never loses them.
