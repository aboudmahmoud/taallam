-- M34 certificates: templates, and issued certificates anyone can verify by code.
create schema if not exists addon_certificates;
grant usage on schema addon_certificates to taallam_app;

create table addon_certificates.template (
  id uuid primary key, tenant_id uuid not null, title jsonb not null, body text not null, locale text not null check (locale in ('ar', 'en')), signatory text, created_at timestamptz not null, created_by uuid not null, deleted_at timestamptz
);
create table addon_certificates.certificate (
  id uuid primary key, tenant_id uuid not null, code text not null, template_id uuid not null references addon_certificates.template(id), holder_id uuid not null, holder_type text not null check (holder_type in ('STUDENT', 'STAFF')),
  holder_name text not null, title text not null, issued_on date not null, file_id uuid, issued_by uuid not null, revoked_at timestamptz, unique (tenant_id, code)
);
create index certificate_holder_idx on addon_certificates.certificate (tenant_id, holder_id);
create index certificate_file_idx on addon_certificates.certificate (tenant_id, file_id);
do $$
declare t text;
begin
  foreach t in array array['template', 'certificate'] loop
    execute format('alter table addon_certificates.%I enable row level security', t);
    execute format('alter table addon_certificates.%I force row level security', t);
    execute format('create policy tenant_isolation on addon_certificates.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update, delete on addon_certificates.%I to taallam_app', t);
  end loop;
end $$;
