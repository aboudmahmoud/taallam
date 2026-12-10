-- Engagement from reading and app use (R27.1): what was published to a class, which students opened it, and the days they used the app.
create table analytics.content_fact (
  tenant_id        uuid not null,
  content_id       uuid not null,
  class_section_id uuid not null,
  published_on     date not null,
  primary key (tenant_id, content_id, class_section_id)
);
create index content_fact_class_idx on analytics.content_fact (tenant_id, class_section_id, published_on);

create table analytics.content_view_fact (
  tenant_id  uuid not null,
  content_id uuid not null,
  student_id uuid not null,
  viewed_on  date not null,
  primary key (tenant_id, content_id, student_id)
);

create table analytics.app_usage_fact (
  tenant_id  uuid not null,
  student_id uuid not null,
  on_date    date not null,
  primary key (tenant_id, student_id, on_date)
);
create index app_usage_fact_day_idx on analytics.app_usage_fact (tenant_id, on_date);
create index content_view_fact_day_idx on analytics.content_view_fact (tenant_id, viewed_on);

do $$
declare t text;
begin
  foreach t in array array['content_fact', 'content_view_fact', 'app_usage_fact'] loop
    execute format('alter table analytics.%I enable row level security', t);
    execute format('alter table analytics.%I force row level security', t);
    execute format('create policy tenant_isolation on analytics.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update, delete on analytics.%I to taallam_app', t);
  end loop;
end $$;
