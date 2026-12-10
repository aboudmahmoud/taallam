create table platform.job (
  id             uuid primary key,
  tenant_id      uuid not null,
  kind           text not null,
  status         text not null,
  progress       int not null default 0,
  result_file_id uuid,
  result         jsonb,
  error          jsonb,
  created_by     uuid,
  created_at     timestamptz not null,
  updated_at     timestamptz not null
);
create index job_tenant_idx on platform.job (tenant_id, created_at desc);
alter table platform.job enable row level security;
alter table platform.job force row level security;
create policy tenant_isolation on platform.job using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant());
grant select, insert, update on platform.job to taallam_app;
