# ADR-0028: Laravel is the only backend

- Status: accepted · 2026-12-28
- Supersedes: ADR-0027 (its files deployed the Kotlin server), the Spring Modulith part of ADR-0001, the row-level security part of ADR-0002, and ADR-0019 (chat fan-out over PostgreSQL NOTIFY).
- Context: The repository held two servers for one contract, in Kotlin and in Laravel. Every change would have been made twice. The owner chose to keep Laravel.
- Decision:
  - `backend/`, `infra/` and their workflows are removed. The last version with them has the Git tag `kotlin-backend-final`.
  - `laravel-backend/` serves the same contract, `api/openapi/taallam.yaml`. `backend.yml` runs its checks on GitHub.
  - Earlier ADRs and documents describe the Kotlin server where they name Spring, Hibernate, Flyway or PostgreSQL. Their product decisions still hold.
- Consequences:
  - **Tenant isolation has one layer less.** MySQL and MariaDB have no row-level security. Isolation now rests on the application (`TenantScope`, `TenantDB`, architecture tests, a crawl over every endpoint) and on foreign keys that include the tenant. A query that bypasses these is no longer stopped by the database.
  - There is no demo data yet, so the stage mode has no accounts to offer.
  - Deployment is documented for Hostinger only. The Docker Compose production stack, encrypted backups and the tested restore of ADR-0027 have no Laravel counterpart.
  - Data of a Kotlin installation (PostgreSQL) is not migrated. Encrypted fields use the same format.
