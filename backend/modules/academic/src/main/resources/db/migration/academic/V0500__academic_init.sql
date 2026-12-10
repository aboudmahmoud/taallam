create schema if not exists academic;
grant usage on schema academic to taallam_app;

create table academic.academic_year (
  id uuid primary key, tenant_id uuid not null, branch_id uuid not null,
  name jsonb not null, starts_on date not null, ends_on date not null, status text not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (ends_on > starts_on)
);
-- A1.1: exactly one ACTIVE academic year per branch.
create unique index academic_year_active_uq on academic.academic_year (tenant_id, branch_id) where status = 'ACTIVE' and deleted_at is null;

create table academic.term (
  id uuid primary key, tenant_id uuid not null, academic_year_id uuid not null references academic.academic_year(id),
  name jsonb not null, ordinal int not null, starts_on date not null, ends_on date not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (ends_on >= starts_on)
);
create index term_year_idx on academic.term (academic_year_id);

create table academic.grading_period (
  id uuid primary key, tenant_id uuid not null, academic_year_id uuid not null references academic.academic_year(id), term_id uuid references academic.term(id),
  kind text not null, name jsonb not null, starts_on date not null, ends_on date not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (ends_on >= starts_on)
);
create index grading_period_year_idx on academic.grading_period (academic_year_id);

create table academic.structure_node_type (
  id uuid primary key, tenant_id uuid not null, type_key text not null, label jsonb not null, depth int not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create unique index structure_node_type_key_uq on academic.structure_node_type (tenant_id, type_key) where deleted_at is null;

create table academic.structure_node (
  id uuid primary key, tenant_id uuid not null, branch_id uuid not null, parent_id uuid references academic.structure_node(id),
  type_id uuid not null references academic.structure_node_type(id), code text not null, name jsonb not null, sort_order int not null default 0,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create unique index structure_node_code_uq on academic.structure_node (tenant_id, branch_id, code) where deleted_at is null;
create index structure_node_parent_idx on academic.structure_node (parent_id);

create table academic.room (
  id uuid primary key, tenant_id uuid not null, branch_id uuid not null, code text not null, name jsonb not null, kind text not null, capacity int,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create unique index room_code_uq on academic.room (tenant_id, branch_id, code) where deleted_at is null;

create table academic.class_section (
  id uuid primary key, tenant_id uuid not null, grade_node_id uuid not null references academic.structure_node(id),
  academic_year_id uuid not null references academic.academic_year(id), code text not null, name jsonb not null, capacity int,
  homeroom_teacher_id uuid, room_id uuid references academic.room(id),
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (capacity is null or capacity >= 1)
);
create unique index class_section_code_uq on academic.class_section (tenant_id, academic_year_id, code) where deleted_at is null;
create index class_section_grade_idx on academic.class_section (grade_node_id, academic_year_id);

create table academic.subject (
  id uuid primary key, tenant_id uuid not null, code text not null, name jsonb not null, category text not null,
  credit_hours numeric(5,2), color text, language text,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create unique index subject_code_uq on academic.subject (tenant_id, code) where deleted_at is null;

create table academic.grade_subject (
  id uuid primary key, tenant_id uuid not null, grade_node_id uuid not null references academic.structure_node(id),
  subject_id uuid not null references academic.subject(id), weekly_periods int, graded boolean not null default true,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  unique (grade_node_id, subject_id)
);

create table academic.calendar_event (
  id uuid primary key, tenant_id uuid not null, academic_year_id uuid references academic.academic_year(id),
  kind text not null, title jsonb not null, starts_on date not null, ends_on date not null, branch_ids jsonb, audience jsonb,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (ends_on >= starts_on)
);
create index calendar_event_dates_idx on academic.calendar_event (tenant_id, starts_on, ends_on);

do $$
declare t text;
begin
  foreach t in array array['academic_year', 'term', 'grading_period', 'structure_node_type', 'structure_node', 'room', 'class_section',
                           'subject', 'grade_subject', 'calendar_event'] loop
    execute format('alter table academic.%I enable row level security', t);
    execute format('alter table academic.%I force row level security', t);
    execute format('create policy tenant_isolation on academic.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update on academic.%I to taallam_app', t);
  end loop;
end $$;
-- Term and grade-subject lists are replaced as a whole.
grant delete on academic.term, academic.grade_subject to taallam_app;
