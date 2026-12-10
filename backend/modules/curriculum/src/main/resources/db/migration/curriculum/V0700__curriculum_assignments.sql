create schema if not exists curriculum;
grant usage on schema curriculum to taallam_app;

create table curriculum.elective_group (
  id uuid primary key, tenant_id uuid not null, academic_year_id uuid not null, subject_id uuid not null, name jsonb not null, weekly_periods int,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create index elective_group_year_idx on curriculum.elective_group (tenant_id, academic_year_id);

create table curriculum.elective_member (
  id uuid primary key, tenant_id uuid not null, elective_group_id uuid not null references curriculum.elective_group(id), student_id uuid not null,
  valid_from date not null, valid_to date,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create index elective_member_group_idx on curriculum.elective_member (elective_group_id);
create index elective_member_student_idx on curriculum.elective_member (student_id);

-- R4.1/R4.3: history is kept; a teacher change closes the old row (valid_to) and opens a new one.
create table curriculum.teaching_assignment (
  id uuid primary key, tenant_id uuid not null, academic_year_id uuid not null, teacher_id uuid not null, subject_id uuid not null,
  class_section_id uuid, elective_group_id uuid references curriculum.elective_group(id), role text not null,
  valid_from date not null, valid_to date,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check ((class_section_id is null) <> (elective_group_id is null)),
  check (valid_to is null or valid_to >= valid_from)
);
create index teaching_assignment_teacher_idx on curriculum.teaching_assignment (tenant_id, teacher_id, valid_from);
create index teaching_assignment_class_idx on curriculum.teaching_assignment (class_section_id, subject_id);

do $$
declare t text;
begin
  foreach t in array array['elective_group', 'elective_member', 'teaching_assignment'] loop
    execute format('alter table curriculum.%I enable row level security', t);
    execute format('alter table curriculum.%I force row level security', t);
    execute format('create policy tenant_isolation on curriculum.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update on curriculum.%I to taallam_app', t);
  end loop;
end $$;
