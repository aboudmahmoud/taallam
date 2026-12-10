-- Requests of people about their own (or their child's) personal data, Law 151/2020.
create table support.privacy_request (
  id              uuid primary key,
  tenant_id       uuid not null references tenancy.tenant(id),
  kind            text not null check (kind in ('ACCESS', 'CORRECTION', 'DELETION', 'RESTRICTION', 'PORTABILITY')),
  subject_user_id uuid not null,
  requested_by    uuid not null,
  details         text,
  status          text not null default 'RECEIVED' check (status in ('RECEIVED', 'VERIFYING', 'IN_PROGRESS', 'COMPLETED', 'REJECTED')),
  due_at          timestamptz not null,
  response        text,
  result_file_id  uuid,
  created_at      timestamptz not null,
  updated_at      timestamptz not null,
  version         bigint not null default 0
);
create index privacy_request_open_idx on support.privacy_request (tenant_id, due_at) where status not in ('COMPLETED', 'REJECTED');
create index privacy_request_by_idx on support.privacy_request (tenant_id, requested_by);

alter table support.privacy_request enable row level security;
alter table support.privacy_request force row level security;
create policy tenant_isolation on support.privacy_request using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant());
grant select, insert, update on support.privacy_request to taallam_app;
