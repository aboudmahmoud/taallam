create schema if not exists assessment;
grant usage on schema assessment to taallam_app;

-- M11 question bank. The question row holds metadata and status; content lives in immutable versions so an exam keeps
-- exactly what it was built and approved with.
create table assessment.question (
  id uuid primary key, tenant_id uuid not null, subject_id uuid not null, grade_node_id uuid, unit_id uuid, lesson_id uuid, objective_id uuid,
  type text not null, difficulty int not null check (difficulty between 1 and 5), bloom_level text, default_marks numeric(6,2) not null check (default_marks > 0),
  lang text not null, tags jsonb not null default '[]', status text not null, author_id uuid, source text not null,
  current_version int not null default 1, approved_by uuid, approved_at timestamptz, search_text text not null default '',
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create index question_subject_idx on assessment.question (tenant_id, subject_id, status) where deleted_at is null;
create index question_author_idx on assessment.question (tenant_id, author_id) where deleted_at is null;

create table assessment.question_version (
  id uuid primary key, tenant_id uuid not null, question_id uuid not null references assessment.question(id), number int not null,
  type text not null, stem jsonb not null, options jsonb not null default '[]', answer_spec jsonb, rubric jsonb, default_marks numeric(6,2) not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  unique (question_id, number)
);

-- M12 exams. Sections and questions are edited as one structure; variants are generated from the exam seed.
create table assessment.exam (
  id uuid primary key, tenant_id uuid not null, branch_id uuid not null, subject_id uuid not null, grade_node_id uuid not null, academic_year_id uuid,
  title jsonb not null, instructions jsonb, duration_min int not null check (duration_min between 1 and 600), total_marks numeric(7,2) not null default 0,
  mode text not null, lang text not null, status text not null, is_template boolean not null default false, author_id uuid,
  held_on date, term_label jsonb, shuffle_questions boolean not null default true, shuffle_options boolean not null default true,
  variant_count int not null default 1 check (variant_count between 1 and 6), seed bigint not null, blueprint jsonb,
  submitted_at timestamptz, approved_by uuid, approved_at timestamptz, review_note text, copied_from uuid,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create index exam_subject_idx on assessment.exam (tenant_id, branch_id, subject_id) where deleted_at is null;
create index exam_author_idx on assessment.exam (tenant_id, author_id) where deleted_at is null;

create table assessment.exam_section (
  id uuid primary key, tenant_id uuid not null, exam_id uuid not null references assessment.exam(id), title jsonb not null, instructions jsonb, ordinal int not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create index exam_section_exam_idx on assessment.exam_section (exam_id) where deleted_at is null;

create table assessment.exam_question (
  id uuid primary key, tenant_id uuid not null, exam_id uuid not null references assessment.exam(id), section_id uuid not null references assessment.exam_section(id),
  question_version_id uuid not null references assessment.question_version(id), marks numeric(6,2) not null check (marks > 0), ordinal int not null,
  answer_lines int,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create index exam_question_exam_idx on assessment.exam_question (exam_id) where deleted_at is null;
create index exam_question_version_idx on assessment.exam_question (question_version_id) where deleted_at is null;

create table assessment.exam_variant (
  id uuid primary key, tenant_id uuid not null, exam_id uuid not null references assessment.exam(id), label text not null, seed bigint not null,
  question_order jsonb not null, answer_key jsonb not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create unique index exam_variant_label on assessment.exam_variant (exam_id, label) where deleted_at is null;

do $$
declare t text;
begin
  foreach t in array array['question', 'question_version', 'exam', 'exam_section', 'exam_question', 'exam_variant'] loop
    execute format('alter table assessment.%I enable row level security', t);
    execute format('alter table assessment.%I force row level security', t);
    execute format('create policy tenant_isolation on assessment.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    if t = 'question_version' then
      execute format('grant select, insert on assessment.%I to taallam_app', t);
    else
      execute format('grant select, insert, update on assessment.%I to taallam_app', t);
    end if;
  end loop;
end $$;
