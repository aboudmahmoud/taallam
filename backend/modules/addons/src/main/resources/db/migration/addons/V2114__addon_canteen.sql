-- M34 canteen: a prepaid wallet per student. The balance is the sum of its entries; a purchase never takes it below zero.
create schema if not exists addon_canteen;
grant usage on schema addon_canteen to taallam_app;

create table addon_canteen.wallet (
  tenant_id uuid not null, student_id uuid not null, balance_minor bigint not null default 0, currency char(3) not null, daily_limit_minor bigint check (daily_limit_minor >= 0),
  blocked_product_ids jsonb not null default '[]', primary key (tenant_id, student_id)
);
create table addon_canteen.entry (
  id uuid primary key, tenant_id uuid not null, student_id uuid not null, kind text not null check (kind in ('TOP_UP', 'PURCHASE', 'REVERSAL')), amount_minor bigint not null check (amount_minor <> 0),
  sale_id uuid, top_up_id uuid, items jsonb not null default '[]', at timestamptz not null, by_user uuid
);
create index entry_student_idx on addon_canteen.entry (tenant_id, student_id, at);
-- A family's top-up is an invoice; the wallet is credited once it is paid.
create table addon_canteen.top_up (
  id uuid primary key, tenant_id uuid not null, student_id uuid not null, amount_minor bigint not null check (amount_minor > 0), invoice_id uuid, counter_sale_id uuid,
  status text not null check (status in ('PENDING', 'CREDITED', 'CANCELLED', 'REVERSED')), created_at timestamptz not null, created_by uuid not null
);
create unique index top_up_invoice_idx on addon_canteen.top_up (tenant_id, invoice_id) where invoice_id is not null;
do $$
declare t text;
begin
  foreach t in array array['wallet', 'entry', 'top_up'] loop
    execute format('alter table addon_canteen.%I enable row level security', t);
    execute format('alter table addon_canteen.%I force row level security', t);
    execute format('create policy tenant_isolation on addon_canteen.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update, delete on addon_canteen.%I to taallam_app', t);
  end loop;
end $$;
