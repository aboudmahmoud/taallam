-- M34 live classes: meetings created with a provider for a timetable lesson or a tutoring session.
create schema if not exists addon_liveclass;
grant usage on schema addon_liveclass to taallam_app;

create table addon_liveclass.live_class (
  id uuid primary key, tenant_id uuid not null, provider text not null check (provider in ('ZOOM', 'GOOGLE_MEET', 'JITSI', 'TEAMS')), provider_ref text, title jsonb not null,
  timetable_entry_id uuid, tutoring_session_id uuid, branch_id uuid not null, teacher_id uuid not null, class_section_id uuid, elective_group_id uuid,
  starts_at timestamptz not null, duration_minutes int not null check (duration_minutes between 5 and 600), join_url text not null, host_url text not null,
  created_at timestamptz not null, created_by uuid not null, cancelled_at timestamptz,
  check ((timetable_entry_id is null) <> (tutoring_session_id is null))
);
create unique index live_class_lesson_idx on addon_liveclass.live_class (tenant_id, timetable_entry_id, starts_at) where cancelled_at is null and timetable_entry_id is not null;
create unique index live_class_session_idx on addon_liveclass.live_class (tenant_id, tutoring_session_id) where cancelled_at is null and tutoring_session_id is not null;
create index live_class_starts_idx on addon_liveclass.live_class (tenant_id, starts_at);
do $$
declare t text;
begin
  foreach t in array array['live_class'] loop
    execute format('alter table addon_liveclass.%I enable row level security', t);
    execute format('alter table addon_liveclass.%I force row level security', t);
    execute format('create policy tenant_isolation on addon_liveclass.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update, delete on addon_liveclass.%I to taallam_app', t);
  end loop;
end $$;
