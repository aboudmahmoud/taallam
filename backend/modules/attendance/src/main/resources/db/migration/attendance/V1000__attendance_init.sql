create schema if not exists attendance;
grant usage on schema attendance to taallam_app;

-- One session per class, day and period (period_no is null for daily/homeroom attendance, R9.1).
create table attendance.session (
  id uuid primary key, tenant_id uuid not null, branch_id uuid not null, class_section_id uuid not null, on_date date not null,
  period_no int, subject_id uuid, mode text not null, taken_by uuid, teacher_id uuid, submitted_at timestamptz not null,
  change_seq bigint not null default 0,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (mode in ('DAILY', 'PERIOD')),
  check ((mode = 'DAILY') = (period_no is null))
);
create unique index session_class_day_period_uq on attendance.session (class_section_id, on_date, coalesce(period_no, -1)) where deleted_at is null;
create index session_day_idx on attendance.session (tenant_id, on_date);
create index session_change_seq_idx on attendance.session (tenant_id, change_seq);
create trigger session_change_seq before insert or update on attendance.session for each row execute function platform.bump_change_seq();

-- locked: edited by an administrator, so a teacher's late offline operation does not overwrite it (ADR-0006 §6.3).
create table attendance.record (
  id uuid primary key, tenant_id uuid not null, session_id uuid not null references attendance.session(id), student_id uuid not null,
  status text not null, minutes_late int, excuse_reason text, excuse_id uuid, source text not null, taken_at timestamptz not null,
  locked boolean not null default false,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (status in ('PRESENT', 'ABSENT', 'LATE', 'EXCUSED', 'EARLY_LEAVE')),
  check (source in ('MANUAL', 'QR', 'KIOSK')),
  unique (session_id, student_id)
);
create index record_student_idx on attendance.record (tenant_id, student_id);

create table attendance.excuse (
  id uuid primary key, tenant_id uuid not null, student_id uuid not null, from_date date not null, to_date date not null,
  reason text not null, document_file_id uuid, submitted_by uuid,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (to_date >= from_date)
);
create index excuse_student_idx on attendance.excuse (tenant_id, student_id, from_date);

create table attendance.staff_attendance (
  id uuid primary key, tenant_id uuid not null, staff_id uuid not null, branch_id uuid not null, on_date date not null,
  check_in timestamptz, check_out timestamptz, source text not null, status text not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (status in ('PRESENT', 'LATE', 'ABSENT', 'ON_LEAVE')),
  unique (staff_id, on_date)
);
create index staff_attendance_day_idx on attendance.staff_attendance (tenant_id, on_date);

do $$
declare t text;
begin
  foreach t in array array['session', 'record', 'excuse', 'staff_attendance'] loop
    execute format('alter table attendance.%I enable row level security', t);
    execute format('alter table attendance.%I force row level security', t);
    execute format('create policy tenant_isolation on attendance.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update on attendance.%I to taallam_app', t);
  end loop;
end $$;
