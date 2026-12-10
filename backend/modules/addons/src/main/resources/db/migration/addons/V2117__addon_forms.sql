-- M34 forms and surveys. For an anonymous form, who answered and what was answered are never linked: participation holds a keyed
-- hash without a time, and the response row has no person.
create schema if not exists addon_forms;
grant usage on schema addon_forms to taallam_app;

create table addon_forms.form (
  id uuid primary key, tenant_id uuid not null, kind text not null check (kind in ('FORM', 'SURVEY', 'TEACHER_FEEDBACK', 'OBSERVATION')), title jsonb not null, anonymous boolean not null,
  audience jsonb not null default '[]', opens_at timestamptz, closes_at timestamptz, fields jsonb not null, created_at timestamptz not null, created_by uuid not null, deleted_at timestamptz
);
create table addon_forms.participation (tenant_id uuid not null, form_id uuid not null references addon_forms.form(id), person_hash text not null, primary key (form_id, person_hash));
create table addon_forms.response (
  id uuid primary key, tenant_id uuid not null, form_id uuid not null references addon_forms.form(id), user_id uuid, answers jsonb not null, submitted_at timestamptz
);
create index response_form_idx on addon_forms.response (form_id);
do $$
declare t text;
begin
  foreach t in array array['form', 'participation', 'response'] loop
    execute format('alter table addon_forms.%I enable row level security', t);
    execute format('alter table addon_forms.%I force row level security', t);
    execute format('create policy tenant_isolation on addon_forms.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update, delete on addon_forms.%I to taallam_app', t);
  end loop;
end $$;
