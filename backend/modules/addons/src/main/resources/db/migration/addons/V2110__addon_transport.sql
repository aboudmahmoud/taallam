-- M34 transport: routes, stops, riders, trips and live positions.
create schema if not exists addon_transport;
grant usage on schema addon_transport to taallam_app;

create table addon_transport.route (
  id uuid primary key, tenant_id uuid not null, branch_id uuid not null, name jsonb not null, vehicle_plate text, driver_staff_id uuid, supervisor_staff_id uuid,
  capacity int check (capacity > 0), created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, deleted_at timestamptz
);
create table addon_transport.stop (
  id uuid primary key, tenant_id uuid not null, route_id uuid not null references addon_transport.route(id), name text not null,
  lat double precision not null check (lat between -90 and 90), lng double precision not null check (lng between -180 and 180), ordinal int not null
);
create index stop_route_idx on addon_transport.stop (route_id, ordinal);
-- A student rides one bus.
create table addon_transport.rider (
  tenant_id uuid not null, student_id uuid not null, route_id uuid not null references addon_transport.route(id), stop_id uuid not null references addon_transport.stop(id) on delete cascade,
  primary key (tenant_id, student_id)
);
create index rider_route_idx on addon_transport.rider (route_id);
create table addon_transport.trip (
  id uuid primary key, tenant_id uuid not null, route_id uuid not null references addon_transport.route(id), direction text not null check (direction in ('TO_SCHOOL', 'FROM_SCHOOL')),
  started_at timestamptz not null, started_by uuid not null, ended_at timestamptz
);
create unique index trip_active_idx on addon_transport.trip (route_id) where ended_at is null;
create table addon_transport.position (
  tenant_id uuid not null, trip_id uuid not null references addon_transport.trip(id) on delete cascade, at timestamptz not null,
  lat double precision not null, lng double precision not null, speed_kmh real, heading real, primary key (trip_id, at)
);
create table addon_transport.stop_visit (
  tenant_id uuid not null, trip_id uuid not null references addon_transport.trip(id) on delete cascade, stop_id uuid not null references addon_transport.stop(id) on delete cascade,
  at timestamptz not null, primary key (trip_id, stop_id)
);
do $$
declare t text;
begin
  foreach t in array array['route', 'stop', 'rider', 'trip', 'position', 'stop_visit'] loop
    execute format('alter table addon_transport.%I enable row level security', t);
    execute format('alter table addon_transport.%I force row level security', t);
    execute format('create policy tenant_isolation on addon_transport.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update, delete on addon_transport.%I to taallam_app', t);
  end loop;
end $$;
