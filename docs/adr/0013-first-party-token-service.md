# ADR-0013 First-party token service instead of Spring Authorization Server

- Status: Accepted · 2026-12-09 · supersedes ADR-0004 (identity provider part)
- Context: All v1 clients are first-party (web portal, mobile, desktop). Login is tenant-aware (tenant code + phone OTP, password, student code) and multi-role users switch contexts. Spring Authorization Server would need a custom grant for OTP, a custom grant for student codes and custom token customizers for tenant/context claims, plus browser redirects that the mobile and desktop clients do not need. No third-party client needs delegated authorization in v1.
- Decision: The `identity` module issues tokens itself at `POST /api/v1/auth/token` with `grantType` = `password` | `otp` | `refresh_token`.
  - Access token: JWT ES256 (Nimbus via Spring Security's `NimbusJwtEncoder`), 10 min, claims `sub`, `tid`, `sid`, `ctx`, `amr`; public keys at `/.well-known/jwks.json`. The API is a standard Spring Security resource server.
  - Refresh token: 256-bit random, stored as SHA-256, 30 days sliding, rotated on every use; reuse of a rotated token revokes the whole session.
  - Sessions are server-side rows; permissions and scope are resolved per request from (session, assignment) with a 15-second cache, so logout, revocation and role changes take effect within 15 s.
  - Passwords: Argon2id. TOTP (RFC 6238) is required for roles flagged `requiresMfa` (owner). OTP: 6 digits, 5 min, 5 attempts, 5 per destination per hour, identical response for unknown destinations.
- Consequences: No OAuth redirect flows; web stores the refresh token in memory + `sessionStorage` scoped to the tab (no third-party cookies). Federation with Google Workspace / Microsoft Entra and third-party OAuth clients (LTI, integrations) are added later by putting Spring Authorization Server in front of this service; the token format stays the same.
- Alternatives: Spring Authorization Server (ADR-0004) — deferred for the reasons above; Keycloak — rejected in ADR-0004.
