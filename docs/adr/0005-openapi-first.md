# ADR-0005 OpenAPI-first contract

- Status: Accepted · 2026-12-09
- Decision: `api/openapi/taallam.yaml` (OpenAPI 3.1) is the single source of truth. Backend implements generated interfaces; clients use generated code. Errors are RFC 9457 `application/problem+json` with a stable `type` URI and `code`. All routes are under `/api/v1`. Cursor pagination for lists; `Idempotency-Key` header on unsafe operations that can be retried (payments, sync ops, bookings).
- Consequences: contract changes are reviewed first; Spectral lint and breaking-change detection run in CI.
