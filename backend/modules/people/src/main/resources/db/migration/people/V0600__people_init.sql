create schema if not exists people;
grant usage on schema people to taallam_app;

-- Per-tenant counters (student codes, staff codes, application numbers). Updated with row locks.
create table people.code_sequence (
  tenant_id uuid not null, scope_key text not null, next_value bigint not null,
  primary key (tenant_id, scope_key)
);

create table people.student (
  id uuid primary key, tenant_id uuid not null, branch_id uuid not null,
  student_code text not null, full_name jsonb not null, birth_date date not null, gender text not null,
  national_id_enc text, national_id_hash text, national_id_last4 text, nationality text, religion text, address text,
  photo_file_id uuid, status text not null, user_id uuid,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create unique index student_code_uq on people.student (tenant_id, student_code);
create unique index student_national_id_uq on people.student (tenant_id, national_id_hash) where national_id_hash is not null and deleted_at is null;
create index student_branch_idx on people.student (tenant_id, branch_id, status);
create index student_name_idx on people.student using gin (to_tsvector('simple', full_name::text));

create table people.guardian (
  id uuid primary key, tenant_id uuid not null, full_name jsonb not null, phone_e164 text not null, email text,
  national_id_enc text, occupation text, user_id uuid,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create unique index guardian_phone_uq on people.guardian (tenant_id, phone_e164) where deleted_at is null;

create table people.student_guardian (
  id uuid primary key, tenant_id uuid not null,
  student_id uuid not null references people.student(id), guardian_id uuid not null references people.guardian(id),
  relation text not null, is_primary boolean not null default false, financially_responsible boolean not null default false,
  can_pickup boolean not null default false, can_view boolean not null default true,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create unique index student_guardian_uq on people.student_guardian (student_id, guardian_id) where deleted_at is null;
create index student_guardian_guardian_idx on people.student_guardian (guardian_id);

create table people.enrollment (
  id uuid primary key, tenant_id uuid not null, student_id uuid not null references people.student(id),
  academic_year_id uuid not null, class_section_id uuid not null, status text not null,
  enrolled_on date not null, left_on date, reason text,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (left_on is null or left_on >= enrolled_on - 1)
);
create index enrollment_student_idx on people.enrollment (student_id, enrolled_on desc);
create index enrollment_class_idx on people.enrollment (class_section_id, enrolled_on, left_on);
-- At most one open enrollment per student.
create unique index enrollment_open_uq on people.enrollment (student_id) where left_on is null and deleted_at is null;

create table people.person_document (
  id uuid primary key, tenant_id uuid not null, owner_id uuid not null, owner_type text not null,
  doc_type text not null, file_id uuid not null, expires_on date, verification text not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create index person_document_owner_idx on people.person_document (owner_id);
create index person_document_file_idx on people.person_document (file_id);

create table people.medical_profile (
  id uuid primary key, tenant_id uuid not null, student_id uuid not null unique references people.student(id),
  blood_type text, allergies_enc text, conditions_enc text, medications_enc text, alert_summary text, emergency_contacts_enc text,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);

create table people.staff (
  id uuid primary key, tenant_id uuid not null, branch_id uuid not null, staff_code text not null, full_name jsonb not null,
  phone_e164 text, email text, job_title text not null, user_id uuid, max_weekly_periods int,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create unique index staff_code_uq on people.staff (tenant_id, staff_code);
create unique index staff_phone_uq on people.staff (tenant_id, phone_e164) where phone_e164 is not null and deleted_at is null;

create table people.staff_contract (
  id uuid primary key, tenant_id uuid not null, staff_id uuid not null references people.staff(id),
  kind text not null, starts_on date not null, ends_on date, pay_basis text not null,
  monthly_minor bigint, per_session_minor bigint, currency text not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (ends_on is null or ends_on >= starts_on)
);
create index staff_contract_staff_idx on people.staff_contract (staff_id);

create table people.staff_qualification (
  id uuid primary key, tenant_id uuid not null, staff_id uuid not null references people.staff(id),
  title text not null, institution text, year int,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create index staff_qualification_staff_idx on people.staff_qualification (staff_id);

create table people.staff_teachable (
  id uuid primary key, tenant_id uuid not null, staff_id uuid not null references people.staff(id),
  subject_id uuid not null, grade_node_id uuid,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create index staff_teachable_staff_idx on people.staff_teachable (staff_id);

create table people.admission_stage (
  id uuid primary key, tenant_id uuid not null, stage_key text not null, name jsonb not null, ordinal int not null, terminal boolean not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create unique index admission_stage_key_uq on people.admission_stage (tenant_id, stage_key) where deleted_at is null;

create table people.application (
  id uuid primary key, tenant_id uuid not null, number text not null, branch_id uuid not null, academic_year_id uuid not null,
  target_grade_node_id uuid not null, applicant_enc text not null, applicant_name jsonb not null, guardian_enc text not null, guardian_phone text not null,
  previous_school text, document_file_ids jsonb, stage_id uuid not null references people.admission_stage(id), status text not null,
  student_id uuid references people.student(id), submitted_at timestamptz not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create unique index application_number_uq on people.application (tenant_id, number);
create index application_stage_idx on people.application (tenant_id, stage_id, submitted_at desc);

create table people.application_event (
  id uuid primary key, tenant_id uuid not null, application_id uuid not null references people.application(id),
  from_stage uuid, to_stage uuid not null, note text, actor_id uuid, at timestamptz not null
);
create index application_event_app_idx on people.application_event (application_id, at);

create table people.interview (
  id uuid primary key, tenant_id uuid not null, application_id uuid not null references people.application(id),
  at timestamptz not null, interviewer_id uuid not null, result text not null, notes text,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create index interview_app_idx on people.interview (application_id);

do $$
declare t text;
begin
  foreach t in array array['code_sequence', 'student', 'guardian', 'student_guardian', 'enrollment', 'person_document', 'medical_profile', 'staff',
                           'staff_contract', 'staff_qualification', 'staff_teachable', 'admission_stage', 'application', 'application_event', 'interview'] loop
    execute format('alter table people.%I enable row level security', t);
    execute format('alter table people.%I force row level security', t);
    execute format('create policy tenant_isolation on people.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update on people.%I to taallam_app', t);
  end loop;
end $$;
-- Teachable subjects and qualifications are replaced as a whole on staff update.
grant delete on people.staff_teachable, people.staff_qualification to taallam_app;
