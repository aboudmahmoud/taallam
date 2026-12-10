-- M14 online exams (ADR-0018): sittings of an approved exam, attempts, answers saved by monotonic client sequence,
-- integrity events and accommodations.

create table assessment.sitting (
  id uuid primary key, tenant_id uuid not null, exam_id uuid not null references assessment.exam(id), assessment_id uuid,
  title jsonb not null, class_ids jsonb not null default '[]',
  window_start timestamptz not null, window_end timestamptz not null, duration_min int not null check (duration_min between 1 and 600),
  shuffle_questions boolean not null default true, shuffle_options boolean not null default true,
  max_attempts int not null default 1 check (max_attempts between 1 and 10),
  offline_grace_seconds int not null default 120 check (offline_grace_seconds between 0 and 3600),
  show_results_at timestamptz, seed bigint not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (window_end > window_start)
);
create index sitting_exam_idx on assessment.sitting (exam_id) where deleted_at is null;
create index sitting_window_idx on assessment.sitting (tenant_id, window_end) where deleted_at is null;

create table assessment.sitting_accommodation (
  id uuid primary key, tenant_id uuid not null, sitting_id uuid not null references assessment.sitting(id), student_id uuid not null,
  extra_minutes int not null default 0 check (extra_minutes between 0 and 600), makeup_start timestamptz, makeup_end timestamptz,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check ((makeup_start is null) = (makeup_end is null)), check (makeup_end is null or makeup_end > makeup_start)
);
create unique index sitting_accommodation_uq on assessment.sitting_accommodation (sitting_id, student_id) where deleted_at is null;

create table assessment.attempt (
  id uuid primary key, tenant_id uuid not null, sitting_id uuid not null references assessment.sitting(id), student_id uuid not null,
  number int not null, variant_label text not null, status text not null, device_id text, user_id uuid,
  started_at timestamptz not null, deadline_at timestamptz not null, submitted_at timestamptz, last_seen_at timestamptz not null,
  auto_score numeric(8,2), score numeric(8,2), max_score numeric(8,2) not null, pending_manual int not null default 0, integrity_flags int not null default 0,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  unique (sitting_id, student_id, number)
);
-- R14.4: one attempt in progress per student and sitting.
create unique index attempt_active_uq on assessment.attempt (sitting_id, student_id) where status = 'IN_PROGRESS';
create index attempt_due_idx on assessment.attempt (tenant_id, deadline_at) where status = 'IN_PROGRESS';

-- One row per question; a save only replaces the response when its client sequence is higher (R14.2, no lost or
-- reordered answers when a journal is replayed).
create table assessment.attempt_answer (
  tenant_id uuid not null, attempt_id uuid not null references assessment.attempt(id), exam_question_id uuid not null,
  response jsonb not null, client_seq bigint not null, client_saved_at timestamptz not null, saved_at timestamptz not null,
  auto_marks numeric(7,2), needs_manual boolean not null default false, manual_marks numeric(7,2), rubric_scores jsonb, feedback text,
  graded_by uuid, graded_at timestamptz,
  primary key (attempt_id, exam_question_id)
);

create table assessment.attempt_event (
  id uuid primary key, tenant_id uuid not null, attempt_id uuid not null references assessment.attempt(id),
  kind text not null, at timestamptz not null, detail jsonb, received_at timestamptz not null
);
create index attempt_event_attempt_idx on assessment.attempt_event (attempt_id, at);

do $$
declare t text;
begin
  foreach t in array array['sitting', 'sitting_accommodation', 'attempt', 'attempt_answer', 'attempt_event'] loop
    execute format('alter table assessment.%I enable row level security', t);
    execute format('alter table assessment.%I force row level security', t);
    execute format('create policy tenant_isolation on assessment.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    if t = 'attempt_event' then
      execute format('grant select, insert on assessment.%I to taallam_app', t);
    else
      execute format('grant select, insert, update on assessment.%I to taallam_app', t);
    end if;
  end loop;
end $$;
