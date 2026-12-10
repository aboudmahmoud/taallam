-- M32 university mode: catalogue with prerequisites, sections, registration with waitlists, letters, GPA and standing.
create schema if not exists university;
grant usage on schema university to taallam_app;

create table university.setting (
  tenant_id uuid primary key,
  rules     jsonb not null
);

create table university.course (
  id uuid primary key, tenant_id uuid not null, department_node_id uuid not null, branch_id uuid not null, code text not null, title jsonb not null,
  credit_hours numeric(4, 2) not null check (credit_hours > 0 and credit_hours <= 30), prerequisite jsonb, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null,
  unique (tenant_id, code)
);

create table university.section (
  id uuid primary key, tenant_id uuid not null, course_id uuid not null references university.course(id), term_id uuid not null, code text not null,
  instructor_id uuid, capacity int not null check (capacity >= 1), room_id uuid, created_at timestamptz not null, created_by uuid,
  unique (tenant_id, term_id, course_id, code)
);
create index section_instructor_idx on university.section (tenant_id, instructor_id);

create table university.section_meeting (
  id uuid primary key, tenant_id uuid not null, section_id uuid not null references university.section(id) on delete cascade,
  day_of_week int not null check (day_of_week between 1 and 7), starts_at time not null, ends_at time not null, check (ends_at > starts_at)
);
create index section_meeting_idx on university.section_meeting (tenant_id, section_id);

create table university.registration_window (
  tenant_id uuid not null, term_id uuid not null, opens_at timestamptz not null, closes_at timestamptz not null, withdraw_until timestamptz not null,
  primary key (tenant_id, term_id), check (closes_at > opens_at and withdraw_until >= closes_at)
);

create table university.registration (
  id uuid primary key, tenant_id uuid not null, section_id uuid not null references university.section(id), student_id uuid not null, course_id uuid not null, term_id uuid not null,
  status text not null check (status in ('REGISTERED', 'WAITLISTED', 'DROPPED', 'COMPLETED', 'WITHDRAWN')),
  final_letter text, gpa_points numeric(4, 2), registered_at timestamptz not null, registered_by uuid, ended_at timestamptz, graded_by uuid, graded_at timestamptz,
  check ((status = 'COMPLETED') = (final_letter is not null))
);
-- A student takes a course at most once in a term.
create unique index registration_live_uq on university.registration (tenant_id, student_id, course_id, term_id) where status in ('REGISTERED', 'WAITLISTED', 'COMPLETED');
create index registration_section_idx on university.registration (tenant_id, section_id, status, registered_at);
create index registration_student_idx on university.registration (tenant_id, student_id);
do $$
declare t text;
begin
  foreach t in array array['setting', 'course', 'section', 'section_meeting', 'registration_window', 'registration'] loop
    execute format('alter table university.%I enable row level security', t);
    execute format('alter table university.%I force row level security', t);
    execute format('create policy tenant_isolation on university.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update, delete on university.%I to taallam_app', t);
  end loop;
end $$;
