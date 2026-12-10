create schema if not exists notification;
grant usage on schema notification to taallam_app;

-- Tenant overrides of the built-in templates (R25.2). Built-in defaults ship with the application.
create table notification.template (
  id uuid primary key, tenant_id uuid not null, event_key text not null, channel text not null, locale text not null,
  subject text, body text not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid,
  check (channel in ('PUSH', 'IN_APP', 'EMAIL', 'SMS', 'WHATSAPP')),
  unique (tenant_id, event_key, channel, locale)
);

-- The in-app inbox; dedup_key makes a repeated trigger (event redelivery) create nothing new.
create table notification.notification (
  id uuid primary key, tenant_id uuid not null, user_id uuid not null, event_key text not null, category text not null,
  title text not null, body text not null, deep_link text, priority text not null, payload jsonb not null default '{}',
  dedup_key text not null, read_at timestamptz, created_at timestamptz not null,
  unique (tenant_id, user_id, dedup_key)
);
create index notification_user_idx on notification.notification (tenant_id, user_id, created_at desc, id desc);

-- One row per outgoing push/SMS. The destination is resolved when sending (device token or the user's current phone).
create table notification.delivery (
  id uuid primary key, tenant_id uuid not null, notification_id uuid not null references notification.notification(id),
  channel text not null, device_id uuid, content text, status text not null, attempts int not null default 0, not_before timestamptz not null,
  provider text, provider_msg_id text, error text, created_at timestamptz not null, updated_at timestamptz not null,
  check (status in ('QUEUED', 'SENDING', 'SENT', 'FAILED', 'SUPPRESSED'))
);
create index delivery_due_idx on notification.delivery (tenant_id, not_before) where status in ('QUEUED', 'SENDING');
create index delivery_notification_idx on notification.delivery (notification_id);

create table notification.preference (
  tenant_id uuid not null, user_id uuid not null, quiet_from time, quiet_to time, categories jsonb not null default '{}',
  updated_at timestamptz not null, primary key (tenant_id, user_id)
);

create table notification.device (
  id uuid primary key, tenant_id uuid not null, user_id uuid not null, device_key text not null, platform text not null,
  push_token text not null, app_version text, locale text, last_seen_at timestamptz not null,
  unique (tenant_id, user_id, device_key)
);
create index device_token_idx on notification.device (tenant_id, push_token);

do $$
declare t text;
begin
  foreach t in array array['template', 'notification', 'delivery', 'preference', 'device'] loop
    execute format('alter table notification.%I enable row level security', t);
    execute format('alter table notification.%I force row level security', t);
    execute format('create policy tenant_isolation on notification.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update, delete on notification.%I to taallam_app', t);
  end loop;
end $$;
