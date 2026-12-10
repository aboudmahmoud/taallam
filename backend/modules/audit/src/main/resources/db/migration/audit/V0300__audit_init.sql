create schema if not exists audit;
grant usage on schema audit to taallam_app;

create table audit.audit_event (
  id                 uuid not null,
  tenant_id          uuid not null,
  actor_user_id      uuid,
  support_session_id uuid,
  action             text not null,
  entity_type        text not null,
  entity_id          uuid,
  before             jsonb,
  after              jsonb,
  ip                 text,
  user_agent         text,
  request_id         text,
  at                 timestamptz not null,
  primary key (id)
);
create index audit_entity_idx on audit.audit_event (tenant_id, entity_type, entity_id);
create index audit_actor_idx on audit.audit_event (tenant_id, actor_user_id, at);

alter table audit.audit_event enable row level security;
alter table audit.audit_event force row level security;
create policy tenant_isolation on audit.audit_event
  using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant());
-- Append-only: no UPDATE or DELETE grant for the application role.
grant select, insert on audit.audit_event to taallam_app;
