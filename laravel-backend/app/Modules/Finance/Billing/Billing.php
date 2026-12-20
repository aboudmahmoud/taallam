<?php

declare(strict_types=1);

namespace App\Modules\Finance\Billing;

use App\Modules\Finance\Api\ChargeRequest;
use App\Modules\Finance\Events\InvoicePaid;
use App\Modules\Finance\Models\DiscountGrant;
use App\Modules\Finance\Models\DiscountRule;
use App\Modules\Finance\Models\FeeItem;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\InvoiceLine;
use App\Modules\Finance\Support\FinanceAccess;
use App\Modules\Finance\Support\FinanceCalendar;
use App\Modules\Finance\Support\Ledger;
use App\Modules\Finance\Support\NumberSequences;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Money\CurrencyCode;
use App\Platform\Money\Money;
use App\Platform\Outbox\OutboxWriter;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Invoices, discounts and the student ledger (Kotlin `Billing`, M19, R19.2–R19.5).
 *
 * @phpstan-type NewLine array{feeItemId: string, description: array{ar: string, en: string|null}, amountMinor: int}
 * @phpstan-type LineInput array{feeItemId: string, description: array{ar: string, en: string|null}|null, amount: array{amountMinor: int, currency: string}}
 */
final readonly class Billing
{
    public const array UNPAID = ['OPEN', 'PARTIAL', 'OVERDUE'];

    public const array STATUSES = ['OPEN', 'PARTIAL', 'PAID', 'VOID', 'OVERDUE'];

    public function __construct(
        private NumberSequences $sequences,
        private Ledger $ledger,
        private FinanceAccess $access,
        private FinanceCalendar $calendar,
        private OutboxWriter $outbox,
        private AuditTrail $audit,
        private TenantContext $context,
    ) {}

    /** @param list<NewLine> $newLines */
    public function createInvoice(
        string $studentId, string $branchId, CarbonImmutable $dueOn, array $newLines, string $currency, string $source, ?string $sourceKey, ?CarbonImmutable $issuedOn = null,
    ): Invoice {
        $issued = $issuedOn ?? $this->calendar->today();
        if ($newLines === []) {
            throw new DomainProblem('invoice-empty', 'An invoice needs at least one line');
        }
        if (array_any($newLines, static fn (array $l): bool => $l['amountMinor'] <= 0)) {
            throw new DomainProblem('invalid-amount', 'Line amounts must be positive');
        }
        new CurrencyCode($currency);
        $number = sprintf('INV-%d-%06d', $issued->year, $this->sequences->next("INV:{$issued->year}"));
        $invoice = new Invoice([
            'student_id' => $studentId, 'branch_id' => $branchId, 'number' => $number, 'issued_on' => $issued->toDateString(), 'due_on' => $dueOn->toDateString(),
            'currency' => $currency, 'source' => $source, 'source_key' => $sourceKey, 'total_minor' => array_sum(array_column($newLines, 'amountMinor')),
            'discount_minor' => 0, 'paid_minor' => 0, 'status' => 'OPEN',
        ]);
        self::refreshStatus($invoice, $this->calendar->today());
        $invoice->save();
        foreach ($newLines as $l) {
            InvoiceLine::query()->create(['invoice_id' => $invoice->id, 'fee_item_id' => $l['feeItemId'], 'description' => $l['description'], 'amount_minor' => $l['amountMinor']]);
        }
        $kind = $source === 'LATE_FEE' ? 'LATE_FEE' : 'INVOICE';
        $this->ledger->debit($studentId, $kind, $invoice->id, ['ar' => "فاتورة {$number}", 'en' => "Invoice {$number}"], $invoice->total_minor, $currency, $issued);

        return $invoice;
    }

    /** Balance still due: nothing for a void invoice. */
    public static function balance(Invoice $i): int
    {
        return $i->status === 'VOID' ? 0 : $i->total_minor - $i->discount_minor - $i->paid_minor;
    }

    /** Recomputes the status after a payment, discount or reversal; `$today` decides OVERDUE for unpaid balances. */
    public static function refreshStatus(Invoice $i, CarbonImmutable $today): void
    {
        if ($i->status === 'VOID') {
            return;
        }
        $i->status = match (true) {
            self::balance($i) === 0 => 'PAID',
            $i->due_on->lt($today) => 'OVERDUE',
            $i->paid_minor > 0 || $i->discount_minor > 0 => 'PARTIAL',
            default => 'OPEN',
        };
    }

    // ---- ad-hoc invoices (R19.4) and charges from other modules ----

    /**
     * @param  list<LineInput>  $lines
     * @return array<string, mixed>
     */
    public function createAdHoc(string $studentId, CarbonImmutable $dueOn, ?CarbonImmutable $issuedOn, array $lines): array
    {
        return TenantDB::transaction(function () use ($studentId, $dueOn, $issuedOn, $lines): array {
            $branch = $this->access->requireStudent($studentId);
            $currencies = array_values(array_unique(array_map(static fn (array $l): string => $l['amount']['currency'], $lines)));
            if (count($currencies) !== 1) {
                throw new DomainProblem('currency-mismatch', 'All lines must use one currency');
            }
            $known = FeeItem::query()->whereIn('id', array_column($lines, 'feeItemId'))->get()->keyBy('id');
            $newLines = array_map(static function (array $l) use ($known): array {
                $item = $known->get($l['feeItemId']) ?? throw new NotFoundProblem('FeeItem', $l['feeItemId']);
                /** @var array{ar: string, en: string|null} $name */
                $name = $item->name;

                return ['feeItemId' => $item->id, 'description' => $l['description'] ?? $name, 'amountMinor' => $l['amount']['amountMinor']];
            }, $lines);
            $invoice = $this->createInvoice($studentId, $branch, $dueOn, $newLines, $currencies[0], 'AD_HOC', null, $issuedOn ?? $this->calendar->today());
            $this->audit->record('finance.invoice.create', 'Invoice', $invoice->id, after: ['number' => $invoice->number, 'total' => $invoice->total_minor]);
            $this->applyApprovedGrants($studentId);

            return $this->dto(Invoice::query()->findOrFail($invoice->id));
        });
    }

    /** Creates (or returns, for a repeated source key) an invoice and returns its id. */
    public function charge(ChargeRequest $request): string
    {
        $existing = Invoice::query()->where('source_key', $request->sourceKey)->value('id');
        if (is_string($existing)) {
            return $existing;
        }
        if (! in_array($request->feeKind, FeeKinds::all(), true)) {
            throw new DomainProblem('invalid-fee-kind', "Unknown fee kind {$request->feeKind}");
        }
        $kind = $request->feeKind;
        $item = FeeItem::query()->where('kind', $kind)->oldest()->orderBy('id')->first() ?? FeeItem::query()->create([
            'code' => "SYS-{$kind}", 'name' => ['ar' => FeeKinds::ARABIC[$kind], 'en' => FeeKinds::english($kind)], 'kind' => $kind, 'optional' => true, 'taxable' => false,
        ]);
        $branch = $this->access->requireStudent($request->studentId);
        $source = match ($kind) {
            'APPEAL' => 'APPEAL',
            'TUTORING' => 'TUTORING',
            default => 'AD_HOC',
        };

        return $this->createInvoice($request->studentId, $branch, $request->dueOn, [['feeItemId' => $item->id, 'description' => $request->description, 'amountMinor' => $request->amountMinor]],
            $request->currency, $source, $request->sourceKey)->id;
    }

    public function isPaid(string $invoiceId): bool
    {
        return Invoice::query()->whereKey($invoiceId)->value('status') === 'PAID';
    }

    /** @return array{items: list<array<string, mixed>>, nextCursor: string|null} */
    public function list(?string $studentId, ?string $status, ?string $cursor, ?int $limit): array
    {
        $size = max(1, min(200, $limit ?? 50));
        if ($cursor !== null && preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $cursor) !== 1) {
            throw new DomainProblem('invalid-cursor', 'Malformed cursor');
        }
        if ($studentId !== null) {
            $this->access->requireStudent($studentId);
        }
        $q = Invoice::query()->orderBy('id');
        if ($studentId !== null) {
            $q->where('student_id', $studentId);
        } else {
            $q->where('status', '<>', 'VOID');
            $branches = $this->access->branches();
            if ($branches !== null) {
                $q->whereIn('branch_id', $branches);
            }
        }
        if ($status !== null) {
            $q->where('status', $status);
        }
        if ($cursor !== null) {
            $q->where('id', '>', strtolower($cursor));
        }
        $page = [];
        foreach ($q->lazy(500) as $i) {
            if ($studentId === null && ! $this->access->visible($i->student_id, $i->branch_id)) {
                continue;
            }
            $page[] = $i;
            if (count($page) > $size) {
                break;
            }
        }
        $shown = array_slice($page, 0, $size);

        return ['items' => $this->dtos($shown), 'nextCursor' => count($page) > $size ? $shown[count($shown) - 1]->id : null];
    }

    /** @return array<string, mixed> */
    public function ledgerOf(string $studentId): array
    {
        $this->access->requireStudent($studentId);
        $currency = $this->calendar->currency();
        $running = 0;
        $entries = [];
        foreach ($this->ledger->entries($studentId) as $e) {
            $running += $e['debitMinor'] - $e['creditMinor'];
            $entries[] = [
                'id' => $e['id'], 'entryDate' => $e['entryDate']->toDateString(), 'kind' => $e['kind'], 'description' => Binding::show($e['description']),
                'debit' => self::money($e['debitMinor'], $e['currency']), 'credit' => self::money($e['creditMinor'], $e['currency']),
                'runningBalance' => self::money($running, $e['currency']), 'sourceId' => $e['sourceId'],
            ];
        }
        $today = $this->calendar->today();
        $unpaid = Invoice::query()->where('student_id', $studentId)->whereIn('status', self::UNPAID)->oldest('due_on')->oldest()->get()->all();
        $overdue = array_sum(array_map(self::balance(...), array_filter($unpaid, static fn (Invoice $i): bool => $i->due_on->lt($today))));
        $next = array_find($unpaid, static fn (Invoice $i): bool => ! $i->due_on->lt($today));
        $cur = $entries === [] ? $currency : $entries[count($entries) - 1]['runningBalance']['currency'];

        return [
            'studentId' => $studentId, 'currency' => $cur, 'balance' => self::money($running, $cur), 'overdue' => self::money($overdue, $cur),
            'nextDue' => $next === null ? null : ['dueOn' => $next->due_on->toDateString(), 'amount' => self::money(self::balance($next), $next->currency)],
            'entries' => $entries,
        ];
    }

    // ---- discounts (R19.3) ----

    /** Discount a grant is worth: a percent of the student's targeted, not-yet-discounted invoice lines, or a fixed amount. */
    public function grantAmount(DiscountRule $rule, string $studentId): Money
    {
        $currency = new CurrencyCode($rule->currency ?? $this->calendar->currency());
        if ($rule->value_type === 'FIXED') {
            return Money::of($rule->value, $currency);
        }
        $base = array_sum(array_map(static fn (array $t): int => $t[1]->amount_minor, $this->targetLines($rule, $studentId)));

        return (new Money($base, $currency))->percent($rule->value);
    }

    /** Applies what is left of each approved grant to the student's unpaid invoices (also after new invoices are issued). */
    public function applyApprovedGrants(string $studentId): void
    {
        $grants = DiscountGrant::query()->where('student_id', $studentId)->where('status', 'APPROVED')->oldest()->orderBy('id')->get();
        $rules = $grants->isEmpty() ? collect() : DiscountRule::query()->whereIn('id', $grants->pluck('rule_id')->all())->get()->keyBy('id');
        foreach ($grants as $g) {
            $rule = $rules->get($g->rule_id);
            if ($g->applied_minor < $g->amount_minor && $rule instanceof DiscountRule) {
                $this->apply($g, $rule);
            }
        }
    }

    /**
     * Spreads the unapplied part of `$grant` over the targeted unpaid lines: first across invoices in proportion to what
     * each can still absorb (never past its balance), then across that invoice's lines (ADR-0010 largest remainder, no
     * lost piastre).
     */
    public function apply(DiscountGrant $grant, DiscountRule $rule): void
    {
        $remaining = $grant->amount_minor - $grant->applied_minor;
        if ($remaining <= 0) {
            return;
        }
        $targets = array_values(array_filter($this->targetLines($rule, $grant->student_id), static fn (array $t): bool => $t[0]->currency === $grant->currency));
        if ($targets === []) {
            return;
        }
        /** @var array<string, list<InvoiceLine>> $byInvoice */
        $byInvoice = [];
        foreach ($targets as [$inv, $line]) {
            $byInvoice[$inv->id][] = $line;
        }
        $locked = Invoice::query()->whereIn('id', array_keys($byInvoice))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $caps = [];
        foreach ($byInvoice as $invoiceId => $ls) {
            $fresh = $locked->get($invoiceId);
            if (! $fresh instanceof Invoice) {
                continue;
            }
            $cap = min(self::balance($fresh), array_sum(array_map(static fn (InvoiceLine $l): int => $l->amount_minor - $l->discount_minor, $ls)));
            if ($cap > 0) {
                $caps[] = [$fresh, $ls, $cap];
            }
        }
        $capacity = array_sum(array_column($caps, 2));
        if ($capacity === 0) {
            return;
        }
        $toApply = min($remaining, $capacity);
        $currency = new CurrencyCode($grant->currency);
        $perInvoice = (new Money($toApply, $currency))->allocate(array_column($caps, 2));
        $today = $this->calendar->today();
        foreach ($caps as $n => [$invoice, $ls, $cap]) {
            $share = $perInvoice[$n];
            if ($share->isZero()) {
                continue;
            }
            $open = array_values(array_filter($ls, static fn (InvoiceLine $l): bool => $l->amount_minor > $l->discount_minor));
            $parts = (new Money($share->amountMinor, $currency))->allocate(array_map(static fn (InvoiceLine $l): int => $l->amount_minor - $l->discount_minor, $open));
            foreach ($open as $k => $l) {
                $l->discount_minor += $parts[$k]->amountMinor;
                $l->save();
            }
            $invoice->discount_minor += $share->amountMinor;
            self::refreshStatus($invoice, $today);
            $invoice->save();
            $this->ledger->credit($invoice->student_id, 'DISCOUNT', $grant->id, ['ar' => "خصم على {$invoice->number}", 'en' => "Discount on {$invoice->number}"], $share->amountMinor, $invoice->currency);
            if ($invoice->status === 'PAID') {
                $this->outbox->record(new InvoicePaid($this->context->tenantId(), $invoice->id, $invoice->student_id));
            }
        }
        $grant->applied_minor += $toApply;
        $grant->save();
    }

    /** @return list<array{0: Invoice, 1: InvoiceLine}> */
    private function targetLines(DiscountRule $rule, string $studentId): array
    {
        $open = Invoice::query()->where('student_id', $studentId)->whereIn('status', self::UNPAID)->where('source', '<>', 'LATE_FEE')
            ->oldest('due_on')->oldest()->get()->keyBy('id');
        if ($open->isEmpty()) {
            return [];
        }
        /** @var list<string> $items */
        $items = $rule->fee_item_ids;
        $out = [];
        foreach (InvoiceLine::query()->whereIn('invoice_id', $open->keys()->all())->oldest()->orderBy('id')->get() as $l) {
            if ($items === [] || in_array($l->fee_item_id, $items, true)) {
                $inv = $open->get($l->invoice_id);
                if ($inv instanceof Invoice) {
                    $out[] = [$inv, $l];
                }
            }
        }

        return $out;
    }

    // ---- views ----

    /** @return array<string, mixed> */
    public function dto(Invoice $i): array
    {
        return $this->dtos([$i])[0];
    }

    /**
     * @param  list<Invoice>  $list
     * @return list<array<string, mixed>>
     */
    public function dtos(array $list): array
    {
        if ($list === []) {
            return [];
        }
        $byInvoice = [];
        foreach (InvoiceLine::query()->whereIn('invoice_id', array_map(static fn (Invoice $i): string => $i->id, $list))->oldest()->orderBy('id')->get() as $l) {
            $byInvoice[$l->invoice_id][] = $l;
        }

        return array_map(static fn (Invoice $i): array => [
            'id' => $i->id, 'number' => $i->number, 'studentId' => $i->student_id, 'issuedOn' => $i->issued_on->toDateString(), 'dueOn' => $i->due_on->toDateString(),
            'lines' => array_map(static fn (InvoiceLine $l): array => [
                'feeItemId' => $l->fee_item_id, 'description' => Binding::show($l->description), 'amount' => self::money($l->amount_minor, $i->currency),
                'discount' => self::money($l->discount_minor, $i->currency),
            ], $byInvoice[$i->id] ?? []),
            'total' => self::money($i->total_minor, $i->currency), 'paid' => self::money($i->paid_minor, $i->currency),
            'balance' => self::money(self::balance($i), $i->currency), 'status' => $i->status,
        ], $list);
    }

    /** @return array{amountMinor: int, currency: string} */
    public static function money(int $minor, string $currency): array
    {
        return ['amountMinor' => $minor, 'currency' => $currency];
    }

    /** A currency code, or 422 `invalid-currency`. */
    public static function currency(string $code): CurrencyCode
    {
        try {
            return new CurrencyCode($code);
        } catch (InvalidArgumentException) {
            throw new DomainProblem('invalid-currency', "Unknown currency {$code}");
        }
    }
}
