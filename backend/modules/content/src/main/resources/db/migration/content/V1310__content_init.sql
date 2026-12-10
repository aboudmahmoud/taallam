create schema if not exists content;
grant usage on schema content to taallam_app;

-- M6 library. The item row is the teacher's draft; publishing snapshots it into an immutable item_version.
create table content.item (
  id uuid primary key, tenant_id uuid not null, owner_teacher_id uuid not null, branch_id uuid not null,
  subject_id uuid not null, unit_id uuid, lesson_id uuid, kind text not null, title jsonb not null, body jsonb,
  file_ids jsonb not null default '[]', video_url text, published_version int, draft_changed boolean not null default true, copied_from uuid,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create index item_owner_idx on content.item (tenant_id, owner_teacher_id);
create index item_subject_idx on content.item (tenant_id, subject_id, lesson_id);

-- Immutable: the application role may insert and read versions, never change them.
create table content.item_version (
  id uuid primary key, tenant_id uuid not null, item_id uuid not null references content.item(id), number int not null,
  kind text not null, title jsonb not null, body jsonb, file_ids jsonb not null default '[]', video_url text,
  published_at timestamptz not null, published_by uuid,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  unique (item_id, number)
);

create table content.publication (
  id uuid primary key, tenant_id uuid not null, item_id uuid not null references content.item(id), class_section_id uuid not null, visible_from timestamptz not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create unique index publication_unique on content.publication (item_id, class_section_id) where deleted_at is null;
create index publication_class_idx on content.publication (tenant_id, class_section_id) where deleted_at is null;

create table content.share (
  id uuid primary key, tenant_id uuid not null, item_id uuid not null references content.item(id), teacher_id uuid not null, mode text not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create unique index share_unique on content.share (item_id, teacher_id) where deleted_at is null;
create index share_teacher_idx on content.share (tenant_id, teacher_id) where deleted_at is null;

-- M7 homework. Targets: the assignment's whole roster, or the listed students.
create table content.homework (
  id uuid primary key, tenant_id uuid not null, teaching_assignment_id uuid not null, teacher_id uuid not null, subject_id uuid not null,
  class_section_id uuid, elective_group_id uuid, branch_id uuid not null, title jsonb not null, body jsonb, file_ids jsonb not null default '[]',
  due_at timestamptz not null, max_marks numeric(7,2) not null check (max_marks > 0), late_policy text not null,
  late_penalty_pct_per_day numeric(5,2) not null default 0 check (late_penalty_pct_per_day between 0 and 100),
  allow_resubmit boolean not null default false, target_student_ids jsonb,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create index homework_assignment_idx on content.homework (tenant_id, teaching_assignment_id);
create index homework_class_idx on content.homework (tenant_id, class_section_id, due_at);

create table content.submission (
  id uuid primary key, tenant_id uuid not null, homework_id uuid not null references content.homework(id), student_id uuid not null,
  text text, file_ids jsonb not null default '[]', submitted_at timestamptz not null, submitted_by uuid, late boolean not null, attempt int not null default 1,
  raw_marks numeric(7,2), marks numeric(7,2), penalty_applied numeric(7,2), feedback jsonb, status text not null, graded_at timestamptz, graded_by uuid,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create unique index submission_unique on content.submission (homework_id, student_id) where deleted_at is null;

do $$
declare t text;
begin
  foreach t in array array['item', 'item_version', 'publication', 'share', 'homework', 'submission'] loop
    execute format('alter table content.%I enable row level security', t);
    execute format('alter table content.%I force row level security', t);
    execute format('create policy tenant_isolation on content.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    if t = 'item_version' then
      execute format('grant select, insert on content.%I to taallam_app', t);
    else
      execute format('grant select, insert, update on content.%I to taallam_app', t);
    end if;
  end loop;
end $$;
