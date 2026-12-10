create schema if not exists documents;
grant usage on schema documents to taallam_app;

-- Document templates (M35): an institution's own layout per kind of paper and language. The default one is printed.
create table documents.template (
  id uuid primary key, tenant_id uuid not null, kind text not null, name text not null, locale text not null check (locale in ('ar', 'en')),
  html text not null, css text not null default '', is_default boolean not null default false,
  version bigint not null default 1, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create unique index template_default_uq on documents.template (tenant_id, kind, locale) where is_default and deleted_at is null;

alter table documents.template enable row level security;
alter table documents.template force row level security;
create policy tenant_isolation on documents.template using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant());
grant select, insert, update on documents.template to taallam_app;
