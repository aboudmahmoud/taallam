create schema if not exists files;
grant usage on schema files to taallam_app;

create table files.file_object (
  id            uuid primary key,
  tenant_id     uuid not null,
  owner_user_id uuid,
  purpose       text not null,
  file_name     text not null,
  mime          text not null,
  declared_size bigint not null,
  size          bigint,
  sha256        text,
  status        text not null,
  storage_key   text not null,
  upload_expires_at timestamptz not null,
  reject_reason text,
  version       bigint not null default 0,
  created_at    timestamptz not null,
  created_by    uuid,
  updated_at    timestamptz not null,
  updated_by    uuid,
  deleted_at    timestamptz
);
create index file_owner_idx on files.file_object (tenant_id, owner_user_id, created_at desc);
alter table files.file_object enable row level security;
alter table files.file_object force row level security;
create policy tenant_isolation on files.file_object using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant());
grant select, insert, update on files.file_object to taallam_app;
