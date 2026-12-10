-- Add-on permissions (M34) for the system roles of tenants provisioned before Step 12 (docs/02-permission-matrix.md).
do $$ begin
  if not (select rolsuper or rolbypassrls from pg_roles where rolname = current_user) then
    raise exception 'The migration role must have BYPASSRLS: row-level security would hide every tenant from this data migration';
  end if;
end $$;

insert into identity.role_permission (role_id, permission)
select r.id, p.permission
from identity.role r
join (values
  ('branch-manager', 'addons:*'),
  ('supervisor', 'addons:events:view'),
  ('supervisor', 'addons:events:manage'),
  ('supervisor', 'addons:forms:*'),
  ('supervisor', 'addons:liveclass:*'),
  ('supervisor', 'addons:hr:view'),
  ('supervisor', 'addons:hr:request'),
  ('supervisor', 'addons:certificates:view'),
  ('supervisor', 'addons:library:view'),
  ('teacher', 'addons:events:view'),
  ('teacher', 'addons:forms:respond'),
  ('teacher', 'addons:forms:view'),
  ('teacher', 'addons:liveclass:*'),
  ('teacher', 'addons:hr:view'),
  ('teacher', 'addons:hr:request'),
  ('teacher', 'addons:library:view'),
  ('student', 'addons:transport:view'),
  ('student', 'addons:library:view'),
  ('student', 'addons:canteen:view'),
  ('student', 'addons:events:view'),
  ('student', 'addons:forms:view'),
  ('student', 'addons:forms:respond'),
  ('student', 'addons:liveclass:view'),
  ('student', 'addons:certificates:view'),
  ('parent', 'addons:transport:view'),
  ('parent', 'addons:library:view'),
  ('parent', 'addons:canteen:view'),
  ('parent', 'addons:canteen:configure'),
  ('parent', 'addons:events:view'),
  ('parent', 'addons:events:consent'),
  ('parent', 'addons:forms:view'),
  ('parent', 'addons:forms:respond'),
  ('parent', 'addons:liveclass:view'),
  ('parent', 'addons:certificates:view'),
  ('accountant', 'addons:inventory:*'),
  ('accountant', 'addons:pos:sell'),
  ('accountant', 'addons:canteen:view'),
  ('accountant', 'addons:canteen:sell'),
  ('accountant', 'addons:hr:view'),
  ('accountant', 'addons:hr:request'),
  ('registrar', 'addons:transport:view'),
  ('registrar', 'addons:library:view'),
  ('registrar', 'addons:inventory:view'),
  ('registrar', 'addons:canteen:view'),
  ('registrar', 'addons:events:view'),
  ('registrar', 'addons:certificates:view'),
  ('registrar', 'addons:certificates:issue'),
  ('registrar', 'addons:forms:view'),
  ('registrar', 'addons:forms:respond'),
  ('registrar', 'addons:hr:view'),
  ('registrar', 'addons:hr:request'),
  ('external-learner', 'addons:liveclass:view')
) as p(role_key, permission) on p.role_key = r.role_key
where r.system and r.deleted_at is null
on conflict do nothing;
