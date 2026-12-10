create schema if not exists imports;
grant usage on schema imports to taallam_app;

-- One row per import run (dry run or commit); id = the job id returned to the client.
create table imports.import_run (
  id uuid primary key, tenant_id uuid not null, entity text not null, file_id uuid not null, options jsonb not null,
  dry_run boolean not null, skip_invalid boolean not null, source_run_id uuid references imports.import_run(id),
  created_by uuid, created_at timestamptz not null
);
alter table imports.import_run enable row level security;
alter table imports.import_run force row level security;
create policy tenant_isolation on imports.import_run using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant());
grant select, insert on imports.import_run to taallam_app;
