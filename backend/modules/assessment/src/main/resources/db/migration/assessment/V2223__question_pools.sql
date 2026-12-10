-- M14 question pools (R14.4): named sets of bank questions of one subject that an exam blueprint can draw from.
create table assessment.question_pool (
  id uuid primary key, tenant_id uuid not null, subject_id uuid not null, name jsonb not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create index question_pool_subject_idx on assessment.question_pool (tenant_id, subject_id) where deleted_at is null;

create table assessment.question_pool_item (
  tenant_id uuid not null, pool_id uuid not null references assessment.question_pool(id), question_id uuid not null references assessment.question(id),
  ordinal int not null,
  primary key (pool_id, question_id)
);
create index question_pool_item_question_idx on assessment.question_pool_item (question_id);

do $$
declare t text;
begin
  foreach t in array array['question_pool', 'question_pool_item'] loop
    execute format('alter table assessment.%I enable row level security', t);
    execute format('alter table assessment.%I force row level security', t);
    execute format('create policy tenant_isolation on assessment.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update on assessment.%I to taallam_app', t);
  end loop;
end $$;
grant delete on assessment.question_pool_item to taallam_app;

-- Global search over the bank: the same normalization as names.
create index question_search_idx on assessment.question using gin (platform.search_vector(search_text)) where deleted_at is null;
