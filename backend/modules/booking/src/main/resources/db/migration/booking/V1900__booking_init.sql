-- M26 tutoring (ADR-0021): offerings, sessions, external learners, bookings (holds, waitlist), check-ins and teacher settlements.
create schema if not exists booking;
grant usage on schema booking to taallam_app;

create table booking.offering (
  id uuid primary key, tenant_id uuid not null, branch_id uuid not null, subject_id uuid not null, grade_node_id uuid,
  teacher_id uuid not null,                         -- people staff id
  title jsonb not null, description jsonb, pricing text not null, price_minor bigint not null, currency char(3) not null,
  capacity int not null, teacher_share_pct numeric(5, 2) not null, open_to_external boolean not null default false,
  full_refund_hours int not null default 24, partial_refund_hours int not null default 6, partial_refund_pct numeric(5, 2) not null default 50,
  status text not null default 'ACTIVE',
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (pricing in ('PER_SESSION', 'MONTHLY')), check (price_minor >= 0), check (capacity >= 1),
  check (teacher_share_pct between 0 and 100), check (partial_refund_pct between 0 and 100),
  check (full_refund_hours >= partial_refund_hours and partial_refund_hours >= 0), check (status in ('ACTIVE', 'ARCHIVED'))
);
create index offering_branch_idx on booking.offering (tenant_id, branch_id, status);
create index offering_teacher_idx on booking.offering (tenant_id, teacher_id);

create table booking.session (
  id uuid primary key, tenant_id uuid not null, offering_id uuid not null references booking.offering(id),
  starts_at timestamptz not null, ends_at timestamptz not null, room_id uuid, online_url text, status text not null default 'SCHEDULED',
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (ends_at > starts_at), check (status in ('SCHEDULED', 'CANCELLED', 'COMPLETED'))
);
create index session_offering_idx on booking.session (tenant_id, offering_id, starts_at);
create index session_time_idx on booking.session (tenant_id, starts_at);

-- A learner from outside the school (R26.2). The id is also the person id of the learner's account (Self scope).
create table booking.external_learner (
  id uuid primary key, tenant_id uuid not null, user_id uuid not null, full_name text not null, phone_e164 text not null,
  birth_date date not null, home_branch_id uuid not null, guardian_phone text, guardian_user_id uuid, guardian_consent_id uuid,
  guardian_challenge_id uuid, consent_requested_at timestamptz,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create unique index external_learner_phone_uq on booking.external_learner (tenant_id, phone_e164) where deleted_at is null;
create unique index external_learner_user_uq on booking.external_learner (tenant_id, user_id) where deleted_at is null;

-- One row per learner per session. A monthly package books its month's sessions as rows sharing package_id.
-- WAITLISTED rows are the waitlist: their order is waitlisted_at.
create table booking.booking (
  id uuid primary key, tenant_id uuid not null, package_id uuid not null, session_id uuid not null references booking.session(id),
  offering_id uuid not null references booking.offering(id), learner_id uuid not null, learner_type text not null, booked_by uuid,
  status text not null, pay_at text not null, hold_expires_at timestamptz, waitlisted_at timestamptz, promoted_at timestamptz,
  invoice_id uuid, price_minor bigint not null, currency char(3) not null, share_minor bigint not null,
  refund_minor bigint not null default 0, cancel_reason text, cancelled_at timestamptz, idempotency_key text,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (learner_type in ('STUDENT', 'EXTERNAL')), check (pay_at in ('ONLINE', 'CENTER')),
  check (status in ('HELD', 'CONFIRMED', 'WAITLISTED', 'CANCELLED', 'NO_SHOW', 'ATTENDED')),
  check (price_minor >= 0 and share_minor >= 0 and refund_minor >= 0)
);
create index booking_session_idx on booking.booking (tenant_id, session_id, status);
create index booking_package_idx on booking.booking (tenant_id, package_id);
create index booking_learner_idx on booking.booking (tenant_id, learner_id, created_at);
create index booking_invoice_idx on booking.booking (tenant_id, invoice_id);
create index booking_hold_idx on booking.booking (tenant_id, hold_expires_at) where status = 'HELD';
create unique index booking_key_uq on booking.booking (tenant_id, idempotency_key, session_id) where idempotency_key is not null;
-- A learner holds at most one live seat (or waitlist place) per session.
create unique index booking_live_uq on booking.booking (tenant_id, session_id, learner_id) where status in ('HELD', 'CONFIRMED', 'WAITLISTED', 'ATTENDED', 'NO_SHOW');

create table booking.check_in (
  booking_id uuid primary key references booking.booking(id), tenant_id uuid not null, at timestamptz not null, by_user_id uuid not null,
  method text not null, check (method in ('QR', 'MANUAL'))
);

create table booking.settlement (
  id uuid primary key, tenant_id uuid not null, teacher_id uuid not null, period text not null, gross_minor bigint not null, share_minor bigint not null,
  currency char(3) not null, status text not null default 'DRAFT', approved_by uuid, approved_at timestamptz, paid_at timestamptz,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (status in ('DRAFT', 'APPROVED', 'PAID')), unique (tenant_id, teacher_id, period)
);

create table booking.settlement_line (
  settlement_id uuid not null references booking.settlement(id) on delete cascade, tenant_id uuid not null, session_id uuid not null,
  attendees int not null, revenue_minor bigint not null, share_minor bigint not null, primary key (settlement_id, session_id)
);

do $$
declare t text;
begin
  foreach t in array array['offering', 'session', 'external_learner', 'booking', 'check_in', 'settlement', 'settlement_line'] loop
    execute format('alter table booking.%I enable row level security', t);
    execute format('alter table booking.%I force row level security', t);
    execute format('create policy tenant_isolation on booking.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update, delete on booking.%I to taallam_app', t);
  end loop;
end $$;
