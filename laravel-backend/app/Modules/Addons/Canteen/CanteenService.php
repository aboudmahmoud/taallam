<?php

declare(strict_types=1);

namespace App\Modules\Addons\Canteen;

use App\Modules\Addons\Inventory\InventoryApi;
use App\Modules\Finance\Api\ChargeRequest;
use App\Modules\Finance\Api\CounterSaleRequest;
use App\Modules\Finance\FinanceApi;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\NotificationApi;
use App\Modules\People\Api\StudentAccess;
use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\Api\TenantClock;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Money\CurrencyCode;
use App\Platform\Money\Money;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use stdClass;

/**
 * M34 canteen (Kotlin `CanteenService`): a prepaid wallet. Families top it up (an invoice they pay like any other) and set
 * limits; the seller scans the student's card and the purchase is refused over the balance or the daily limit, or when it
 * holds an allergen.
 *
 * @phpstan-type Line array{productId: string, quantity: int, unitPrice: array{amountMinor: int, currency: string}|null}
 * @phpstan-type Wallet array{studentId: string, studentName: array<string, string|null>|null, balance: array{amountMinor: int, currency: string},
 *     dailyLimit: array{amountMinor: int, currency: string}|null, spentToday: array{amountMinor: int, currency: string}, allergies: list<string>,
 *     blockedProductIds: list<string>, recent: list<array{at: string, kind: string, total: array{amountMinor: int, currency: string}, items: list<string>}>, pendingInvoiceId: string|null}
 * @phpstan-type Purchase array{saleId: string, studentId: string, total: array{amountMinor: int, currency: string}, balance: array{amountMinor: int, currency: string}}
 */
final readonly class CanteenService
{
    public function __construct(
        private StudentAccess $access,
        private TenantClock $clock,
        private PeopleApi $people,
        private InventoryApi $inventory,
        private FinanceApi $finance,
        private NotificationApi $notifications,
        private TenantContext $context,
        private AuditTrail $audit,
    ) {}

    /** @return Wallet */
    public function get(string $studentId): array
    {
        $this->access->requireStudent($studentId);

        return $this->view($studentId);
    }

    /**
     * What the seller sees after scanning a card: balance, limits and allergies, without the medical file itself.
     *
     * @return Wallet
     */
    public function scan(string $qr): array
    {
        $s = $this->people->verifyStudentCard($qr);
        $this->access->requireStudent($s->id);

        return ['recent' => [], ...$this->view($s->id)];
    }

    /**
     * Merge-patch: a missing field stays, dailyLimit null removes the limit.
     *
     * @param  array<string, mixed>  $patch
     * @return Wallet
     */
    public function configure(string $studentId, array $patch): array
    {
        $this->access->requireStudent($studentId);
        $currency = $this->clock->currency();
        TenantDB::transaction(function () use ($studentId, $patch, $currency): void {
            $this->wallet($studentId, true);
            if (array_key_exists('dailyLimit', $patch)) {
                $limit = $patch['dailyLimit'];
                if ($limit !== null && (! is_array($limit) || ! is_int($limit['amountMinor'] ?? null) || $limit['amountMinor'] < 0 || ($limit['currency'] ?? null) !== $currency)) {
                    throw new DomainProblem('invalid-amount', "The limit is zero or more in {$currency}");
                }
                TenantDB::table('addon_canteen_wallet')->where('student_id', $studentId)->update(['daily_limit_minor' => $limit === null ? null : $limit['amountMinor']]);
            }
            if (array_key_exists('blockedProductIds', $patch)) {
                $ids = $patch['blockedProductIds'] ?? [];
                if (! is_array($ids) || ! array_is_list($ids) || array_any($ids, static fn (mixed $i): bool => ! is_string($i) || ! Str::isUuid($i))) {
                    throw new DomainProblem('invalid-product', 'blockedProductIds is a list of product ids');
                }
                $ids = array_values(array_unique(array_map(strtolower(...), $ids)));
                $known = array_column($this->inventory->products(), 'id');
                foreach ($ids as $i) {
                    if (! in_array($i, $known, true)) {
                        throw new NotFoundProblem('Product', $i);
                    }
                }
                TenantDB::table('addon_canteen_wallet')->where('student_id', $studentId)->update(['blocked_product_ids' => json_encode($ids)]);
            }
            $this->audit->record('canteen.wallet.configure', 'CanteenWallet', $studentId);
        });

        return $this->view($studentId);
    }

    /**
     * @param  list<Line>  $lines
     * @return Purchase
     */
    public function purchase(string $qr, array $lines, ?string $idempotencyKey): array
    {
        [$key, $done] = $this->inventory->previous($idempotencyKey, 'CANTEEN');
        $currency = $this->clock->currency();
        if ($done !== null) {
            $student = (string) $done['studentId'];

            return ['saleId' => $done['id'], 'studentId' => $student, 'total' => $done['total'], 'balance' => self::money($this->wallet($student, false)['balance'], $currency)];
        }
        $student = $this->people->verifyStudentCard($qr);
        $branch = $this->access->requireStudent($student->id);
        $this->access->requireBranch($branch);

        return TenantDB::transaction(function () use ($key, $student, $branch, $lines, $currency): array {
            $priced = $this->inventory->price($lines);
            $total = array_sum(array_column($priced, 'total'));
            if ($total <= 0) {
                throw new DomainProblem('invalid-amount', 'The total is zero');
            }
            // The wallet is locked first: two tills charging one student take turns, so the balance and the limit hold.
            $w = $this->wallet($student->id, true);
            $allergies = $this->people->allergies($student->id);
            foreach ($priced as $l) {
                $allergy = Allergens::conflict($allergies, $l['product']['allergens']);
                if ($allergy !== null) {
                    throw new DomainProblem('allergy-block', 'The student is allergic to this product', ['productId' => $l['product']['id'], 'allergy' => $allergy]);
                }
                if (in_array($l['product']['id'], $w['blocked'], true)) {
                    throw new DomainProblem('product-blocked', 'The family does not allow this product', ['productId' => $l['product']['id']]);
                }
            }
            if ($w['balance'] < $total) {
                throw new DomainProblem('insufficient-balance', 'The balance is not enough', ['balance' => self::money($w['balance'], $currency)]);
            }
            if ($w['limit'] !== null) {
                $left = $w['limit'] - $this->spentToday($student->id);
                if ($total > $left) {
                    throw new DomainProblem('daily-limit', 'The purchase is over the daily limit', ['remaining' => self::money(max(0, $left), $currency)]);
                }
            }
            $sale = $this->inventory->begin($key, 'CANTEEN', $branch, $student->id, 'WALLET', $priced);
            $this->post($student->id, 'PURCHASE', -$total, $sale, null, array_map(
                static fn (array $l): string => ($l['product']['name']['ar'] ?? '').($l['quantity'] > 1 ? " ×{$l['quantity']}" : ''),
                $priced,
            ));
            $after = $w['balance'] - $total;
            if ($after < $total) {
                $this->lowBalance($student->id, (string) ($student->fullName['ar'] ?? ''), $after);
            }
            $this->audit->record('canteen.purchase', 'Sale', $sale, after: ['studentId' => $student->id, 'total' => $total]);

            return ['saleId' => $sale, 'studentId' => $student->id, 'total' => self::money($total, $currency), 'balance' => self::money($after, $currency)];
        });
    }

    /**
     * Takes back a purchase made today by mistake.
     *
     * @return Purchase
     */
    public function voidPurchase(string $saleId, string $reason): array
    {
        if (trim($reason) === '') {
            throw new DomainProblem('reason-required', 'Say why the purchase is cancelled');
        }
        $currency = $this->clock->currency();

        return TenantDB::transaction(function () use ($saleId, $reason, $currency): array {
            $s = $this->inventory->lockSale($saleId, 'CANTEEN');
            if ($s === null || $s['studentId'] === null || ! $this->access->inBranch($s['branchId'])) {
                throw new NotFoundProblem('Sale', $saleId);
            }
            if ($s['voided']) {
                throw new ConflictProblem('already-voided', 'The purchase was already cancelled');
            }
            if (Instant::fromDb($s['at'])->setTimezone(new \DateTimeZone($this->clock->zone()))->format('Y-m-d') !== $this->clock->today()->toDateString()) {
                throw new DomainProblem('sale-too-old', "Only today's purchases can be cancelled");
            }
            $w = $this->wallet($s['studentId'], true);
            $this->inventory->restock($saleId);
            $this->post($s['studentId'], 'REVERSAL', $s['totalMinor'], $saleId, null, []);
            $this->audit->record('canteen.purchase.void', 'Sale', $saleId, after: ['reason' => $reason]);

            return ['saleId' => $saleId, 'studentId' => $s['studentId'], 'total' => self::money($s['totalMinor'], $currency), 'balance' => self::money($w['balance'] + $s['totalMinor'], $currency)];
        });
    }

    /**
     * A family's top-up: an invoice they pay online or at the counter. A new one replaces an earlier one nobody paid.
     *
     * @param  array{amountMinor: int, currency: string}  $amount
     * @return array{id: string, invoiceId: string|null, status: string}
     */
    public function topUp(string $studentId, array $amount): array
    {
        $this->access->requireStudent($studentId);
        $value = $this->amount($amount);
        $id = (string) Str::uuid7();
        $invoice = TenantDB::transaction(function () use ($studentId, $value, $id): string {
            $this->wallet($studentId, true);
            foreach (TenantDB::table('addon_canteen_top_up')->where('student_id', $studentId)->where('status', 'PENDING')->get(['id', 'invoice_id'])->all() as $t) {
                if (! $this->finance->cancelCharge((string) $t->invoice_id, 'Replaced by a new top-up')) {
                    throw new ConflictProblem('top-up-part-paid', 'An earlier top-up is partly paid. Finish paying it first', ['invoiceId' => (string) $t->invoice_id]);
                }
                TenantDB::table('addon_canteen_top_up')->where('id', $t->id)->update(['status' => 'CANCELLED']);
            }
            $invoice = $this->finance->charge(new ChargeRequest(
                $studentId, 'OTHER', ['ar' => 'شحن رصيد المقصف', 'en' => 'Canteen top-up'], $value, $this->clock->currency(), $this->clock->today()->addDays(7), "canteen-top-up:{$id}",
            ));
            TenantDB::insert('addon_canteen_top_up', [
                'id' => $id, 'student_id' => $studentId, 'amount_minor' => $value, 'invoice_id' => $invoice, 'status' => 'PENDING',
                'created_at' => Instant::toDb($this->clock->now()), 'created_by' => $this->context->require()->requireUser(),
            ]);
            $this->audit->record('canteen.top-up.request', 'CanteenTopUp', $id, after: ['amount' => $value]);

            return $invoice;
        });

        return ['id' => $id, 'invoiceId' => $invoice, 'status' => 'PENDING'];
    }

    /**
     * Money handed over at the canteen: credited at once, with a receipt.
     *
     * @param  array{amountMinor: int, currency: string}  $amount
     * @return array{receiptNumber: string, wallet: Wallet}
     */
    public function deposit(string $studentId, array $amount, string $method, ?string $reference, ?string $idempotencyKey): array
    {
        $key = $idempotencyKey === null ? '' : trim($idempotencyKey);
        if ($key === '' || strlen($key) > 150) {
            throw new DomainProblem('idempotency-key-required', 'Send an Idempotency-Key header');
        }
        $branch = $this->access->requireStudent($studentId);
        $this->access->requireBranch($branch);
        $value = $this->amount($amount);
        $number = TenantDB::transaction(function () use ($studentId, $branch, $value, $method, $reference, $key): string {
            $this->wallet($studentId, true);
            $receipt = $this->finance->recordCounterSale(new CounterSaleRequest(
                $branch, $value, $this->clock->currency(), $method, $reference, ['ar' => 'شحن رصيد المقصف', 'en' => 'Canteen top-up'], $studentId, 'canteen-deposit:'.substr(hash('sha256', "{$studentId}:{$key}"), 0, 48),
            ));
            if (! TenantDB::table('addon_canteen_top_up')->where('counter_sale_id', $receipt->id)->exists()) {
                $id = (string) Str::uuid7();
                TenantDB::insert('addon_canteen_top_up', [
                    'id' => $id, 'student_id' => $studentId, 'amount_minor' => $value, 'counter_sale_id' => $receipt->id, 'status' => 'CREDITED',
                    'created_at' => Instant::toDb($this->clock->now()), 'created_by' => $this->context->require()->requireUser(),
                ]);
                $this->post($studentId, 'TOP_UP', $value, null, $id, []);
                $this->audit->record('canteen.deposit', 'CanteenTopUp', $id, after: ['amount' => $value, 'receipt' => $receipt->number]);
            }

            return $receipt->number;
        });

        return ['receiptNumber' => $number, 'wallet' => $this->view($studentId)];
    }

    /** Brings the wallet in line with a top-up invoice after a payment or a refund: it holds what is really paid. Runs inside the caller's transaction. */
    public function invoiceChanged(string $invoiceId): void
    {
        $t = TenantDB::table('addon_canteen_top_up')->where('invoice_id', $invoiceId)->first(['id', 'student_id', 'amount_minor']);
        if ($t === null) {
            return;
        }
        $this->wallet((string) $t->student_id, true);
        $credited = (int) TenantDB::table('addon_canteen_entry')->where('top_up_id', $t->id)->sum('amount_minor');
        $total = (int) $t->amount_minor;
        $paid = min($total, $this->finance->paidMinor($invoiceId));
        // A first credit waits for the whole amount; after that a refund takes back exactly what was returned.
        $target = $this->finance->isPaid($invoiceId) ? $total : min($credited, $paid);
        if ($target === $credited) {
            return;
        }
        $this->post((string) $t->student_id, $target > $credited ? 'TOP_UP' : 'REVERSAL', $target - $credited, null, (string) $t->id, []);
        TenantDB::table('addon_canteen_top_up')->where('id', $t->id)->update(['status' => $target > 0 ? 'CREDITED' : 'REVERSED']);
    }

    /** Cancels top-ups nobody paid for three days, so a family is never reminded of one it gave up on. */
    public function sweep(): int
    {
        $n = 0;
        $cutoff = Instant::toDb($this->clock->now()->subDays(3));
        foreach (TenantDB::table('addon_canteen_top_up')->where('status', 'PENDING')->where('created_at', '<', $cutoff)->get(['id', 'student_id', 'invoice_id'])->all() as $t) {
            $n += TenantDB::transaction(function () use ($t): int {
                $this->wallet((string) $t->student_id, true);

                return $this->finance->cancelCharge((string) $t->invoice_id, 'Top-up not paid')
                    ? TenantDB::table('addon_canteen_top_up')->where('id', $t->id)->where('status', 'PENDING')->update(['status' => 'CANCELLED'])
                    : 0;
            });
        }

        return $n;
    }

    /** @return array{balance: int, limit: int|null, blocked: list<string>} */
    private function wallet(string $studentId, bool $lock): array
    {
        if ($lock) {
            TenantDB::insertOrIgnore('addon_canteen_wallet', ['student_id' => $studentId, 'currency' => $this->clock->currency(), 'blocked_product_ids' => '[]']);
        }
        $q = TenantDB::table('addon_canteen_wallet')->where('student_id', $studentId);
        $w = ($lock ? $q->lockForUpdate() : $q)->first();
        if ($w === null) {
            return ['balance' => 0, 'limit' => null, 'blocked' => []];
        }
        $blocked = json_decode((string) $w->blocked_product_ids, true);

        return [
            'balance' => (int) $w->balance_minor, 'limit' => $w->daily_limit_minor === null ? null : (int) $w->daily_limit_minor,
            'blocked' => is_array($blocked) ? array_values(array_map(strval(...), $blocked)) : [],
        ];
    }

    /**
     * Adds an entry to a wallet the caller has locked.
     *
     * @param  list<string>  $items
     */
    private function post(string $studentId, string $kind, int $amount, ?string $sale, ?string $topUp, array $items): void
    {
        TenantDB::insert('addon_canteen_entry', [
            'id' => (string) Str::uuid7(), 'student_id' => $studentId, 'kind' => $kind, 'amount_minor' => $amount, 'sale_id' => $sale, 'top_up_id' => $topUp,
            'items' => json_encode($items, JSON_UNESCAPED_UNICODE), 'at' => Instant::toDb($this->clock->now()), 'by_user' => $this->context->require()->userId,
        ]);
        TenantDB::table('addon_canteen_wallet')->where('student_id', $studentId)->increment('balance_minor', $amount);
    }

    private function spentToday(string $studentId): int
    {
        $start = CarbonImmutable::parse($this->clock->today()->toDateString(), $this->clock->zone())->utc();

        return -(int) TenantDB::table('addon_canteen_entry')->where('student_id', $studentId)->whereNotNull('sale_id')->where('at', '>=', Instant::toDb($start))->sum('amount_minor');
    }

    /** @return Wallet */
    private function view(string $studentId): array
    {
        $w = $this->wallet($studentId, false);
        $c = $this->clock->currency();
        $recent = array_values(array_map(static function (stdClass $e) use ($c): array {
            $items = json_decode((string) $e->items, true);

            return [
                'at' => Instant::toJson(Instant::fromDb((string) $e->at)), 'kind' => (string) $e->kind, 'total' => self::money((int) $e->amount_minor, $c),
                'items' => is_array($items) ? array_values(array_map(strval(...), $items)) : [],
            ];
        }, TenantDB::table('addon_canteen_entry')->where('student_id', $studentId)->orderByDesc('at')->orderByDesc('id')->limit(30)->get()->all()));
        $pending = TenantDB::table('addon_canteen_top_up')->where('student_id', $studentId)->where('status', 'PENDING')->value('invoice_id');

        return [
            'studentId' => $studentId, 'studentName' => $this->access->names([$studentId])[$studentId] ?? null, 'balance' => self::money($w['balance'], $c),
            'dailyLimit' => $w['limit'] === null ? null : self::money($w['limit'], $c), 'spentToday' => self::money($this->spentToday($studentId), $c),
            'allergies' => $this->people->allergies($studentId), 'blockedProductIds' => $w['blocked'], 'recent' => $recent, 'pendingInvoiceId' => $pending === null ? null : (string) $pending,
        ];
    }

    /** Once a day at most, when the rest does not cover another purchase like this one. */
    private function lowBalance(string $studentId, string $name, int $balance): void
    {
        $users = $this->people->guardianUsers([$studentId])[$studentId] ?? [];
        if ($users === []) {
            return;
        }
        $this->notifications->notify(new NotificationRequest(
            $users, 'canteen.low-balance', NotificationCategory::System,
            ['student.name' => $name, 'balance' => (string) new Money($balance, CurrencyCode::of($this->clock->currency()))],
            "canteen-low:{$studentId}:{$this->clock->today()->toDateString()}", "taallam://canteen/{$studentId}",
        ));
    }

    /** @param  array{amountMinor: int, currency: string}  $a */
    private function amount(array $a): int
    {
        $c = $this->clock->currency();
        if ($a['currency'] !== $c || $a['amountMinor'] < 1 || $a['amountMinor'] > 10_000_000) {
            throw new DomainProblem('invalid-amount', "Enter an amount in {$c}");
        }

        return $a['amountMinor'];
    }

    /** @return array{amountMinor: int, currency: string} */
    private static function money(int $minor, string $currency): array
    {
        return ['amountMinor' => $minor, 'currency' => $currency];
    }
}
