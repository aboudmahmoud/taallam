-- Platform infrastructure: roles, schema, outbox, idempotency, consumer de-duplication.
-- Runs as the migration owner. The application connects as taallam_app (no BYPASSRLS).

do $$
begin
  if not exists (select 1 from pg_roles where rolname = 'taallam_app') then
    create role taallam_app login password '${app_db_password}' nosuperuser nobypassrls;
  else
    alter role taallam_app password '${app_db_password}';
  end if;
end $$;

create schema if not exists platform;
grant usage on schema platform to taallam_app;

-- Helper used by every RLS policy: the current tenant or NULL (fails closed).
create or replace function platform.current_tenant() returns uuid
  language sql stable as $$ select nullif(current_setting('app.tenant_id', true), '')::uuid $$;
grant execute on function platform.current_tenant() to taallam_app;

-- Monotonic change sequence for offline sync cursors (ADR-0006).
create sequence platform.change_seq;
grant usage on sequence platform.change_seq to taallam_app;

create or replace function platform.bump_change_seq() returns trigger language plpgsql as $$
begin
  new.change_seq := nextval('platform.change_seq');
  return new;
end $$;

create table platform.outbox_event (
  id             uuid primary key,
  tenant_id      uuid not null,
  aggregate_type text not null,
  aggregate_id   uuid not null,
  event_type     text not null,
  payload        jsonb not null,
  occurred_at    timestamptz not null,
  published_at   timestamptz,
  attempts       int not null default 0,
  last_error     text
);
create index outbox_unpublished on platform.outbox_event (occurred_at) where published_at is null;
grant select, insert, update on platform.outbox_event to taallam_app;

create table platform.consumed_event (
  consumer    text not null,
  event_id    uuid not null,
  consumed_at timestamptz not null default now(),
  primary key (consumer, event_id)
);
grant select, insert on platform.consumed_event to taallam_app;

create table platform.idempotency_key (
  tenant_id     uuid not null,
  user_id       uuid not null,
  key           text not null,
  request_hash  text not null,
  status        int not null,
  response_body text,
  content_type  text,
  created_at    timestamptz not null default now(),
  primary key (tenant_id, user_id, key)
);
alter table platform.idempotency_key enable row level security;
alter table platform.idempotency_key force row level security;
create policy tenant_isolation on platform.idempotency_key
  using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant());
grant select, insert, update, delete on platform.idempotency_key to taallam_app;
