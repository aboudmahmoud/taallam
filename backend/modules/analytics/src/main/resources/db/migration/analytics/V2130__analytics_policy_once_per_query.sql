-- The same tenant isolation, evaluated once per statement instead of once per row. Dashboards read hundreds of
-- thousands of facts, and looking up the current tenant for each took most of the query's time (AT-9.3).
-- As a scalar subquery PostgreSQL computes it first (an InitPlan) and compares every row with the result.
do $$
declare t text;
begin
  for t in select tablename from pg_policies where schemaname = 'analytics' and policyname = 'tenant_isolation' loop
    execute format('alter policy tenant_isolation on analytics.%I using (tenant_id = (select platform.current_tenant())) with check (tenant_id = (select platform.current_tenant()))', t);
  end loop;
end $$;
