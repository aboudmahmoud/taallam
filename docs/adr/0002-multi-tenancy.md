# ADR-0002 Multi-tenancy: shared database with row-level security

- Status: Accepted · 2026-12-09
- Context: Hundreds of small schools plus a few large customers that demand dedicated or on-prem installs. Tenant leakage of children's data is the worst possible failure.
- Options: (a) database per tenant, (b) schema per tenant, (c) shared schema with `tenant_id` + RLS.
- Decision: (c) by default. Every table has `tenant_id`; PostgreSQL RLS policies with `FORCE ROW LEVEL SECURITY` filter on `current_setting('app.tenant_id')`, set transaction-locally by the application; the app DB role lacks `BYPASSRLS`. The application layer filters again (Hibernate `@TenantId` + scope filters). Dedicated DB = the same schema in a separate database selected by a routing DataSource; on-prem = dedicated topology shipped as a Helm/Compose bundle.
- Consequences: + one migration path, cheap onboarding (config only), defense in depth. − noisy neighbours (mitigated by per-tenant rate limits and moving large tenants to dedicated DBs); every query must include `tenant_id` in indexes; cross-tenant platform jobs need a separate audited role.
