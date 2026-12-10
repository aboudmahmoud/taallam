# ADR-0004 Embedded Spring Authorization Server

- Status: Superseded by ADR-0013 · 2026-12-09
- Context: Login by phone OTP, email/password, and student code; contexts for multi-role users; per-tenant branding of login; on-prem installs.
- Decision: Run Spring Authorization Server inside the `identity` module (OAuth 2.1 / OIDC), with a custom OTP grant for first-party mobile clients, PKCE for all public clients, JWT access tokens (10 min, ES256), rotating refresh tokens with reuse detection. External IdP federation (Google Workspace / Microsoft Entra for staff) is added as an option later.
- Alternative: Keycloak — rejected for v1 because custom OTP/student-code flows and tenant-aware role contexts would require Keycloak SPIs and a second stateful system to operate on-prem.
