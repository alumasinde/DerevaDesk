# Contributing and CI

## Branches and commits

- All work goes straight to `main`. No other branches are used for now.
- Small commits with a clear message: a short summary line (under 72 characters), a blank line, then what changed and why.
- A change to scope, data or architecture updates the matching doc in `docs/` in the same commit.
- `main` must stay green: CI runs on every push.

## Local setup (Proposed, once code exists)

Requirements: PHP 8.2 with `pdo_mysql`, `mbstring`, `intl` and `openssl`; Composer; MariaDB 10.11 or MySQL 8; the Tailwind standalone CLI.

```bash
git clone https://github.com/alumasinde/DerevaDesk.git
cd DerevaDesk
composer install
cp .env.example .env          # set DB_* and APP_KEY
php bin/migrate               # create tables and seed roles
./tailwindcss -i resources/css/app.css -o public/assets/app.css --watch
php -S localhost:8000 -t public
```

The Tailwind standalone CLI avoids needing Node.js on servers and in CI.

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

CI runs lint, migrations and tests on MariaDB and MySQL 8, and builds Tailwind. A proposed workflow shape:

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

The workflow file is added in Phase 1 with the first code. Pin the Tailwind CLI version once one is chosen, rather than downloading `latest`.

## Releases (Proposed)

- Deploy from `main` to the VPS with a script that pulls, runs `composer install --no-dev`, runs migrations, builds CSS and clears the Twig cache.
- Back up the database before each migration in production.
- Maintenance mode (503 page) during migrations that lock large tables.
