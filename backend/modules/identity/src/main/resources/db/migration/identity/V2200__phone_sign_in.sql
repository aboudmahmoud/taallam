-- Sign-in by phone without naming the institution (ADR-0025): the student and parent apps.

-- Which institutions know a phone. Readable inside the institution, or for exactly the one number the request has just named.
create table identity.phone_directory (
  phone_hash text not null,
  tenant_id  uuid not null references tenancy.tenant(id),
  user_id    uuid not null references identity.user_account(id),
  primary key (phone_hash, tenant_id, user_id)
);
create index phone_directory_user_idx on identity.phone_directory (tenant_id, user_id);

create or replace function identity.phone_hash(phone text) returns text
  language sql immutable as $$ select encode(sha256(convert_to(phone, 'UTF8')), 'hex') $$;
grant execute on function identity.phone_hash(text) to taallam_app;

-- The owner may read every account only while the directory is first filled.
alter table identity.user_account no force row level security;
insert into identity.phone_directory (phone_hash, tenant_id, user_id)
  select identity.phone_hash(phone_e164), tenant_id, id from identity.user_account where deleted_at is null and phone_e164 is not null;
alter table identity.user_account force row level security;

create or replace function identity.keep_phone_directory() returns trigger language plpgsql as $$
begin
  if tg_op = 'UPDATE' and new.phone_e164 is not distinct from old.phone_e164 and new.deleted_at is not distinct from old.deleted_at then
    return null;
  end if;
  delete from identity.phone_directory where tenant_id = new.tenant_id and user_id = new.id;
  if new.deleted_at is null and new.phone_e164 is not null then
    insert into identity.phone_directory (phone_hash, tenant_id, user_id) values (identity.phone_hash(new.phone_e164), new.tenant_id, new.id);
  end if;
  return null;
end $$;
create trigger keep_phone_directory after insert or update on identity.user_account for each row execute function identity.keep_phone_directory();

alter table identity.phone_directory enable row level security;
alter table identity.phone_directory force row level security;
create policy tenant_isolation on identity.phone_directory using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant());
create policy own_phone on identity.phone_directory for select using (phone_hash = nullif(current_setting('app.phone_lookup', true), ''));
grant select, insert, delete on identity.phone_directory to taallam_app;

-- Codes sent before the institution is known, so there is no tenant to keep them in: a number, and the hash of its code.
create table identity.phone_challenge (
  id          uuid primary key,
  phone_e164  text not null,
  code_hash   text not null,
  created_at  timestamptz not null,
  expires_at  timestamptz not null,
  attempts    int not null default 0,
  consumed_at timestamptz
);
create index phone_challenge_phone_idx on identity.phone_challenge (phone_e164, created_at);
grant select, insert, update, delete on identity.phone_challenge to taallam_app;
