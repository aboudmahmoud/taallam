-- M5: syllabus tree, teaching plans, lesson deliveries and coverage settings.

create table curriculum.syllabus (
  id uuid primary key, tenant_id uuid not null, subject_id uuid not null, grade_node_id uuid not null, academic_year_id uuid not null,
  status text not null default 'DRAFT',
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create unique index syllabus_unique on curriculum.syllabus (tenant_id, subject_id, grade_node_id, academic_year_id) where deleted_at is null;

create table curriculum.syllabus_unit (
  id uuid primary key, tenant_id uuid not null, syllabus_id uuid not null references curriculum.syllabus(id), code text not null, title jsonb not null, ordinal int not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create index syllabus_unit_syllabus_idx on curriculum.syllabus_unit (syllabus_id);

create table curriculum.syllabus_lesson (
  id uuid primary key, tenant_id uuid not null, syllabus_id uuid not null references curriculum.syllabus(id), unit_id uuid not null references curriculum.syllabus_unit(id),
  code text not null, title jsonb not null, ordinal int not null, planned_periods int not null default 1 check (planned_periods between 1 and 100),
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create index syllabus_lesson_syllabus_idx on curriculum.syllabus_lesson (syllabus_id);

create table curriculum.learning_objective (
  id uuid primary key, tenant_id uuid not null, lesson_id uuid not null references curriculum.syllabus_lesson(id), code text not null, text jsonb not null, bloom_level text,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create index learning_objective_lesson_idx on curriculum.learning_objective (lesson_id);

create table curriculum.teaching_plan (
  id uuid primary key, tenant_id uuid not null, syllabus_id uuid not null references curriculum.syllabus(id), class_section_id uuid not null,
  subject_id uuid not null, term_id uuid not null, status text not null default 'DRAFT',
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create unique index teaching_plan_unique on curriculum.teaching_plan (tenant_id, class_section_id, syllabus_id, term_id) where deleted_at is null;
create index teaching_plan_class_idx on curriculum.teaching_plan (tenant_id, class_section_id);

create table curriculum.plan_item (
  id uuid primary key, tenant_id uuid not null, plan_id uuid not null references curriculum.teaching_plan(id), lesson_id uuid not null references curriculum.syllabus_lesson(id),
  week_start date not null, ordinal int not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create unique index plan_item_unique on curriculum.plan_item (plan_id, lesson_id) where deleted_at is null;

-- A lesson can be taught over several periods; coverage counts distinct lessons. client_op_id makes offline replays harmless.
create table curriculum.lesson_delivery (
  id uuid primary key, tenant_id uuid not null, plan_id uuid not null references curriculum.teaching_plan(id), lesson_id uuid not null references curriculum.syllabus_lesson(id),
  teacher_id uuid not null, taught_on date not null, period_no int, notes text, client_op_id text,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create index lesson_delivery_plan_idx on curriculum.lesson_delivery (plan_id, taught_on);
create unique index lesson_delivery_op on curriculum.lesson_delivery (tenant_id, client_op_id) where client_op_id is not null;

-- R5.4: tolerance before a class counts as ahead or behind.
create table curriculum.setting (
  tenant_id uuid primary key, coverage_tolerance_weeks numeric(4,1) not null default 1.0 check (coverage_tolerance_weeks > 0),
  updated_at timestamptz not null default now(), updated_by uuid
);

do $$
declare t text;
begin
  foreach t in array array['syllabus', 'syllabus_unit', 'syllabus_lesson', 'learning_objective', 'teaching_plan', 'plan_item', 'lesson_delivery', 'setting'] loop
    execute format('alter table curriculum.%I enable row level security', t);
    execute format('alter table curriculum.%I force row level security', t);
    execute format('create policy tenant_isolation on curriculum.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update on curriculum.%I to taallam_app', t);
  end loop;
end $$;
