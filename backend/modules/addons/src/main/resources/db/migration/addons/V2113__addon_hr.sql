-- M34 HR: leave requests and the annual entitlement. Pay is in finance (payroll runs), which reads approved leave.
create schema if not exists addon_hr;
grant usage on schema addon_hr to taallam_app;

create table addon_hr.setting (tenant_id uuid primary key, annual_days int not null default 21 check (annual_days between 0 and 365));
create table addon_hr.leave_request (
  id uuid primary key, tenant_id uuid not null, staff_id uuid not null, branch_id uuid not null, kind text not null check (kind in ('ANNUAL', 'SICK', 'UNPAID', 'MATERNITY', 'OTHER')),
  from_on date not null, to_on date not null, working_days int not null, reason text, status text not null default 'PENDING' check (status in ('PENDING', 'APPROVED', 'REJECTED', 'CANCELLED')),
  created_at timestamptz not null, created_by uuid not null, decided_at timestamptz, decided_by uuid, comment text, check (to_on >= from_on)
);
create index leave_staff_idx on addon_hr.leave_request (tenant_id, staff_id, from_on);
do $$
declare t text;
begin
  foreach t in array array['setting', 'leave_request'] loop
    execute format('alter table addon_hr.%I enable row level security', t);
    execute format('alter table addon_hr.%I force row level security', t);
    execute format('create policy tenant_isolation on addon_hr.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update, delete on addon_hr.%I to taallam_app', t);
  end loop;
end $$;
