-- C6: each institution agrees to the data processing terms before any text goes to the AI provider. The log holds counts, never content.
create schema if not exists ai;
grant usage on schema ai to taallam_app;

create table ai.agreement (
  tenant_id uuid primary key, terms_version text not null, accepted_by uuid not null, accepted_at timestamptz not null, daily_limit int not null default 50 check (daily_limit between 1 and 1000)
);
create table ai.request_log (
  id uuid primary key, tenant_id uuid not null, purpose text not null, user_id uuid, model text, status text not null check (status in ('RUNNING', 'SUCCEEDED', 'REFUSED', 'FAILED')),
  input_tokens bigint not null default 0, output_tokens bigint not null default 0, at timestamptz not null
);
create index request_log_at_idx on ai.request_log (tenant_id, at);
do $$
declare t text;
begin
  foreach t in array array['agreement', 'request_log'] loop
    execute format('alter table ai.%I enable row level security', t);
    execute format('alter table ai.%I force row level security', t);
    execute format('create policy tenant_isolation on ai.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update, delete on ai.%I to taallam_app', t);
  end loop;
end $$;
