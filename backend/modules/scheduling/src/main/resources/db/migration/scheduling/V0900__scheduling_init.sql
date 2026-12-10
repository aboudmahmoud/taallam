create schema if not exists scheduling;
grant usage on schema scheduling to taallam_app;

create table scheduling.period_template (
  id uuid primary key, tenant_id uuid not null, branch_id uuid not null, name jsonb not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create index period_template_branch_idx on scheduling.period_template (tenant_id, branch_id);

-- day_of_week is ISO-8601 (1 = Monday … 7 = Sunday).
create table scheduling.period_slot (
  id uuid primary key, tenant_id uuid not null, template_id uuid not null references scheduling.period_template(id),
  day_of_week int not null check (day_of_week between 1 and 7), period_no int not null check (period_no >= 0),
  starts_at time not null, ends_at time not null, is_break boolean not null default false,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (ends_at > starts_at)
);
create unique index period_slot_uq on scheduling.period_slot (template_id, day_of_week, period_no) where deleted_at is null;

create table scheduling.timetable (
  id uuid primary key, tenant_id uuid not null, branch_id uuid not null, academic_year_id uuid not null, term_id uuid,
  period_template_id uuid not null references scheduling.period_template(id), status text not null, effective_from date not null,
  published_at timestamptz,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (status in ('DRAFT', 'PUBLISHED', 'ARCHIVED'))
);
create index timetable_branch_idx on scheduling.timetable (tenant_id, branch_id, status, effective_from);

create table scheduling.timetable_entry (
  id uuid primary key, tenant_id uuid not null, timetable_id uuid not null references scheduling.timetable(id),
  period_slot_id uuid not null references scheduling.period_slot(id), class_section_id uuid, elective_group_id uuid,
  subject_id uuid not null, teacher_id uuid not null, room_id uuid, change_seq bigint not null default 0,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check ((class_section_id is null) <> (elective_group_id is null))
);
-- Hard conflicts (R8.2), enforced by the database as well as by the service: one teacher, room, class or elective group per slot.
create unique index entry_teacher_slot_uq on scheduling.timetable_entry (timetable_id, period_slot_id, teacher_id) where deleted_at is null;
create unique index entry_room_slot_uq on scheduling.timetable_entry (timetable_id, period_slot_id, room_id) where deleted_at is null and room_id is not null;
create unique index entry_class_slot_uq on scheduling.timetable_entry (timetable_id, period_slot_id, class_section_id) where deleted_at is null and class_section_id is not null;
create unique index entry_group_slot_uq on scheduling.timetable_entry (timetable_id, period_slot_id, elective_group_id) where deleted_at is null and elective_group_id is not null;
create index entry_change_seq_idx on scheduling.timetable_entry (tenant_id, change_seq);
create trigger timetable_entry_change_seq before insert or update on scheduling.timetable_entry for each row execute function platform.bump_change_seq();

create table scheduling.substitution (
  id uuid primary key, tenant_id uuid not null, entry_id uuid not null references scheduling.timetable_entry(id), on_date date not null,
  substitute_teacher_id uuid not null, room_id uuid, reason text, change_seq bigint not null default 0,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create unique index substitution_entry_date_uq on scheduling.substitution (entry_id, on_date) where deleted_at is null;
create index substitution_date_idx on scheduling.substitution (tenant_id, on_date);
create trigger substitution_change_seq before insert or update on scheduling.substitution for each row execute function platform.bump_change_seq();

do $$
declare t text;
begin
  foreach t in array array['period_template', 'period_slot', 'timetable', 'timetable_entry', 'substitution'] loop
    execute format('alter table scheduling.%I enable row level security', t);
    execute format('alter table scheduling.%I force row level security', t);
    execute format('create policy tenant_isolation on scheduling.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update on scheduling.%I to taallam_app', t);
  end loop;
end $$;
