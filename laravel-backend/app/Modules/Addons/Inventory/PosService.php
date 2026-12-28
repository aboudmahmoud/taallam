<?php

declare(strict_types=1);

namespace App\Modules\Addons\Inventory;

use App\Modules\Finance\Api\ChargeRequest;
use App\Modules\Finance\Api\CounterSaleRequest;
use App\Modules\Finance\FinanceApi;
use App\Modules\People\Api\StudentAccess;
use App\Modules\Tenancy\Api\TenantClock;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use stdClass;

/**
 * Point of sale (Kotlin `PosService`, M34): a paid sale goes through the cashier's shift with a receipt; a sale on account
 * becomes an invoice for the student. The canteen add-on records its sales through the same rows (channel CANTEEN).
 *
 * @phpstan-import-type Line from StockService
 * @phpstan-import-type Priced from StockService
 *
 * @phpstan-type Sale array{id: string, branchId: string, studentId: string|null, lines: list<array{productId: string, quantity: int, unitPrice: array{amountMinor: int, currency: string}, name: array<string, string|null>}>,
 *     method: string, reference: null, chargeToLedger: bool, total: array{amountMinor: int, currency: string}, receiptNumber: string|null, invoiceId: string|null, at: string, voided: bool}
 */
final readonly class PosService
{
    public function __construct(
        private StudentAccess $access,
        private TenantClock $clock,
        private StockService $stock,
        private FinanceApi $finance,
        private TenantContext $context,
        private AuditTrail $audit,
    ) {}

    /**
     * Records the sale row and takes the goods from stock; payment is the caller's part. Products are locked in one order, so
     * two tills never deadlock. Runs inside the caller's transaction.
     *
     * @param  list<Priced>  $lines
     */
    public function begin(string $key, string $channel, string $branchId, ?string $studentId, string $method, array $lines): string
    {
        $id = (string) Str::uuid7();
        try {
            TenantDB::insert('addon_inventory_sale', [
                'id' => $id, 'branch_id' => $branchId, 'student_id' => $studentId, 'channel' => $channel, 'method' => $method,
                'total_minor' => array_sum(array_column($lines, 'total')), 'currency' => $this->clock->currency(), 'idempotency_key' => $key,
                'at' => Instant::toDb($this->clock->now()), 'by_user' => $this->context->require()->requireUser(),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw new ConflictProblem('sale-in-progress', 'This sale is already being recorded');
        }
        usort($lines, static fn (array $a, array $b): int => strcmp($a['product']['id'], $b['product']['id']));
        foreach ($lines as $l) {
            $this->stock->change($l['product']['id'], 'SALE', -$l['quantity'], null, $id);
            TenantDB::insert('addon_inventory_sale_line', [
                'id' => (string) Str::uuid7(), 'sale_id' => $id, 'product_id' => $l['product']['id'], 'quantity' => $l['quantity'], 'unit_minor' => $l['product']['price']['amountMinor'],
            ]);
        }

        return $id;
    }

    /**
     * The sale recorded under `$key` by this user, if the request is a retry.
     *
     * @return array{0: string, 1: Sale|null}
     */
    public function previous(?string $key, string $channel): array
    {
        $k = $key === null ? '' : trim($key);
        if ($k === '' || strlen($k) > 64) {
            throw new DomainProblem('idempotency-key-required', 'Send an Idempotency-Key header');
        }
        $row = TenantDB::table('addon_inventory_sale')->where('idempotency_key', $k)->first(['id', 'by_user', 'channel']);
        if ($row === null) {
            return [$k, null];
        }
        if ($row->by_user !== $this->context->require()->requireUser() || $row->channel !== $channel) {
            throw new ConflictProblem('idempotency-key-reused', 'This Idempotency-Key was used for another sale');
        }

        return [$k, $this->get((string) $row->id)];
    }

    /**
     * @param  array{branchId: string|null, studentId: string|null, lines: list<Line>, method: string, reference: string|null, chargeToLedger: bool, total: array{amountMinor: int, currency: string}|null}  $b
     * @return Sale
     */
    public function sell(array $b, ?string $idempotencyKey): array
    {
        [$key, $done] = $this->previous($idempotencyKey, 'SHOP');
        if ($done !== null) {
            return $done;
        }
        if ($b['studentId'] !== null) {
            $branch = $this->access->requireStudent($b['studentId']);
            $this->access->requireBranch($branch);
        } else {
            $branch = $this->access->branch($b['branchId']);
        }
        if ($b['chargeToLedger'] && $b['studentId'] === null) {
            throw new DomainProblem('student-required', 'A sale on account needs the student');
        }
        $currency = $this->clock->currency();
        $id = TenantDB::transaction(function () use ($b, $key, $branch, $currency): string {
            $lines = $this->stock->price($b['lines']);
            $total = array_sum(array_column($lines, 'total'));
            if ($total === 0) {
                throw new DomainProblem('invalid-amount', 'The total is zero');
            }
            if ($b['total'] !== null && $b['total'] !== ['amountMinor' => $total, 'currency' => $currency]) {
                throw new DomainProblem('price-changed', 'The total has changed', ['total' => ['amountMinor' => $total, 'currency' => $currency]]);
            }
            $id = $this->begin($key, 'SHOP', $branch, $b['studentId'], $b['chargeToLedger'] ? 'ACCOUNT' : $b['method'], $lines);
            $text = self::describe($lines);
            if ($b['chargeToLedger']) {
                $categories = array_values(array_unique(array_map(static fn (array $l): string => $l['product']['category'], $lines)));
                $kind = count($categories) === 1 ? (['BOOK' => 'BOOKS', 'UNIFORM' => 'UNIFORM'][$categories[0]] ?? 'OTHER') : 'OTHER';
                $invoice = $this->finance->charge(new ChargeRequest((string) $b['studentId'], $kind, $text, $total, $currency, $this->clock->today()->addDays(14), "pos-sale:{$id}"));
                TenantDB::table('addon_inventory_sale')->where('id', $id)->update(['invoice_id' => $invoice]);
            } else {
                $receipt = $this->finance->recordCounterSale(new CounterSaleRequest($branch, $total, $currency, $b['method'], $b['reference'], $text, $b['studentId'], "pos-sale:{$id}"));
                TenantDB::table('addon_inventory_sale')->where('id', $id)->update(['counter_sale_id' => $receipt->id, 'receipt_number' => $receipt->number]);
            }
            $this->audit->record('inventory.sale.create', 'Sale', $id, after: ['total' => $total, 'method' => $b['method'], 'onAccount' => $b['chargeToLedger']]);

            return $id;
        });

        return $this->get($id);
    }

    /**
     * @param  list<Priced>  $lines
     * @return array{ar: string, en: string}
     */
    public static function describe(array $lines): array
    {
        $join = static fn (string $separator, callable $name): string => mb_substr(implode($separator, array_map(
            static fn (array $l): string => $name($l['product']['name']).($l['quantity'] > 1 ? " ×{$l['quantity']}" : ''),
            $lines,
        )), 0, 300);

        return [
            'ar' => $join('، ', static fn (array $n): string => (string) ($n['ar'] ?? '')),
            'en' => $join(', ', static fn (array $n): string => (string) ($n['en'] ?? $n['ar'] ?? '')),
        ];
    }

    /**
     * Cancels a shop sale: the goods return to stock and the money is given back (shift still open) or the unpaid invoice is
     * cancelled.
     *
     * @return Sale
     */
    public function void(string $id, string $reason): array
    {
        if (trim($reason) === '') {
            throw new DomainProblem('reason-required', 'Say why the sale is cancelled');
        }
        TenantDB::transaction(function () use ($id, $reason): void {
            $s = TenantDB::table('addon_inventory_sale')->where('id', $id)->lockForUpdate()->first();
            if ($s === null || $s->channel !== 'SHOP' || ! $this->access->inBranch((string) $s->branch_id)) {
                throw new NotFoundProblem('Sale', $id);
            }
            if ($s->voided_at !== null) {
                throw new ConflictProblem('already-voided', 'The sale was already cancelled');
            }
            if ($s->counter_sale_id !== null) {
                $this->finance->voidCounterSale((string) $s->counter_sale_id, $reason);
            }
            if ($s->invoice_id !== null && ! $this->finance->cancelCharge((string) $s->invoice_id, $reason)) {
                throw new DomainProblem('sale-paid', 'The invoice was paid. Refund the payment instead');
            }
            $this->restock($id);
            $this->audit->record('inventory.sale.void', 'Sale', $id, after: ['reason' => $reason]);
        });

        return $this->get($id);
    }

    /** Puts a sale's goods back on the shelf and marks it voided. Runs inside the caller's transaction. */
    public function restock(string $saleId): void
    {
        foreach (TenantDB::table('addon_inventory_sale_line')->where('sale_id', $saleId)->orderBy('product_id')->get(['product_id', 'quantity'])->all() as $l) {
            $this->stock->change((string) $l->product_id, 'VOID', (int) $l->quantity, null, $saleId);
        }
        TenantDB::table('addon_inventory_sale')->where('id', $saleId)->update(['voided_at' => Instant::toDb($this->clock->now())]);
    }

    /**
     * Locks a sale of `$channel` for a void.
     *
     * @return array{branchId: string, studentId: string|null, totalMinor: int, at: string, voided: bool}|null
     */
    public function lockSale(string $saleId, string $channel): ?array
    {
        $s = TenantDB::table('addon_inventory_sale')->where('id', $saleId)->where('channel', $channel)->lockForUpdate()->first();

        return $s === null ? null : [
            'branchId' => (string) $s->branch_id, 'studentId' => $s->student_id === null ? null : (string) $s->student_id, 'totalMinor' => (int) $s->total_minor,
            'at' => (string) $s->at, 'voided' => $s->voided_at !== null,
        ];
    }

    /** @return list<Sale> */
    public function list(?CarbonImmutable $day): array
    {
        $d = ($day ?? $this->clock->today())->toDateString();
        $zone = $this->clock->zone();
        $from = CarbonImmutable::parse($d, $zone)->utc();
        $sales = $this->read(TenantDB::table('addon_inventory_sale')->where('channel', 'SHOP')->where('at', '>=', Instant::toDb($from))->where('at', '<', Instant::toDb($from->addDay()))
            ->orderByDesc('at')->limit(500)->get()->all());

        return array_values(array_filter($sales, fn (array $s): bool => $this->access->inBranch($s['branchId'])));
    }

    /** @return Sale */
    public function get(string $id): array
    {
        return $this->read(TenantDB::table('addon_inventory_sale')->where('id', $id)->get()->all())[0] ?? throw new NotFoundProblem('Sale', $id);
    }

    /**
     * @param  array<int, stdClass>  $rows
     * @return list<Sale>
     */
    private function read(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $currency = $this->clock->currency();
        $lines = [];
        foreach (TenantDB::table('addon_inventory_sale_line', 'l')
            ->join('addon_inventory_product as p', static fn (JoinClause $j): JoinClause => $j->on('p.tenant_id', '=', 'l.tenant_id')->on('p.id', '=', 'l.product_id'))
            ->whereIn('l.sale_id', array_map(static fn (stdClass $s): string => (string) $s->id, $rows))
            ->orderBy('l.id')->get(['l.sale_id', 'l.product_id', 'l.quantity', 'l.unit_minor', 'p.name'])->all() as $l) {
            $lines[(string) $l->sale_id][] = [
                'productId' => (string) $l->product_id, 'quantity' => (int) $l->quantity, 'unitPrice' => ['amountMinor' => (int) $l->unit_minor, 'currency' => $currency],
                'name' => (array) json_decode((string) $l->name, true),
            ];
        }

        return array_map(static fn (stdClass $s): array => [
            'id' => (string) $s->id, 'branchId' => (string) $s->branch_id, 'studentId' => $s->student_id === null ? null : (string) $s->student_id, 'lines' => $lines[(string) $s->id] ?? [],
            'method' => (string) $s->method, 'reference' => null, 'chargeToLedger' => $s->method === 'ACCOUNT',
            'total' => ['amountMinor' => (int) $s->total_minor, 'currency' => trim((string) $s->currency)], 'receiptNumber' => $s->receipt_number === null ? null : (string) $s->receipt_number,
            'invoiceId' => $s->invoice_id === null ? null : (string) $s->invoice_id, 'at' => Instant::toJson(Instant::fromDb((string) $s->at)), 'voided' => $s->voided_at !== null,
        ], array_values($rows));
    }
}
