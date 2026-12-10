-- Money taken at the counter that is not against an invoice: shop sales and canteen wallet top-ups (M34).
create table finance.counter_sale (
  id uuid primary key, tenant_id uuid not null, branch_id uuid not null, shift_id uuid references finance.cashier_shift(id), cashier_id uuid not null,
  student_id uuid, method text not null check (method in ('CASH', 'CARD', 'TRANSFER', 'WALLET', 'CHEQUE')), amount_minor bigint not null check (amount_minor > 0),
  currency char(3) not null, reference text, description jsonb not null, source_key text not null, number text not null, at timestamptz not null,
  voided_at timestamptz, voided_by uuid, void_reason text,
  unique (tenant_id, source_key), unique (tenant_id, number),
  check (method <> 'CASH' or shift_id is not null)
);
create index counter_sale_shift_idx on finance.counter_sale (shift_id);
create index counter_sale_at_idx on finance.counter_sale (tenant_id, at);
do $$
declare t text;
begin
  foreach t in array array['counter_sale'] loop
    execute format('alter table finance.%I enable row level security', t);
    execute format('alter table finance.%I force row level security', t);
    execute format('create policy tenant_isolation on finance.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
    execute format('grant select, insert, update on finance.%I to taallam_app', t);
  end loop;
end $$;
