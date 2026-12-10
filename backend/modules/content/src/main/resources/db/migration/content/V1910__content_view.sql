-- The first time a student opened each published item (R27.1 engagement). Only students are recorded, and only once per item.
create table content.content_view (
  tenant_id       uuid not null,
  content_id      uuid not null references content.item(id),
  student_id      uuid not null,
  first_viewed_at timestamptz not null,
  primary key (tenant_id, content_id, student_id)
);
do $$
declare t text;
begin
  foreach t in array array['content_view'] loop
    execute format('alter table content.%I enable row level security', t);
    execute format('alter table content.%I force row level security', t);
    execute format('create policy tenant_isolation on content.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update, delete on content.%I to taallam_app', t);
  end loop;
end $$;
