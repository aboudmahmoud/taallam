# ADR-0010 Money as integer minor units

- Status: Accepted · 2026-12-09
- Decision: `amount_minor bigint` + `currency char(3)` everywhere; `Money` value object in shared-kernel forbids mixed-currency arithmetic and uses largest-remainder allocation for installments and splits. Exchange rates `numeric(18,8)` in an `exchange_rate` table from day one; conversion results are rounded half-even to the target currency's minor unit. Clients receive `{amountMinor, currency}` and format locally.
