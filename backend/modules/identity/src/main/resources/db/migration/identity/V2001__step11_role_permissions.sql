-- Nursery and university permissions for the system roles of tenants provisioned before Step 11 (docs/02-permission-matrix.md).
do $$ begin
  if not (select rolsuper or rolbypassrls from pg_roles where rolname = current_user) then
    raise exception 'The migration role must have BYPASSRLS: row-level security would hide every tenant from this data migration';
  end if;
end $$;

insert into identity.role_permission (role_id, permission)
select r.id, p.permission
from identity.role r
join (values ('teacher', 'university:course:view'), ('teacher', 'university:registration:view'), ('teacher', 'university:grade:enter'),
             ('registrar', 'university:course:view'), ('registrar', 'university:registration:*'),
             ('branch-manager', 'university:*'), ('supervisor', 'university:*')) as p(role_key, permission) on p.role_key = r.role_key
where r.system and r.deleted_at is null
on conflict do nothing;
