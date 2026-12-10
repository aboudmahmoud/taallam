-- M31 nursery mode: daily reports, milestones, incidents and pickup verification.
create schema if not exists nursery;
grant usage on schema nursery to taallam_app;

create table nursery.setting (
  tenant_id uuid primary key,
  send_at   time not null default '15:00',
  auto_send boolean not null default true
);

create table nursery.daily_report (
  id uuid primary key, tenant_id uuid not null, student_id uuid not null, day date not null,
  mood text check (mood in ('HAPPY', 'CALM', 'TIRED', 'UPSET', 'SICK')), notes text,
  status text not null default 'DRAFT' check (status in ('DRAFT', 'SENT')), sent_at timestamptz,
  updated_at timestamptz not null, updated_by uuid,
  unique (tenant_id, student_id, day)
);
create index daily_report_day_idx on nursery.daily_report (tenant_id, day, status);

create table nursery.report_entry (
  id uuid primary key, tenant_id uuid not null, report_id uuid not null references nursery.daily_report(id) on delete cascade,
  kind text not null check (kind in ('MEAL', 'NAP', 'TOILET', 'ACTIVITY', 'PHOTO', 'HEALTH', 'INCIDENT')),
  at time not null, data jsonb not null default '{}', photo_file_id uuid, created_at timestamptz not null, created_by uuid
);
create index report_entry_report_idx on nursery.report_entry (report_id);
create index report_entry_photo_idx on nursery.report_entry (tenant_id, photo_file_id) where photo_file_id is not null;

create table nursery.incident (
  id uuid primary key, tenant_id uuid not null, student_id uuid not null, kind text not null check (kind in ('INJURY', 'ILLNESS', 'BEHAVIOR', 'MEDICATION', 'OTHER')),
  description text not null, action_taken text, at timestamptz not null, family_notified boolean not null, created_at timestamptz not null, created_by uuid not null
);
create index incident_student_idx on nursery.incident (tenant_id, student_id, at desc);

create table nursery.skill_area (
  id uuid primary key, tenant_id uuid not null, name jsonb not null, ordinal int not null
);
create table nursery.milestone (
  id uuid primary key, tenant_id uuid not null, skill_area_id uuid not null references nursery.skill_area(id), description jsonb not null,
  age_from_months int not null, age_to_months int not null, ordinal int not null, check (age_to_months >= age_from_months)
);
create table nursery.milestone_rating (
  id uuid primary key, tenant_id uuid not null, student_id uuid not null, milestone_id uuid not null references nursery.milestone(id),
  rating text not null check (rating in ('NOT_YET', 'EMERGING', 'ACHIEVED')), note text, rated_on date not null, rated_by uuid not null, created_at timestamptz not null
);
create index milestone_rating_idx on nursery.milestone_rating (tenant_id, student_id, milestone_id, created_at desc);

-- People a guardian allows to collect the child, besides the guardians marked can_pickup in the people module.
create table nursery.pickup_authorization (
  id uuid primary key, tenant_id uuid not null, student_id uuid not null, full_name text not null, relation text, phone text not null, photo_file_id uuid,
  valid_to date, created_at timestamptz not null, created_by uuid not null, revoked_at timestamptz
);
create index pickup_authorization_student_idx on nursery.pickup_authorization (tenant_id, student_id);

-- One-time codes: only a keyed hash is stored. authorization_id is a pickup_authorization or a guardian of the child.
create table nursery.pickup_code (
  id uuid primary key, tenant_id uuid not null, student_id uuid not null, authorization_id uuid not null, code_hash text not null,
  expires_at timestamptz not null, attempts int not null default 0, used_at timestamptz, created_at timestamptz not null
);
create index pickup_code_auth_idx on nursery.pickup_code (tenant_id, student_id, authorization_id, created_at desc);

create table nursery.pickup (
  id uuid primary key, tenant_id uuid not null, student_id uuid not null, authorization_id uuid not null, person_name text not null, method text not null check (method in ('OTP', 'QR', 'PHOTO')),
  on_day date not null, at timestamptz not null, verified_by uuid not null,
  unique (tenant_id, student_id, on_day)
);
do $$
declare t text;
begin
  foreach t in array array['setting', 'daily_report', 'report_entry', 'incident', 'skill_area', 'milestone', 'milestone_rating', 'pickup_authorization', 'pickup_code', 'pickup'] loop
    execute format('alter table nursery.%I enable row level security', t);
    execute format('alter table nursery.%I force row level security', t);
    execute format('create policy tenant_isolation on nursery.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update, delete on nursery.%I to taallam_app', t);
  end loop;
end $$;
