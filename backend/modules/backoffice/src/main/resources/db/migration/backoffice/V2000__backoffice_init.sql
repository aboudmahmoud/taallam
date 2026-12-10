create schema if not exists backoffice;
grant usage on schema backoffice to taallam_app;

-- True while the current tenant is the platform's own. Its users are the operators (ADR-0022).
create function backoffice.is_platform() returns boolean language sql stable as
$$ select exists (select 1 from tenancy.tenant where id = platform.current_tenant() and code = 'taallam-platform') $$;
grant execute on function backoffice.is_platform() to taallam_app;

create table backoffice.plan (
  id            uuid primary key,
  plan_key      text not null unique,
  name          jsonb not null,
  pricing       text not null check (pricing in ('PER_STUDENT', 'PER_MODULE', 'FLAT')),
  price_minor   bigint not null check (price_minor >= 0),
  currency      text not null,
  billing_cycle text not null check (billing_cycle in ('MONTHLY', 'TERMLY', 'YEARLY')),
  modules       jsonb not null,
  limits        jsonb not null default '{}',
  created_at    timestamptz not null
);

-- One open subscription per institution. Its existence also says that onboarding finished.
create table backoffice.subscription (
  id         uuid primary key,
  tenant_id  uuid not null references tenancy.tenant(id),
  plan_id    uuid not null references backoffice.plan(id),
  starts_on  date not null,
  ends_on    date,
  template   text,
  created_at timestamptz not null
);
create unique index subscription_open_uq on backoffice.subscription (tenant_id) where ends_on is null;

create table backoffice.usage_record (
  tenant_id       uuid not null references tenancy.tenant(id),
  day             date not null,
  active_students bigint not null default 0,
  active_users    bigint not null default 0,
  storage_bytes   bigint not null default 0,
  sms_sent        bigint not null default 0,
  pdf_rendered    bigint not null default 0,
  measured_at     timestamptz not null,
  primary key (tenant_id, day)
);

create table backoffice.platform_invoice (
  id           uuid primary key,
  tenant_id    uuid not null references tenancy.tenant(id),
  plan_id      uuid not null references backoffice.plan(id),
  period_from  date not null,
  period_to    date not null,
  quantity     bigint not null,
  amount_minor bigint not null,
  currency     text not null,
  status       text not null check (status in ('ISSUED', 'PAID', 'VOID')),
  due_on       date not null,
  issued_at    timestamptz not null,
  settled_at   timestamptz,
  unique (tenant_id, period_from)
);

create table backoffice.support_session (
  id                 uuid primary key,
  tenant_id          uuid not null references tenancy.tenant(id),
  operator_tenant_id uuid not null references tenancy.tenant(id),
  operator_user_id   uuid not null,
  operator_name      text not null,
  reason             text not null,
  duration_minutes   int not null check (duration_minutes between 5 and 240),
  status             text not null check (status in ('PENDING', 'APPROVED', 'REJECTED', 'REVOKED')),
  decided_by         uuid,
  decision_comment   text,
  requested_at       timestamptz not null,
  starts_at          timestamptz,
  ends_at            timestamptz
);
create index support_session_tenant_idx on backoffice.support_session (tenant_id, requested_at desc);

-- Operators see every row. An institution reads its own and can change nothing but the support sessions about itself.
alter table backoffice.plan enable row level security;
alter table backoffice.plan force row level security;
create policy plan_read on backoffice.plan for select using (true);
create policy plan_write on backoffice.plan for all using (backoffice.is_platform()) with check (backoffice.is_platform());
grant select, insert, update on backoffice.plan to taallam_app;

do $$
declare t text;
begin
  foreach t in array array['subscription', 'usage_record', 'platform_invoice'] loop
    execute format('alter table backoffice.%I enable row level security', t);
    execute format('alter table backoffice.%I force row level security', t);
    execute format('create policy own_read on backoffice.%I for select using (tenant_id = platform.current_tenant())', t);
    execute format('create policy operator_all on backoffice.%I for all using (backoffice.is_platform()) with check (backoffice.is_platform())', t);
    execute format('grant select, insert, update on backoffice.%I to taallam_app', t);
  end loop;
end $$;

alter table backoffice.support_session enable row level security;
alter table backoffice.support_session force row level security;
create policy operator_read on backoffice.support_session for select using (operator_tenant_id = platform.current_tenant() and backoffice.is_platform());
create policy operator_request on backoffice.support_session for insert
  with check (operator_tenant_id = platform.current_tenant() and backoffice.is_platform() and status = 'PENDING');
create policy tenant_read on backoffice.support_session for select using (tenant_id = platform.current_tenant());
create policy tenant_decide on backoffice.support_session for update using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant());
grant select, insert, update on backoffice.support_session to taallam_app;

insert into backoffice.plan (id, plan_key, name, pricing, price_minor, currency, billing_cycle, modules, limits, created_at) values
  ('019b0000-0000-7000-8000-000000000001', 'standard', '{"ar":"الأساسية","en":"Standard"}', 'PER_STUDENT', 1500, 'EGP', 'MONTHLY',
   '["admissions","curriculum","content","homework","scheduling","attendance","support","questions","exams","online-exams","grading","appeals","finance","online-payments","chat","analytics","teacher-evaluation","tutoring","nursery","university"]', '{}', now()),
  ('019b0000-0000-7000-8000-000000000002', 'complete', '{"ar":"الكاملة","en":"Complete"}', 'PER_STUDENT', 2500, 'EGP', 'MONTHLY',
   '["admissions","curriculum","content","homework","scheduling","attendance","support","questions","exams","online-exams","grading","appeals","finance","online-payments","chat","notifications-sms","notifications-whatsapp","analytics","teacher-evaluation","tutoring","nursery","university","transport","library","inventory","hr","canteen","events","certificates","forms","liveclass","ai"]', '{}', now());
