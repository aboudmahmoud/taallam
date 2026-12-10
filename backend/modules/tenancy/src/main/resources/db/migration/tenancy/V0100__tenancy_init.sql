create schema if not exists tenancy;
grant usage on schema tenancy to taallam_app;

-- The tenant row is the tenant itself; readable by the application (login resolves tenant codes), not RLS-filtered.
create table tenancy.tenant (
  id              uuid primary key,
  code            text not null unique,
  name            jsonb not null,
  institution_type text not null,
  deployment      text not null,
  settings        jsonb not null,
  plan_key        text,
  status          text not null,
  version         bigint not null default 0,
  created_at      timestamptz not null,
  created_by      uuid,
  updated_at      timestamptz not null,
  updated_by      uuid,
  deleted_at      timestamptz
);
grant select, insert, update on tenancy.tenant to taallam_app;

create table tenancy.branch (
  id         uuid primary key,
  tenant_id  uuid not null references tenancy.tenant(id),
  code       text not null,
  name       jsonb not null,
  address    jsonb,
  phone      text,
  version    bigint not null default 0,
  created_at timestamptz not null,
  created_by uuid,
  updated_at timestamptz not null,
  updated_by uuid,
  deleted_at timestamptz
);
create unique index branch_code_uq on tenancy.branch (tenant_id, code) where deleted_at is null;

create table tenancy.feature_flag (
  id         uuid primary key,
  tenant_id  uuid not null references tenancy.tenant(id),
  flag_key   text not null,
  enabled    boolean not null,
  version    bigint not null default 0,
  created_at timestamptz not null,
  created_by uuid,
  updated_at timestamptz not null,
  updated_by uuid,
  deleted_at timestamptz,
  unique (tenant_id, flag_key)
);

do $$
declare t text;
begin
  foreach t in array array['branch', 'feature_flag'] loop
    execute format('alter table tenancy.%I enable row level security', t);
    execute format('alter table tenancy.%I force row level security', t);
    execute format('create policy tenant_isolation on tenancy.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update on tenancy.%I to taallam_app', t);
  end loop;
end $$;
