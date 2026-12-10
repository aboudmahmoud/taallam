-- M15–M18 grading (ADR-0018): assessments and marks with a batch workflow, audited amendments, versioned grading
-- schemes, materialized results, report cards and appeals.
create schema if not exists grading;
grant usage on schema grading to taallam_app;

create table grading.assessment (
  id uuid primary key, tenant_id uuid not null, teaching_assignment_id uuid not null, academic_year_id uuid not null, branch_id uuid not null,
  subject_id uuid not null, class_section_id uuid, elective_group_id uuid, grade_node_id uuid,
  category_key text not null, grading_period_id uuid not null, title jsonb not null, held_on date, max_marks numeric(7,2) not null check (max_marks > 0),
  exam_id uuid, sitting_id uuid, source text not null, batch_status text not null, release_on date,
  submitted_by uuid, submitted_at timestamptz, approved_by uuid, approved_at timestamptz, published_by uuid, published_at timestamptz, review_note text,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create index assessment_assignment_idx on grading.assessment (teaching_assignment_id) where deleted_at is null;
create index assessment_class_idx on grading.assessment (tenant_id, class_section_id, subject_id) where deleted_at is null;
create index assessment_period_idx on grading.assessment (grading_period_id) where deleted_at is null;

create table grading.mark (
  id uuid primary key, tenant_id uuid not null, assessment_id uuid not null references grading.assessment(id), student_id uuid not null,
  value numeric(7,2) check (value is null or value >= 0), special text check (special in ('ABS', 'EXC', 'CHEAT')), comment text, source text not null,
  published boolean not null default false,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (value is null or special is null)
);
create unique index mark_uq on grading.mark (assessment_id, student_id) where deleted_at is null;
create index mark_student_idx on grading.mark (tenant_id, student_id) where deleted_at is null;

-- AT-7.4 / R15.2: a published mark changes only through an amendment. The amendment code sets
-- taallam.mark_amendment for its own transaction; any other UPDATE or DELETE of a published mark is rejected.
create function grading.protect_published_mark() returns trigger language plpgsql as $$
begin
  if old.published and coalesce(current_setting('taallam.mark_amendment', true), '') <> 'on' then
    raise exception 'published mark % can only change through an amendment', old.id using errcode = 'P0001';
  end if;
  return case when tg_op = 'DELETE' then old else new end;
end $$;
create trigger mark_published_guard before update or delete on grading.mark for each row execute function grading.protect_published_mark();

create table grading.mark_amendment (
  id uuid primary key, tenant_id uuid not null, mark_id uuid not null references grading.mark(id),
  old_value numeric(7,2), old_special text, new_value numeric(7,2), new_special text, reason text not null, appeal_id uuid,
  actor_id uuid not null, approved_by uuid, status text not null, decided_at timestamptz,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create index mark_amendment_mark_idx on grading.mark_amendment (mark_id);

create table grading.batch_event (
  id uuid primary key, tenant_id uuid not null, assessment_id uuid not null references grading.assessment(id),
  action text not null, from_status text not null, to_status text not null, actor_id uuid not null, comment text, at timestamptz not null
);
create index batch_event_assessment_idx on grading.batch_event (assessment_id, at);

create table grading.scheme (
  id uuid primary key, tenant_id uuid not null, academic_year_id uuid not null, grade_node_id uuid, subject_id uuid, track text,
  scheme_version int not null default 1, scale_kind text not null, pass_threshold numeric(5,2) not null, rounding text not null,
  decimals int not null check (decimals between 0 and 4), rank_method text not null, absent_policy text not null, excused_policy text not null,
  categories jsonb not null, bands jsonb not null default '[]',
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create unique index scheme_uq on grading.scheme (tenant_id, academic_year_id, coalesce(grade_node_id, '00000000-0000-0000-0000-000000000000'),
  coalesce(subject_id, '00000000-0000-0000-0000-000000000000'), coalesce(track, '')) where deleted_at is null;

-- Every saved scheme version, so a published result can be traced to the rules it was computed with.
create table grading.scheme_version (
  id uuid primary key, tenant_id uuid not null, scheme_id uuid not null references grading.scheme(id), number int not null,
  snapshot jsonb not null, created_at timestamptz not null, created_by uuid,
  unique (scheme_id, number)
);

-- Materialized results (A16.1) from published marks; rebuilt for a class and subject whenever their marks change.
create table grading.result (
  id uuid primary key, tenant_id uuid not null, student_id uuid not null, subject_id uuid not null, class_section_id uuid not null,
  period_kind text not null, period_ref uuid not null, status text not null, percent numeric(7,4), earned numeric(9,2) not null, possible numeric(9,2) not null,
  letter text, gpa numeric(4,2), passed boolean, class_rank int, class_size int not null, class_average numeric(7,4), breakdown jsonb not null,
  scheme_id uuid, scheme_version int, visible_from date not null, computed_at timestamptz not null
);
create unique index result_uq on grading.result (student_id, subject_id, period_kind, period_ref);
create index result_class_idx on grading.result (tenant_id, class_section_id, subject_id, period_kind, period_ref);

create table grading.report_card (
  id uuid primary key, tenant_id uuid not null, student_id uuid not null, grading_period_id uuid not null, revision int not null,
  file_id uuid not null, locale text not null, release_at timestamptz not null, reason text,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  unique (student_id, grading_period_id, revision)
);

create table grading.appeal (
  id uuid primary key, tenant_id uuid not null, mark_id uuid not null references grading.mark(id), assessment_id uuid not null, student_id uuid not null,
  original_value numeric(7,2), reason text not null, fee_minor bigint not null default 0, currency text not null, invoice_id uuid,
  status text not null, remarker_ids jsonb not null default '[]', remark_value numeric(7,2), remarked_by uuid, decision_reason text, decided_by uuid,
  filed_by uuid not null, history jsonb not null default '[]',
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
-- R18.1: one live appeal per mark (a withdrawn one may be filed again).
create unique index appeal_open_uq on grading.appeal (mark_id) where status <> 'WITHDRAWN' and deleted_at is null;
create index appeal_status_idx on grading.appeal (tenant_id, status);
create index appeal_invoice_idx on grading.appeal (invoice_id) where invoice_id is not null;

create table grading.setting (
  tenant_id uuid primary key, appeal_window_days int not null default 7 check (appeal_window_days between 1 and 90),
  appeal_fee_minor bigint not null default 0 check (appeal_fee_minor >= 0), currency text not null default 'EGP',
  updated_at timestamptz not null, updated_by uuid
);

do $$
declare t text;
begin
  foreach t in array array['assessment', 'mark', 'mark_amendment', 'batch_event', 'scheme', 'scheme_version', 'result', 'report_card', 'appeal', 'setting'] loop
    execute format('alter table grading.%I enable row level security', t);
    execute format('alter table grading.%I force row level security', t);
    execute format('create policy tenant_isolation on grading.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    if t in ('batch_event', 'scheme_version') then
      execute format('grant select, insert on grading.%I to taallam_app', t);
    elsif t = 'result' then
      execute format('grant select, insert, update, delete on grading.%I to taallam_app', t);
    else
      execute format('grant select, insert, update on grading.%I to taallam_app', t);
    end if;
  end loop;
end $$;
