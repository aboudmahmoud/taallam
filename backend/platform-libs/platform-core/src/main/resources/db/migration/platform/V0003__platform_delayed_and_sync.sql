-- Delayed domain events (e.g. "student absent" held back so a correction can cancel it, R9.4).
-- Like the outbox, the queue spans tenants and is read by a system relay, so it has no RLS; every statement filters by tenant.
create table platform.delayed_event (
  id             uuid primary key,
  tenant_id      uuid not null,
  dedup_key      text not null,
  due_at         timestamptz not null,
  event_type     text not null,
  aggregate_type text not null,
  aggregate_id   uuid not null,
  payload        jsonb not null,
  status         text not null default 'PENDING',
  created_at     timestamptz not null default now(),
  released_at    timestamptz,
  check (status in ('PENDING', 'RELEASED', 'CANCELLED'))
);
create unique index delayed_event_pending_key on platform.delayed_event (tenant_id, dedup_key) where status = 'PENDING';
create index delayed_event_due on platform.delayed_event (due_at) where status = 'PENDING';
grant select, insert, update on platform.delayed_event to taallam_app;

-- Offline sync operation log (ADR-0006): (tenant, user, op id) → outcome, kept 30 days so replays answer DUPLICATE.
create table platform.sync_op (
  tenant_id  uuid not null,
  user_id    uuid not null,
  op_id      uuid not null,
  op_type    text not null,
  status     text not null,
  result     jsonb,
  created_at timestamptz not null default now(),
  primary key (tenant_id, user_id, op_id)
);
create index sync_op_created on platform.sync_op (created_at);
alter table platform.sync_op enable row level security;
alter table platform.sync_op force row level security;
create policy tenant_isolation on platform.sync_op using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant());
grant select, insert, delete on platform.sync_op to taallam_app;

-- Retention: a second, delete-only policy lets the purge job remove expired rows of every tenant. It cannot read them,
-- and fresh rows stay protected by tenant_isolation.
create policy retention_purge on platform.sync_op for delete using (created_at < now() - interval '30 days');
create policy retention_purge on platform.idempotency_key for delete using (created_at < now() - interval '24 hours');
