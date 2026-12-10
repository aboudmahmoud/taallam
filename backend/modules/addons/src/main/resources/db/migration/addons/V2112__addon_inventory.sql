-- M34 inventory and point of sale. Stock changes only through movements; it never goes below zero.
create schema if not exists addon_inventory;
grant usage on schema addon_inventory to taallam_app;

create table addon_inventory.product (
  id uuid primary key, tenant_id uuid not null, sku text not null, barcode text, name jsonb not null, category text not null check (category in ('BOOK', 'UNIFORM', 'STATIONERY', 'FOOD', 'OTHER')),
  price_minor bigint not null check (price_minor >= 0), currency char(3) not null, stock int not null default 0 check (stock >= 0), reorder_level int not null default 0,
  allergens jsonb not null default '[]', created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, deleted_at timestamptz
);
create unique index product_sku_idx on addon_inventory.product (tenant_id, sku) where deleted_at is null;
create unique index product_barcode_idx on addon_inventory.product (tenant_id, barcode) where deleted_at is null and barcode is not null;
create table addon_inventory.stock_movement (
  id uuid primary key, tenant_id uuid not null, product_id uuid not null references addon_inventory.product(id),
  kind text not null check (kind in ('RECEIPT', 'ADJUSTMENT', 'RETURN', 'SALE', 'VOID')), quantity int not null check (quantity <> 0), note text, sale_id uuid, at timestamptz not null, by_user uuid not null
);
create index stock_movement_product_idx on addon_inventory.stock_movement (product_id, at);
create table addon_inventory.sale (
  id uuid primary key, tenant_id uuid not null, branch_id uuid not null, student_id uuid, channel text not null check (channel in ('SHOP', 'CANTEEN')), method text not null,
  total_minor bigint not null, currency char(3) not null, counter_sale_id uuid, invoice_id uuid, receipt_number text, idempotency_key text not null, at timestamptz not null, by_user uuid not null,
  voided_at timestamptz, unique (tenant_id, idempotency_key)
);
create index sale_at_idx on addon_inventory.sale (tenant_id, at);
create table addon_inventory.sale_line (
  id uuid primary key, tenant_id uuid not null, sale_id uuid not null references addon_inventory.sale(id), product_id uuid not null references addon_inventory.product(id),
  quantity int not null check (quantity > 0), unit_minor bigint not null
);
create index sale_line_sale_idx on addon_inventory.sale_line (sale_id);
do $$
declare t text;
begin
  foreach t in array array['product', 'stock_movement', 'sale', 'sale_line'] loop
    execute format('alter table addon_inventory.%I enable row level security', t);
    execute format('alter table addon_inventory.%I force row level security', t);
    execute format('create policy tenant_isolation on addon_inventory.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update, delete on addon_inventory.%I to taallam_app', t);
  end loop;
end $$;
