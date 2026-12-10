-- M10 student support (R10.2–R10.4): tickets with SLA, per-lesson Q&A threads, individual improvement plans.
create schema if not exists support;
grant usage on schema support to taallam_app;

-- Ticket numbers per tenant and year: T-2026-000123.
create table support.ticket_counter (
  tenant_id uuid not null,
  year      int  not null,
  next_no   int  not null default 0,
  primary key (tenant_id, year)
);

create table support.ticket (
  id                uuid primary key,
  tenant_id         uuid not null,
  branch_id         uuid not null,
  number            text not null,
  raised_by         uuid not null,
  student_id        uuid,
  kind              text not null check (kind in ('COMPLAINT', 'SUGGESTION', 'REQUEST')),
  category          text not null,
  subject           text not null,
  body              text not null,
  status            text not null default 'OPEN' check (status in ('OPEN', 'IN_PROGRESS', 'WAITING', 'RESOLVED', 'CLOSED')),
  priority          text not null default 'NORMAL' check (priority in ('LOW', 'NORMAL', 'HIGH', 'URGENT')),
  assignee_id       uuid,
  sla_due_at        timestamptz not null,
  sla_notified_at   timestamptz,
  first_response_at timestamptz,
  resolved_at       timestamptz,
  satisfaction      int check (satisfaction between 1 and 5),
  version           bigint not null default 0,
  created_at        timestamptz not null,
  updated_at        timestamptz not null,
  unique (tenant_id, number)
);
create index ticket_branch_idx on support.ticket (tenant_id, branch_id, status, created_at desc);
create index ticket_raiser_idx on support.ticket (tenant_id, raised_by, created_at desc);
create index ticket_assignee_idx on support.ticket (tenant_id, assignee_id) where assignee_id is not null;
create index ticket_sla_idx on support.ticket (sla_due_at) where status in ('OPEN', 'IN_PROGRESS') and sla_notified_at is null;

create table support.ticket_comment (
  id         uuid primary key,
  tenant_id  uuid not null,
  ticket_id  uuid not null references support.ticket (id),
  author_id  uuid not null,
  body       text not null,
  internal   boolean not null default false,
  created_at timestamptz not null
);
create index ticket_comment_idx on support.ticket_comment (ticket_id, created_at);

create table support.lesson_question (
  id               uuid primary key,
  tenant_id        uuid not null,
  lesson_id        uuid not null,
  subject_id       uuid not null,
  class_section_id uuid not null,
  student_id       uuid not null,
  asked_by         uuid not null,
  body             text not null,
  status           text not null default 'OPEN' check (status in ('OPEN', 'ANSWERED', 'CLOSED')),
  created_at       timestamptz not null,
  updated_at       timestamptz not null
);
create index lesson_question_idx on support.lesson_question (tenant_id, lesson_id, class_section_id, created_at);

create table support.lesson_answer (
  id          uuid primary key,
  tenant_id   uuid not null,
  question_id uuid not null references support.lesson_question (id),
  author_id   uuid not null,
  body        text not null,
  created_at  timestamptz not null
);
create index lesson_answer_idx on support.lesson_answer (question_id, created_at);

-- Goals and their follow-ups live in the plan document; they are edited and reviewed together (R10.4).
create table support.improvement_plan (
  id             uuid primary key,
  tenant_id      uuid not null,
  branch_id      uuid not null,
  student_id     uuid not null,
  owner_id       uuid not null,
  status         text not null default 'ACTIVE' check (status in ('ACTIVE', 'COMPLETED', 'CANCELLED')),
  starts_on      date not null,
  reviews_on     date not null,
  parent_visible boolean not null default false,
  goals          jsonb not null default '[]',
  review_notified_on date,
  version        bigint not null default 0,
  created_at     timestamptz not null,
  created_by     uuid not null,
  updated_at     timestamptz not null,
  updated_by     uuid not null,
  check (reviews_on >= starts_on)
);
create index improvement_plan_student_idx on support.improvement_plan (tenant_id, student_id);

do $$
declare t text;
begin
  foreach t in array array['ticket_counter', 'ticket', 'ticket_comment', 'lesson_question', 'lesson_answer', 'improvement_plan'] loop
    execute format('alter table support.%I enable row level security', t);
    execute format('alter table support.%I force row level security', t);
    execute format('create policy tenant_isolation on support.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update on support.%I to taallam_app', t);
  end loop;
end $$;
