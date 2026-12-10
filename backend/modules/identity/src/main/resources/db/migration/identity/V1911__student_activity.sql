-- Days on which a student used the app (R27.1 engagement): one row per student and day, no times and no durations.
create table identity.student_activity (
  tenant_id  uuid not null,
  student_id uuid not null,
  on_date    date not null,
  primary key (tenant_id, student_id, on_date)
);
do $$
declare t text;
begin
  foreach t in array array['student_activity'] loop
    execute format('alter table identity.%I enable row level security', t);
    execute format('alter table identity.%I force row level security', t);
    execute format('create policy tenant_isolation on identity.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update, delete on identity.%I to taallam_app', t);
  end loop;
end $$;
