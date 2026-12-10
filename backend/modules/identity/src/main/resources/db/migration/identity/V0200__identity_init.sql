create schema if not exists identity;
grant usage on schema identity to taallam_app;

create table identity.user_account (
  id            uuid primary key,
  tenant_id     uuid not null references tenancy.tenant(id),
  display_name  text not null,
  phone_e164    text,
  email         text,
  login_code    text,
  locale        text not null default 'ar',
  person_type   text,
  person_id     uuid,
  status        text not null,
  password_hash text,
  totp_secret   text,
  mfa_enabled   boolean not null default false,
  failed_logins int not null default 0,
  locked_until  timestamptz,
  last_login_at timestamptz,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create unique index user_phone_uq on identity.user_account (tenant_id, phone_e164) where deleted_at is null and phone_e164 is not null;
create unique index user_email_uq on identity.user_account (tenant_id, lower(email)) where deleted_at is null and email is not null;
create unique index user_code_uq on identity.user_account (tenant_id, login_code) where deleted_at is null and login_code is not null;
create index user_person_idx on identity.user_account (tenant_id, person_id);

create table identity.role (
  id           uuid primary key,
  tenant_id    uuid not null references tenancy.tenant(id),
  role_key     text not null,
  name         jsonb not null,
  system       boolean not null,
  requires_mfa boolean not null default false,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create unique index role_key_uq on identity.role (tenant_id, role_key) where deleted_at is null;

-- Child table of role; isolated through its parent (RLS on role) and its own tenant check via join policy.
create table identity.role_permission (
  role_id    uuid not null references identity.role(id) on delete cascade,
  permission text not null,
  primary key (role_id, permission)
);

create table identity.role_assignment (
  id         uuid primary key,
  tenant_id  uuid not null references tenancy.tenant(id),
  user_id    uuid not null references identity.user_account(id),
  role_id    uuid not null references identity.role(id),
  scope_type text not null,
  scope_id   uuid,
  valid_from date not null,
  valid_to   date,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create index role_assignment_user_idx on identity.role_assignment (tenant_id, user_id);

create table identity.user_session (
  id                   uuid primary key,
  tenant_id            uuid not null references tenancy.tenant(id),
  user_id              uuid not null references identity.user_account(id),
  device_id            text,
  device_name          text,
  ip                   text,
  active_assignment_id uuid,
  expires_at           timestamptz not null,
  revoked_at           timestamptz,
  last_seen_at         timestamptz not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create index user_session_user_idx on identity.user_session (tenant_id, user_id);

create table identity.refresh_token (
  id         uuid primary key,
  tenant_id  uuid not null references tenancy.tenant(id),
  session_id uuid not null references identity.user_session(id),
  family_id  uuid not null,
  token_hash text not null unique,
  expires_at timestamptz not null,
  used_at    timestamptz,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);

create table identity.otp_challenge (
  id          uuid primary key,
  tenant_id   uuid not null references tenancy.tenant(id),
  destination text not null,
  purpose     text not null,
  code_hash   text not null,
  expires_at  timestamptz not null,
  attempts    int not null default 0,
  consumed_at timestamptz,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create index otp_destination_idx on identity.otp_challenge (tenant_id, destination, created_at);

create table identity.consent (
  id                 uuid primary key,
  tenant_id          uuid not null references tenancy.tenant(id),
  subject_user_id    uuid not null references identity.user_account(id),
  granted_by_user_id uuid not null references identity.user_account(id),
  purpose            text not null,
  policy_version     text not null,
  granted_at         timestamptz not null,
  revoked_at         timestamptz,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);

do $$
declare t text;
begin
  foreach t in array array['user_account', 'role', 'role_assignment', 'user_session', 'refresh_token', 'otp_challenge', 'consent'] loop
    execute format('alter table identity.%I enable row level security', t);
    execute format('alter table identity.%I force row level security', t);
    execute format('create policy tenant_isolation on identity.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update on identity.%I to taallam_app', t);
  end loop;
end $$;

alter table identity.role_permission enable row level security;
alter table identity.role_permission force row level security;
create policy tenant_isolation on identity.role_permission
  using (exists (select 1 from identity.role r where r.id = role_id))
  with check (exists (select 1 from identity.role r where r.id = role_id));
grant select, insert, update, delete on identity.role_permission to taallam_app;
