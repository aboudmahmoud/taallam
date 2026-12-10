-- Teachers work the tickets assigned to them (permission matrix M10 Tickets: VU(assigned)@As). The service limits
-- updates to the assignee; this grants the permission to the system teacher role of tenants provisioned earlier.
insert into identity.role_permission (role_id, permission)
select id, 'support:ticket:update' from identity.role where role_key = 'teacher' and system and deleted_at is null
on conflict do nothing;
