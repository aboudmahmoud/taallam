# Ta'allam backend — Laravel 13 rebuild

Laravel 13 / PHP 8.4 / MySQL 8.4 rebuild of the Kotlin backend in `../backend`, keeping the
HTTP contract in `../api/openapi/taallam.yaml`. The plan lives in `../laravel-rebuild-plan/`.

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

PHP 8.4 with `pdo_mysql`, `mbstring`, `xml`, `zip`, `sodium` (later phases add `intl`, `redis`, `gd`),
Composer 2, Docker for the local stack. On a machine with several PHP versions run the tools
with `php8.4` explicitly (e.g. `php8.4 vendor/bin/pest`).

## Commands

```bash
composer install
cp .env.example .env && php8.4 artisan key:generate
php8.4 vendor/bin/pest            # tests
php8.4 vendor/bin/pint --test     # code style
```
