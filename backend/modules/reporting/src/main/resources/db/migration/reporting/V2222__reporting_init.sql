create schema if not exists reporting;
grant usage on schema reporting to taallam_app;

-- Saved reports (M35): a definition over a module's read model. The rows are read again, in the viewer's own scope, at every run.
create table reporting.report (
  id uuid primary key, tenant_id uuid not null, owner_id uuid not null, name jsonb not null, source text not null, definition jsonb not null,
  shared_with_roles jsonb not null default '[]',
  version bigint not null default 0, created_at timestamptz not null, updated_at timestamptz not null, deleted_at timestamptz
);
create index report_owner_idx on reporting.report (tenant_id, owner_id) where deleted_at is null;

alter table reporting.report enable row level security;
alter table reporting.report force row level security;
create policy tenant_isolation on reporting.report using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant());
grant select, insert, update on reporting.report to taallam_app;
