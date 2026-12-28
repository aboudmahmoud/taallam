# Ta'allam backend — Laravel 13 rebuild

Laravel 13 / PHP 8.3+ / MySQL 8.4 (or MariaDB 11.4.5+) rebuild of the earlier Kotlin backend, keeping the
HTTP contract in `../api/openapi/taallam.yaml`. It is the only backend since ADR-0028; the Kotlin source is under the
Git tag `kotlin-backend-final`. References to `laravel-rebuild-plan` in comments mean the plan of the rebuild, which
is not in this repository.

## Layout

| Path | Content |
|---|---|
| `app/Platform/` | Shared kernel: tenancy, HTTP plumbing, outbox, jobs, sync, crypto, money, search, security (03 §3) |
| `app/Modules/{Module}/` | One folder per Gradle module; add-ons under `app/Modules/Addons/` |
| `app/Platform/Modules/ModuleRegistry.php` | The module list, in Flyway (dependency) order |
| `routes/api/{key}.php` | A module's endpoints, mounted under `/api/v1` with the `api` middleware group |
| `routes/api.php` | Root-level endpoints outside `/api/v1` (e.g. `/.well-known/jwks.json`) |
| `database/migrations/platform/`, `database/migrations/{key}/` | Migrations per module (file name prefix decides run order) |
| `tests/{Unit,Feature,Arch,Contract}` | Pest suites |

## Requirements

PHP 8.3 or newer (production runs 8.3 on Hostinger) with `pdo_mysql`, `mbstring`, `xml`, `zip`, `sodium` (later phases add `intl`, `redis`, `gd`),
Composer 2, Docker for the local stack. On a machine with several PHP versions run the tools
with `php8.3` explicitly (e.g. `php8.3 vendor/bin/pest`), the oldest version supported.

## Commands

```bash
composer install
cp .env.example .env && php8.3 artisan key:generate
php8.3 vendor/bin/pest            # tests
php8.3 vendor/bin/pint --test     # code style
```

## Configuration

`config/taallam.php` mirrors every `taallam.*` key of the Kotlin backend (application.yml and the
`@Value` placeholders) with the same defaults and environment variable names; the list of Kotlin
keys is `tests/Feature/fixtures/kotlin-config-keys.txt` and a test checks each has a counterpart.

## Local database

Development uses the MySQL 8 installed on the machine (8.4 in CI and production). The session
settings of 04 §2 (UTC, READ COMMITTED, strict sql_mode, utf8mb4_0900_ai_ci) are applied by the
connection options in `config/database.php`, so no server change is needed. Create the two
databases and their user once (as a MySQL admin):

```bash
sudo mysql -e "CREATE DATABASE taallam_laravel CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci; CREATE DATABASE taallam_laravel_test CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci; CREATE USER 'taallam_laravel'@'localhost' IDENTIFIED BY 'choose-a-password'; GRANT ALL ON taallam_laravel.* TO 'taallam_laravel'@'localhost'; GRANT ALL ON taallam_laravel_test.* TO 'taallam_laravel'@'localhost';"
```

then put the password in `.env` (`DB_PASSWORD`). Without Redis, cache and queue use the
database drivers (`CACHE_STORE=database`, `QUEUE_CONNECTION=database`).

### MariaDB

The schema and the application also run on MariaDB 11.4.5 or newer (checked with 11.4.14; shared hosting has
12.3), through the same `mysql` driver. Two things differ:

- MariaDB refuses a CHAR (uuid) column inside an indexed generated column (error 1901), so the generated
  `*_nn` columns use `coalesce(rtrim(col), …)`, and CHECK constraints use `REGEXP`, not `REGEXP_LIKE()`
  (`database/tools/flyway_to_laravel.py` writes both).
- With binary logging on, a user without SUPER may not create triggers (error 1419), as on shared hosting.
  `TAALLAM_DB_TRIGGERS=auto` (the default) makes the trigger migrations skip them there, and the application then does
  their work (`App\Platform\Database\Triggers`; whether the database has the triggers is the record of the mode).
  `true` requires them, `false` never creates them. Tests that need the triggers skip themselves without them, and
  `tests/Feature/Schema/TriggerFallbacksTest.php` runs instead.

Server-wide settings (`innodb_ft_min_token_size=1` for FULLTEXT search, server collation) are in
`docker/mysql/conf.d/taallam.cnf`; they matter from the search work on and are checked in CI.

## Optional Docker stack

`docker-compose.yml` is optional. It can start MySQL 8.4 with the server settings of 04 §2, Redis 7,
Mailpit and, later, Gotenberg 8 (PDF, needed from P03/P04) and ClamAV (upload scanning, needed
from P04). Host ports default to MySQL 3307, Redis 6379, Gotenberg 3010, ClamAV 3310 and
Mailpit 1025/8025 (`FORWARD_*` variables in `.env`).

```bash
docker compose up -d gotenberg     # only the service you need
```
