-- M27–M30 analytics (ADR-0020). Read models are projections of domain events: each table is filled from the outbox
-- events of the source modules and can be rebuilt by replaying them. Surveys, observations, weights and early warnings
-- are analytics' own data.
create schema if not exists analytics;
grant usage on schema analytics to taallam_app;

-- One published assessment (grading.grades-published).
create table analytics.assessment_fact (
  tenant_id              uuid not null,
  assessment_id          uuid not null,
  subject_id             uuid not null,
  group_id               uuid not null,          -- class section, or elective group
  class_section_id       uuid,
  teaching_assignment_id uuid,
  teacher_id             uuid,
  branch_id              uuid,
  academic_year_id       uuid,
  grading_period_id      uuid not null,
  category               text,
  held_on                date,
  effective_on           date not null,          -- held_on, else the release day
  max_marks              numeric(7,2),
  exam_id                uuid,
  submitted_at           timestamptz,
  published_at           timestamptz,
  primary key (tenant_id, assessment_id)
);
create index assessment_fact_subject_idx on analytics.assessment_fact (tenant_id, subject_id, effective_on);
create index assessment_fact_teacher_idx on analytics.assessment_fact (tenant_id, teacher_id, effective_on);

-- One student's published mark. counted: a value, or ABS/CHEAT counted as zero; EXC and unmarked rows are not counted.
create table analytics.mark_fact (
  tenant_id     uuid not null,
  assessment_id uuid not null,
  student_id    uuid not null,
  subject_id    uuid not null,
  group_id      uuid not null,
  effective_on  date not null,
  academic_year_id uuid,
  earned        numeric(9,2),
  possible      numeric(9,2) not null,
  special       text,
  counted       boolean not null,
  primary key (tenant_id, assessment_id, student_id)
);
create index mark_fact_student_idx on analytics.mark_fact (tenant_id, student_id, subject_id, effective_on);
create index mark_fact_group_idx on analytics.mark_fact (tenant_id, group_id, subject_id, effective_on);

-- Class attendance (attendance.recorded replaces a whole session).
create table analytics.attendance_fact (
  tenant_id        uuid not null,
  session_id       uuid not null,
  student_id       uuid not null,
  on_date          date not null,
  class_section_id uuid not null,
  branch_id        uuid not null,
  subject_id       uuid,
  status           text not null,
  primary key (tenant_id, session_id, student_id)
);
create index attendance_fact_student_idx on analytics.attendance_fact (tenant_id, student_id, on_date);
create index attendance_fact_class_idx on analytics.attendance_fact (tenant_id, class_section_id, on_date);
create index attendance_fact_branch_idx on analytics.attendance_fact (tenant_id, branch_id, on_date);

-- Homework per student (homework.assigned, .submitted, .graded).
create table analytics.homework_fact (
  tenant_id        uuid not null,
  homework_id      uuid not null,
  student_id       uuid not null,
  subject_id       uuid,
  class_section_id uuid,
  teacher_id       uuid,
  due_at           timestamptz,
  submitted_at     timestamptz,
  late             boolean,
  marks            numeric(7,2),
  max_marks        numeric(7,2),
  primary key (tenant_id, homework_id, student_id)
);
create index homework_fact_student_idx on analytics.homework_fact (tenant_id, student_id, due_at);

-- One question of a graded online attempt (assessment.attempt-graded): mastery and item analysis.
create table analytics.item_fact (
  tenant_id        uuid not null,
  attempt_id       uuid not null,
  exam_question_id uuid not null,
  exam_id          uuid,
  assessment_id    uuid,
  student_id       uuid not null,
  subject_id       uuid,
  question_id      uuid not null,
  unit_id          uuid,
  lesson_id        uuid,
  objective_id     uuid,
  earned           numeric(7,2) not null,
  possible         numeric(7,2) not null,
  answered         boolean not null,
  chosen           jsonb not null default '[]',
  graded_on        date not null,
  primary key (tenant_id, attempt_id, exam_question_id)
);
create index item_fact_exam_idx on analytics.item_fact (tenant_id, exam_id);
create index item_fact_student_idx on analytics.item_fact (tenant_id, student_id, subject_id, graded_on);

-- Payments for the finance dashboard (finance.payment-posted, .payment-reversed).
create table analytics.payment_fact (
  tenant_id      uuid not null,
  payment_id     uuid not null,
  student_id     uuid,
  branch_id      uuid,
  paid_on        date not null,
  amount_minor   bigint not null,
  currency       text not null,
  method         text,
  primary key (tenant_id, payment_id)
);
create index payment_fact_day_idx on analytics.payment_fact (tenant_id, paid_on);

create table analytics.payment_reversal_fact (
  tenant_id    uuid not null,
  reversal_id  uuid not null,
  payment_id   uuid not null,
  kind         text not null,
  amount_minor bigint not null,
  reversed_on  date not null,
  primary key (tenant_id, reversal_id)
);
create index payment_reversal_day_idx on analytics.payment_reversal_fact (tenant_id, reversed_on);

-- Early-warning alerts: at most one open per student, rule and subject.
create table analytics.early_warning (
  id          uuid primary key,
  tenant_id   uuid not null,
  student_id  uuid not null,
  rule_key    text not null,
  subject_id  uuid,
  severity    text not null check (severity in ('INFO', 'WARNING', 'CRITICAL')),
  message     jsonb not null,
  evidence    jsonb not null default '{}',
  raised_at   timestamptz not null,
  resolved_at timestamptz
);
create unique index early_warning_open_idx on analytics.early_warning (tenant_id, student_id, rule_key, coalesce(subject_id, '00000000-0000-0000-0000-000000000000'::uuid)) where resolved_at is null;
create index early_warning_student_idx on analytics.early_warning (tenant_id, student_id, raised_at desc);

-- Teacher evaluation weights (R28.1), one row per tenant.
create table analytics.teacher_weights (
  tenant_id          uuid primary key,
  results            numeric(6,2) not null,
  results_trend      numeric(6,2) not null,
  coverage           numeric(6,2) not null,
  punctuality        numeric(6,2) not null,
  grading_turnaround numeric(6,2) not null,
  surveys            numeric(6,2) not null,
  observations       numeric(6,2) not null,
  version            bigint not null default 0,
  updated_at         timestamptz not null,
  updated_by         uuid
);

create table analytics.observation (
  id                 uuid primary key,
  tenant_id          uuid not null,
  teacher_id         uuid not null,
  observer_id        uuid not null,
  class_section_id   uuid,
  subject_id         uuid,
  observed_on        date not null,
  form_id            uuid,
  scores             jsonb not null,
  mean_score         numeric(5,2) not null,
  notes              text,
  shared_with_teacher boolean not null default true,
  created_at         timestamptz not null
);
create index observation_teacher_idx on analytics.observation (tenant_id, teacher_id, observed_on);

-- Surveys of students and parents about their teachers. Responses are only ever shown in aggregate (at least 5).
create table analytics.survey (
  id         uuid primary key,
  tenant_id  uuid not null,
  title      jsonb not null,
  questions  jsonb not null,
  audience   text not null check (audience in ('STUDENT', 'PARENT', 'BOTH')),
  opens_on   date not null,
  closes_on  date not null,
  created_at timestamptz not null,
  created_by uuid not null,
  check (closes_on >= opens_on)
);

create table analytics.survey_response (
  id                 uuid primary key,
  tenant_id          uuid not null,
  survey_id          uuid not null references analytics.survey(id),
  respondent_user_id uuid not null,
  teacher_id         uuid not null,
  answers            jsonb not null,
  mean_score         numeric(5,2) not null,
  created_at         timestamptz not null,
  unique (survey_id, respondent_user_id, teacher_id)
);
create index survey_response_teacher_idx on analytics.survey_response (tenant_id, teacher_id, created_at);

do $$
declare t text;
begin
  foreach t in array array['assessment_fact', 'mark_fact', 'attendance_fact', 'homework_fact', 'item_fact', 'payment_fact', 'payment_reversal_fact', 'early_warning',
                           'teacher_weights', 'observation', 'survey', 'survey_response'] loop
    execute format('alter table analytics.%I enable row level security', t);
    execute format('alter table analytics.%I force row level security', t);
    execute format('create policy tenant_isolation on analytics.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update, delete on analytics.%I to taallam_app', t);
  end loop;
end $$;
