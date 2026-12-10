create schema if not exists finance;
grant usage on schema finance to taallam_app;

-- Amounts are bigint minor units with a currency (ADR-0010). Audit columns follow the other modules.

-- Per-tenant finance policy: late fees, grace and reminders (R19.6).
create table finance.setting (
  id uuid primary key, tenant_id uuid not null unique,
  late_fee_minor bigint not null default 0, late_fee_grace_days int not null default 7, reminder_days_before int not null default 3,
  receipt_footer text,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (late_fee_minor >= 0 and late_fee_grace_days >= 0 and reminder_days_before >= 0)
);

create table finance.fee_item (
  id uuid primary key, tenant_id uuid not null, code text not null, name jsonb not null, kind text not null,
  optional boolean not null default false, taxable boolean not null default false,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (kind in ('TUITION', 'REGISTRATION', 'BOOKS', 'UNIFORM', 'BUS', 'ACTIVITY', 'LATE_FEE', 'APPEAL', 'TUTORING', 'EVENT', 'OTHER'))
);
create unique index fee_item_code_uq on finance.fee_item (tenant_id, code) where deleted_at is null;

create table finance.fee_structure (
  id uuid primary key, tenant_id uuid not null, branch_id uuid not null, academic_year_id uuid not null, grade_node_id uuid not null,
  name jsonb not null, currency char(3) not null, status text not null, total_minor bigint not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (status in ('DRAFT', 'ACTIVE', 'ARCHIVED')), check (total_minor >= 0)
);
create index fee_structure_year_idx on finance.fee_structure (tenant_id, academic_year_id);

create table finance.fee_structure_line (
  id uuid primary key, tenant_id uuid not null, structure_id uuid not null references finance.fee_structure(id), fee_item_id uuid not null references finance.fee_item(id),
  amount_minor bigint not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (amount_minor >= 0), unique (structure_id, fee_item_id)
);

create table finance.installment_plan (
  id uuid primary key, tenant_id uuid not null, structure_id uuid not null references finance.fee_structure(id), name jsonb not null, is_default boolean not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);

create table finance.installment (
  id uuid primary key, tenant_id uuid not null, plan_id uuid not null references finance.installment_plan(id), ordinal int not null, due_on date not null,
  share_pct numeric(9,4) not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (share_pct > 0 and share_pct <= 100), unique (plan_id, ordinal)
);

create table finance.fee_assignment (
  id uuid primary key, tenant_id uuid not null, student_id uuid not null, structure_id uuid not null references finance.fee_structure(id),
  plan_id uuid not null references finance.installment_plan(id), optional_items jsonb not null default '[]', status text not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (status in ('ACTIVE', 'CANCELLED'))
);
create unique index fee_assignment_uq on finance.fee_assignment (student_id, structure_id) where deleted_at is null and status = 'ACTIVE';

create table finance.discount_rule (
  id uuid primary key, tenant_id uuid not null, kind text not null, name jsonb not null, value_type text not null, value numeric(14,4) not null,
  conditions jsonb not null default '{}', fee_item_ids jsonb not null default '[]', requires_approval boolean not null default true, currency char(3),
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (kind in ('SIBLING', 'STAFF_CHILD', 'MERIT', 'EARLY_PAYMENT', 'MANUAL')), check (value_type in ('PERCENT', 'FIXED')), check (value > 0),
  check (value_type <> 'PERCENT' or value <= 100), check (value_type <> 'FIXED' or currency is not null)
);

-- A discount for one student; amount is computed on request (percent of the targeted lines) and applied on approval.
create table finance.discount_grant (
  id uuid primary key, tenant_id uuid not null, student_id uuid not null, rule_id uuid not null references finance.discount_rule(id),
  amount_minor bigint not null, currency char(3) not null, justification text, status text not null,
  requested_by uuid, reviewed_by uuid, reviewed_at timestamptz, review_comment text, applied_minor bigint not null default 0,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (status in ('PENDING', 'APPROVED', 'REJECTED')), check (amount_minor >= 0)
);
create unique index discount_grant_open_uq on finance.discount_grant (student_id, rule_id) where deleted_at is null and status in ('PENDING', 'APPROVED');

-- Gap-free counters (invoice numbers per tenant and year, receipts per branch and year): a row lock serializes callers
-- and a rolled-back transaction gives its number back.
create table finance.number_sequence (
  tenant_id uuid not null, scope text not null, next_value bigint not null,
  primary key (tenant_id, scope)
);

create table finance.invoice (
  id uuid primary key, tenant_id uuid not null, student_id uuid not null, branch_id uuid not null, number text not null,
  assignment_id uuid references finance.fee_assignment(id), installment_id uuid references finance.installment(id),
  issued_on date not null, due_on date not null, total_minor bigint not null, discount_minor bigint not null default 0, paid_minor bigint not null default 0,
  currency char(3) not null, status text not null, source text not null, source_key text, overdue_notified_at timestamptz, reminded_at timestamptz,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (status in ('OPEN', 'PARTIAL', 'PAID', 'VOID', 'OVERDUE')), check (source in ('ASSIGNMENT', 'AD_HOC', 'LATE_FEE', 'APPEAL', 'TUTORING')),
  check (total_minor >= 0 and discount_minor >= 0 and paid_minor >= 0 and paid_minor + discount_minor <= total_minor)
);
create unique index invoice_number_uq on finance.invoice (tenant_id, number);
create unique index invoice_source_key_uq on finance.invoice (tenant_id, source_key) where source_key is not null;
create index invoice_student_idx on finance.invoice (tenant_id, student_id, due_on);
create index invoice_due_idx on finance.invoice (tenant_id, status, due_on);

create table finance.invoice_line (
  id uuid primary key, tenant_id uuid not null, invoice_id uuid not null references finance.invoice(id), fee_item_id uuid not null references finance.fee_item(id),
  description jsonb not null, amount_minor bigint not null, discount_minor bigint not null default 0,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (amount_minor >= 0 and discount_minor >= 0 and discount_minor <= amount_minor)
);
create index invoice_line_invoice_idx on finance.invoice_line (invoice_id);

create table finance.cashier_shift (
  id uuid primary key, tenant_id uuid not null, branch_id uuid not null, cashier_id uuid not null, opened_at timestamptz not null,
  opening_float_minor bigint not null, currency char(3) not null, closed_at timestamptz, counted_denominations jsonb,
  counted_minor bigint, expected_minor bigint, variance_minor bigint, note text, status text not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (status in ('OPEN', 'CLOSED')), check (opening_float_minor >= 0)
);
create unique index cashier_shift_open_uq on finance.cashier_shift (cashier_id, branch_id) where status = 'OPEN' and deleted_at is null;

create table finance.payment (
  id uuid primary key, tenant_id uuid not null, student_id uuid not null, payer_guardian_id uuid, branch_id uuid not null, shift_id uuid references finance.cashier_shift(id),
  cashier_id uuid, method text not null, amount_minor bigint not null, currency char(3) not null, reference text, gateway text, gateway_txn_id text,
  idempotency_key text, status text not null, posted_at timestamptz, collected_at timestamptz not null, refunded_minor bigint not null default 0,
  checkout_expires_at timestamptz, checkout_url text, invoice_ids jsonb not null default '[]',
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (method in ('CASH', 'TRANSFER', 'CARD', 'WALLET', 'ONLINE', 'CHEQUE', 'KIOSK')),
  check (status in ('PENDING', 'POSTED', 'REVERSED', 'PARTIALLY_REFUNDED', 'FAILED')),
  check (amount_minor > 0 and refunded_minor >= 0 and refunded_minor <= amount_minor)
);
create unique index payment_idempotency_uq on finance.payment (tenant_id, idempotency_key) where idempotency_key is not null;
create unique index payment_gateway_txn_uq on finance.payment (gateway, gateway_txn_id) where gateway_txn_id is not null;
create index payment_student_idx on finance.payment (tenant_id, student_id, posted_at);
create index payment_shift_idx on finance.payment (shift_id);
create index payment_posted_idx on finance.payment (tenant_id, posted_at);

create table finance.payment_allocation (
  id uuid primary key, tenant_id uuid not null, payment_id uuid not null references finance.payment(id), invoice_id uuid not null references finance.invoice(id),
  amount_minor bigint not null, reversed_minor bigint not null default 0,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (amount_minor > 0 and reversed_minor >= 0 and reversed_minor <= amount_minor)
);
create index payment_allocation_payment_idx on finance.payment_allocation (payment_id);
create index payment_allocation_invoice_idx on finance.payment_allocation (invoice_id);

-- Online receipts: gap-free per branch and year (seq). Offline receipts come from reserved blocks with their own prefix.
create table finance.receipt (
  id uuid primary key, tenant_id uuid not null, payment_id uuid not null unique references finance.payment(id), branch_id uuid not null,
  year int not null, seq bigint, number text not null, offline boolean not null default false,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);
create unique index receipt_number_uq on finance.receipt (tenant_id, number);
create unique index receipt_seq_uq on finance.receipt (tenant_id, branch_id, year, seq) where seq is not null;

create table finance.receipt_block (
  id uuid primary key, tenant_id uuid not null, shift_id uuid not null references finance.cashier_shift(id), branch_id uuid not null, device_id text not null,
  prefix text not null, from_no bigint not null, to_no bigint not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (to_no >= from_no)
);
create index receipt_block_shift_idx on finance.receipt_block (shift_id);

create table finance.payment_reversal (
  id uuid primary key, tenant_id uuid not null, payment_id uuid not null references finance.payment(id), kind text not null, amount_minor bigint not null,
  currency char(3) not null, reason text not null, status text not null, requested_by uuid not null, approved_by uuid, decided_at timestamptz,
  review_comment text, shift_id uuid,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (kind in ('VOID', 'REFUND')), check (status in ('REQUESTED', 'APPROVED', 'REJECTED', 'POSTED')), check (amount_minor > 0)
);
create unique index payment_reversal_open_uq on finance.payment_reversal (payment_id) where status = 'REQUESTED';

-- Append-only student ledger: invoices debit, payments and discounts credit, reversals debit back.
create table finance.ledger_entry (
  id uuid primary key, tenant_id uuid not null, student_id uuid not null, entry_date date not null, kind text not null, source_id uuid not null,
  description jsonb not null, debit_minor bigint not null default 0, credit_minor bigint not null default 0, currency char(3) not null,
  created_at timestamptz not null, created_by uuid,
  check (kind in ('INVOICE', 'PAYMENT', 'DISCOUNT', 'REVERSAL', 'LATE_FEE', 'ADJUSTMENT')),
  check (debit_minor >= 0 and credit_minor >= 0 and (debit_minor = 0) <> (credit_minor = 0))
);
create index ledger_student_idx on finance.ledger_entry (tenant_id, student_id, entry_date, created_at);

create table finance.exchange_rate (
  id uuid primary key, tenant_id uuid not null, base char(3) not null, quote char(3) not null, rate numeric(18,8) not null, valid_from date not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (rate > 0), unique (tenant_id, base, quote, valid_from)
);

create table finance.expense_category (
  id uuid primary key, tenant_id uuid not null, name jsonb not null,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz
);

create table finance.expense (
  id uuid primary key, tenant_id uuid not null, branch_id uuid not null, category_id uuid not null references finance.expense_category(id),
  amount_minor bigint not null, currency char(3) not null, spent_on date not null, description text, attachment_file_id uuid,
  status text not null, submitted_by uuid, approved_by uuid, decided_at timestamptz, payroll_run_id uuid,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (status in ('DRAFT', 'PENDING', 'APPROVED', 'REJECTED', 'POSTED')), check (amount_minor > 0)
);
create index expense_day_idx on finance.expense (tenant_id, spent_on);

create table finance.payroll_run (
  id uuid primary key, tenant_id uuid not null, branch_id uuid, period text not null, status text not null, total_minor bigint not null, currency char(3) not null,
  prepared_by uuid, approved_by uuid, posted_at timestamptz,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  check (status in ('DRAFT', 'APPROVED', 'POSTED')), check (period ~ '^[0-9]{4}-[0-9]{2}$')
);
create unique index payroll_run_period_uq on finance.payroll_run (tenant_id, period, coalesce(branch_id, '00000000-0000-0000-0000-000000000000'::uuid)) where deleted_at is null;

create table finance.payroll_line (
  id uuid primary key, tenant_id uuid not null, run_id uuid not null references finance.payroll_run(id), staff_id uuid not null,
  base_minor bigint not null, sessions int not null, sessions_minor bigint not null, tutoring_minor bigint not null default 0,
  deductions_minor bigint not null, net_minor bigint not null, absent_days int not null default 0,
  version bigint not null default 0, created_at timestamptz not null, created_by uuid, updated_at timestamptz not null, updated_by uuid, deleted_at timestamptz,
  unique (run_id, staff_id)
);

-- Routes a gateway notification (which carries only our merchant reference) to its tenant before RLS applies.
-- Holds no personal data, so it is not tenant-isolated; the application only inserts and looks up.
create table finance.gateway_checkout (
  merchant_ref text primary key, gateway text not null, tenant_id uuid not null, payment_id uuid not null, created_at timestamptz not null
);
grant select, insert on finance.gateway_checkout to taallam_app;

-- Gateway notifications already handled (webhook redelivery is acknowledged without posting twice).
create table finance.gateway_event (
  id uuid primary key, tenant_id uuid not null, gateway text not null, event_key text not null, payment_id uuid, received_at timestamptz not null,
  unique (gateway, event_key)
);

do $$
declare t text;
begin
  foreach t in array array['setting', 'fee_item', 'fee_structure', 'fee_structure_line', 'installment_plan', 'installment', 'fee_assignment',
                           'discount_rule', 'discount_grant', 'number_sequence', 'invoice', 'invoice_line', 'cashier_shift', 'payment',
                           'payment_allocation', 'receipt', 'receipt_block', 'payment_reversal', 'ledger_entry', 'exchange_rate',
                           'expense_category', 'expense', 'payroll_run', 'payroll_line', 'gateway_event'] loop
    execute format('alter table finance.%I enable row level security', t);
    execute format('alter table finance.%I force row level security', t);
    execute format('create policy tenant_isolation on finance.%I using (tenant_id = platform.current_tenant()) with check (tenant_id = platform.current_tenant())', t);
  end loop;
  foreach t in array array['setting', 'fee_item', 'fee_structure', 'fee_structure_line', 'installment_plan', 'installment', 'fee_assignment',
                           'discount_rule', 'discount_grant', 'number_sequence', 'invoice', 'invoice_line', 'cashier_shift', 'payment',
                           'payment_allocation', 'receipt', 'receipt_block', 'payment_reversal', 'exchange_rate',
                           'expense_category', 'expense', 'payroll_run', 'payroll_line', 'gateway_event'] loop
    execute format('grant select, insert, update on finance.%I to taallam_app', t);
  end loop;
end $$;
-- The ledger is append-only for the application.
grant select, insert on finance.ledger_entry to taallam_app;
