# ADR-0012 Monorepo with one version catalog per project

- Status: Accepted · 2026-12-09
- Decision: One repository with `api/`, `backend/`, `web/`, `mobile/`, `desktop/`, `infra/`, `seed/`, `docs/`. Each project keeps its native build tool and a single version catalog. CI workflows are path-filtered. The OpenAPI contract lives at the root because all four projects depend on it.
