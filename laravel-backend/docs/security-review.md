# Security review (P13-T04)

A review of the Laravel rebuild against the Kotlin backend's protections, with what was found and what changed.
Nothing here relies on a real secret: keys are generated for local use and read from configuration.

## Changed in this task

| Finding | Kotlin | Laravel before | Now |
|---|---|---|---|
| Response headers | Spring Security added CSP, `nosniff`, `X-Frame-Options: DENY`, `no-store` caching and HSTS on HTTPS to every answer | none | `SecurityHeaders` middleware sends the same set, errors included; a handler's own `Cache-Control` is kept |
| CORS | origins limited to the configured web apps | Laravel's default `*` | `config/cors.php`: `api/*` and `.well-known/*` only, origins from `TAALLAM_CORS_ORIGINS`, Kotlin's methods, headers, exposed headers and max-age |
| Rows added through a `TenantDB::table()` builder | — (Kotlin wrote through JPA and row-level security) | the builder's `where tenant_id = A` narrows reads, updates and deletes but not `insert`/`upsert`: a row naming tenant B, or none, would have gone in unchecked (no module did this; `CodeSequences` names its own tenant) | `TenantQueryBuilder`: `insert`, `insertOrIgnore`, `insertGetId` and `upsert` go through `TenantScope::stamp`, `insertUsing` is refused |
| Phone-code requests per address | none (per phone only) | none (per phone only) | optional `throttle:otp-requests` on `POST /auth/otp/request` and `/auth/phone/request` (the spec's 429 with `Retry-After`). **Off by default, as Kotlin** (`TAALLAM_SECURITY_OTP_PER_MINUTE=0`); turning it on is an operator decision, since many users behind one school address share the limit |

## Tenant isolation, including the platform write path

- Reads and writes go through `TenantDB` / tenant models; the arch tests forbid the `DB` and `Cache` facades in modules.
- `TenantScope::stamp` (every `insert`, `insertOrIgnore`, `insertGetId`, `upsert` through `TenantDB`, a
  `TenantDB::table()` builder or a tenant model):
  - with a tenant in context, it stamps each row with it and refuses a row naming another tenant (`CrossTenantWrite`);
  - with no context, it refuses the write (`TenantContextMissing`), even when the row names a tenant;
  - on the platform path (`SystemAccess::asPlatform`, allow-listed callers only, audited as `platform.access`) each
    row must name its tenant; a row without one is refused rather than given a default. Rows of one platform insert
    may name different tenants, which is what the platform path is for (onboarding, metering).
  - `tests/Feature/Platform/SystemAccessTest.php` now covers this path (writing it found the builder gap above);
    `BelongsToTenantTest` covers the others.
- P13-T01 crawled every `api/v1` operation as tenant A with tenant B's ids: no leak, no 5xx, no change to B.
- P13-T02 covered cache, locks, files, realtime, the scheduler and sequential requests.

## Already in place (checked)

- Sign-in: argon2id passwords, TOTP MFA for roles that require it, refresh-token families with reuse detection,
  per-phone code limits (`rate-limited`), ES256 access tokens with configurable key paths.
- Field encryption of national ids with a configurable key, plus a keyed hash for lookups.
- Payment webhooks: HMAC signatures compared with `hash_equals` (`Finance/Gateways/Signatures.php`).
- Uploads: type and size checks, ClamAV scan where configured, downloads only through short-lived signed links.
- Problem answers never carry stack traces outside local mode.

## Not done here

- `composer audit` needs network access to the advisories database; run it in CI.
- Production keys and origins are deployment configuration (`.env`), not part of the repository.
