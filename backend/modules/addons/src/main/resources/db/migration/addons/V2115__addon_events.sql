-- M34 events and trips: consent of the guardians, and an invoice when the event has a fee.
create schema if not exists addon_events;
grant usage on schema addon_events to taallam_app;

create table addon_events.event (
  id uuid primary key, tenant_id uuid not null, branch_id uuid not null, kind text not null check (kind in ('EVENT', 'TRIP', 'MEETING', 'COMPETITION')), title jsonb not null, description jsonb,
  starts_at timestamptz not null, ends_at timestamptz, location text, fee_minor bigint not null default 0 check (fee_minor >= 0), currency char(3) not null, requires_consent boolean not null,
  consent_deadline timestamptz, audience_class_ids jsonb not null default '[]', capacity int check (capacity > 0), created_at timestamptz not null, created_by uuid not null, cancelled_at timestamptz
);
create index event_starts_idx on addon_events.event (tenant_id, starts_at);
create table addon_events.consent (
  id uuid primary key, tenant_id uuid not null, event_id uuid not null references addon_events.event(id), student_id uuid not null, consent boolean not null, note text,
  invoice_id uuid, round int not null default 1, answered_at timestamptz not null, answered_by uuid not null, unique (event_id, student_id)
);
do $$
declare t text;
begin
  foreach t in array array['event', 'consent'] loop
    execute format('alter table addon_events.%I enable row level security', t);
    execute format('alter table addon_events.%I force row level security', t);
    execute format('create policy tenant_isolation on addon_events.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update, delete on addon_events.%I to taallam_app', t);
  end loop;
end $$;
