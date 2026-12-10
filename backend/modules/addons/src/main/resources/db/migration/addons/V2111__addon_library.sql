-- M34 library: catalogue, copies, loans and overdue fines.
create schema if not exists addon_library;
grant usage on schema addon_library to taallam_app;

create table addon_library.setting (
  tenant_id uuid primary key, fine_per_day_minor bigint not null default 0 check (fine_per_day_minor >= 0), max_loans int not null default 3 check (max_loans between 1 and 50)
);
create table addon_library.item (
  id uuid primary key, tenant_id uuid not null, title text not null, authors jsonb not null default '[]', isbn text, language text check (language in ('ar', 'en')),
  search_text text not null, created_at timestamptz not null, created_by uuid, deleted_at timestamptz
);
create index item_title_idx on addon_library.item (tenant_id, id);
create table addon_library.copy (
  id uuid primary key, tenant_id uuid not null, item_id uuid not null references addon_library.item(id), barcode text not null,
  status text not null default 'AVAILABLE' check (status in ('AVAILABLE', 'ON_LOAN', 'LOST', 'DAMAGED')), unique (tenant_id, barcode)
);
create index copy_item_idx on addon_library.copy (item_id);
create table addon_library.loan (
  id uuid primary key, tenant_id uuid not null, copy_id uuid not null references addon_library.copy(id), borrower_id uuid not null, borrower_type text not null check (borrower_type in ('STUDENT', 'STAFF')),
  loaned_on date not null, due_on date not null, returned_on date, fine_minor bigint not null default 0, invoice_id uuid, created_by uuid not null, check (due_on >= loaned_on)
);
create unique index loan_open_idx on addon_library.loan (copy_id) where returned_on is null;
create index loan_borrower_idx on addon_library.loan (tenant_id, borrower_id);
do $$
declare t text;
begin
  foreach t in array array['setting', 'item', 'copy', 'loan'] loop
    execute format('alter table addon_library.%I enable row level security', t);
    execute format('alter table addon_library.%I force row level security', t);
    execute format('create policy tenant_isolation on addon_library.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update, delete on addon_library.%I to taallam_app', t);
  end loop;
end $$;
