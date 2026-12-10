-- M23–M24 chat (ADR-0008, ADR-0019): conversations with a per-conversation sequence, messages with Arabic-normalized
-- search, the chat policy per tenant, blocks, reports, moderation exports and presence.
create schema if not exists communication;
grant usage on schema communication to taallam_app;

-- Folds what Arabic writers vary on so search and the profanity filter match: case, tashkeel and tatweel are dropped,
-- the alef forms become ا, alef maqsura ى becomes ي and taa marbuta ة becomes ه.
create or replace function communication.normalize(t text) returns text
language sql immutable parallel safe as $$
  select translate(regexp_replace(lower(coalesce(t, '')), '[ً-ٰٟـ]', '', 'g'), 'أإآٱىة', 'اااايه')
$$;
grant execute on function communication.normalize(text) to taallam_app;

create table communication.conversation (
  id              uuid primary key,
  tenant_id       uuid not null references tenancy.tenant(id),
  kind            text not null check (kind in ('DIRECT', 'GROUP', 'CLASS', 'SUBJECT', 'STAFF', 'PARENTS', 'ANNOUNCEMENT')),
  title           jsonb,
  context_ref     uuid,
  branch_id       uuid,
  read_only       boolean not null default false,
  supervised      boolean not null default false,
  direct_key      text,
  next_seq        bigint not null default 0,
  last_message_at timestamptz,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
-- One DIRECT conversation per pair of users, one CLASS/PARENTS/SUBJECT group per class or teaching assignment.
create unique index conversation_direct_uq on communication.conversation (tenant_id, direct_key) where direct_key is not null and deleted_at is null;
create unique index conversation_context_uq on communication.conversation (tenant_id, kind, context_ref)
  where context_ref is not null and kind in ('CLASS', 'SUBJECT', 'PARENTS') and deleted_at is null;

create table communication.participant (
  conversation_id uuid not null references communication.conversation(id),
  user_id         uuid not null,
  tenant_id       uuid not null references tenancy.tenant(id),
  role            text not null check (role in ('OWNER', 'ADMIN', 'MEMBER', 'OBSERVER')),
  last_read_seq   bigint not null default 0,
  muted_until     timestamptz,
  joined_at       timestamptz not null,
  left_at         timestamptz,
  primary key (conversation_id, user_id)
);
create index participant_user_idx on communication.participant (tenant_id, user_id) where left_at is null;

create table communication.message (
  id              uuid primary key,
  tenant_id       uuid not null references tenancy.tenant(id),
  conversation_id uuid not null references communication.conversation(id),
  seq             bigint not null,
  client_msg_id   text not null,
  sender_id       uuid not null,
  kind            text not null check (kind in ('TEXT', 'IMAGE', 'FILE', 'VOICE', 'SYSTEM')),
  body            text,
  attachments     jsonb not null default '[]',
  reply_to_id     uuid,
  mention_ids     uuid[] not null default '{}',
  pinned          boolean not null default false,
  flagged         boolean not null default false,
  sent_at         timestamptz not null,
  edited_at       timestamptz,
  deleted_at      timestamptz,
  search          tsvector generated always as (to_tsvector('simple', communication.normalize(body))) stored,
  unique (conversation_id, seq),
  unique (conversation_id, sender_id, client_msg_id)
);
create index message_search_idx on communication.message using gin (search);
create index message_sent_idx on communication.message (tenant_id, sent_at);

create table communication.block (
  tenant_id       uuid not null references tenancy.tenant(id),
  user_id         uuid not null,
  blocked_user_id uuid not null,
  created_at      timestamptz not null,
  primary key (tenant_id, user_id, blocked_user_id)
);

create table communication.message_report (
  id              uuid primary key,
  tenant_id       uuid not null references tenancy.tenant(id),
  message_id      uuid not null,
  conversation_id uuid not null,
  reporter_id     uuid,
  reason          text not null check (reason in ('HARASSMENT', 'INAPPROPRIATE', 'SPAM', 'SAFETY', 'OTHER', 'PROFANITY')),
  note            text,
  status          text not null default 'OPEN' check (status in ('OPEN', 'ACTIONED', 'DISMISSED')),
  created_at      timestamptz not null,
  resolved_by     uuid,
  resolved_at     timestamptz
);
create index message_report_status_idx on communication.message_report (tenant_id, status);

create table communication.policy (
  tenant_id  uuid primary key references tenancy.tenant(id),
  doc        jsonb not null,
  version    bigint not null default 0,
  updated_at timestamptz not null,
  updated_by uuid
);

create table communication.export (
  id           uuid primary key,
  tenant_id    uuid not null references tenancy.tenant(id),
  requested_by uuid not null,
  reason       text not null,
  criteria     jsonb not null,
  json_file_id uuid,
  pdf_file_id  uuid,
  status       text not null default 'RUNNING' check (status in ('RUNNING', 'DONE', 'FAILED')),
  created_at   timestamptz not null
);

-- One row per open WebSocket session; a user is online while any of their sessions was seen in the last minute.
create table communication.presence (
  session_id  text primary key,
  tenant_id   uuid not null references tenancy.tenant(id),
  user_id     uuid not null,
  instance_id text not null,
  last_seen   timestamptz not null
);
create index presence_user_idx on communication.presence (tenant_id, user_id);

do $$
declare t text;
begin
  foreach t in array array['conversation', 'participant', 'message', 'block', 'message_report', 'policy', 'export', 'presence'] loop
    execute format('alter table communication.%I enable row level security', t);
    execute format('alter table communication.%I force row level security', t);
    execute format('create policy tenant_isolation on communication.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    if t in ('message', 'block', 'presence') then
      -- messages: retention deletes; blocks: unblock; presence: disconnects.
      execute format('grant select, insert, update, delete on communication.%I to taallam_app', t);
    else
      execute format('grant select, insert, update on communication.%I to taallam_app', t);
    end if;
  end loop;
end $$;
