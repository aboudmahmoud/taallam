-- Announcements to a chosen audience (R25). A row without sent_at waits for its scheduled time.
create table communication.announcement (
  id           uuid primary key,
  tenant_id    uuid not null references tenancy.tenant(id),
  title        jsonb not null,
  body         jsonb not null,
  audience     jsonb not null,
  channels     jsonb not null default '[]',
  critical     boolean not null default false,
  scheduled_at timestamptz,
  sent_at      timestamptz,
  recipients   int,
  created_by   uuid not null,
  created_at   timestamptz not null
);
create index announcement_due_idx on communication.announcement (tenant_id, scheduled_at) where sent_at is null;

alter table communication.announcement enable row level security;
alter table communication.announcement force row level security;
create policy tenant_isolation on communication.announcement using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant());
grant select, insert, update on communication.announcement to taallam_app;
