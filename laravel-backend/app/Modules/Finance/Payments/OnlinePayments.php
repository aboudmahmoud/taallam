<?php

declare(strict_types=1);

namespace App\Modules\Finance\Payments;

use App\Modules\Finance\Billing\Billing;
use App\Modules\Finance\Gateways\CheckoutRequest;
use App\Modules\Finance\Gateways\GatewayException;
use App\Modules\Finance\Gateways\GatewayNotification;
use App\Modules\Finance\Gateways\PayerInfo;
use App\Modules\Finance\Gateways\PaymentGateway;
use App\Modules\Finance\Gateways\PaymentGateways;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Support\FinanceAccess;
use App\Modules\Finance\Support\FinanceCalendar;
use App\Modules\Identity\IdentityApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\DirectoryLookup;
use App\Platform\Tenancy\SystemAccess;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Online payment by guardians (Kotlin `OnlinePayments`, R20.3): a PENDING payment until the gateway's signed notification
 * posts it.
 *
 * @phpstan-type OnlineInput array{invoiceIds: list<string>, amount: array{amountMinor: int, currency: string}|null, gateway: string, method: string|null, returnUrl: string}
 */
final readonly class OnlinePayments
{
    public function __construct(
        private PaymentGateways $gateways,
        private PaymentService $service,
        private FinanceAccess $access,
        private FinanceCalendar $calendar,
        private IdentityApi $identity,
        private SystemAccess $system,
        private TenantContext $context,
        private AuditTrail $audit,
    ) {}

    /**
     * The gateways this deployment has credentials for, so apps offer only what can work.
     *
     * @return list<array{key: string, methods: list<string>}>
     */
    public function gateways(): array
    {
        return array_map(static function (PaymentGateway $g): array {
            $methods = $g->methods();
            sort($methods, SORT_STRING);

            return ['key' => $g->key(), 'methods' => $methods];
        }, $this->gateways->all());
    }

    /**
     * @param  OnlineInput  $b
     * @return array{paymentId: string, redirectUrl: string|null, referenceCode: string|null, expiresAt: string}
     */
    public function start(array $b, ?string $idempotencyKey): array
    {
        $key = $idempotencyKey === null ? '' : trim($idempotencyKey);
        if ($key === '') {
            throw new DomainProblem('idempotency-key-required', 'Send an Idempotency-Key header');
        }
        $existing = Payment::query()->where('idempotency_key', $key)->first();
        if ($existing !== null) {
            if ($existing->method !== 'ONLINE' && $existing->method !== 'KIOSK') {
                throw new ConflictProblem('idempotency-key-reused', 'This Idempotency-Key was used for another payment');
            }

            return self::session($existing->id, $existing->checkout_url, $existing->reference, $existing->checkout_expires_at ?? $this->calendar->now());
        }
        $gateway = $this->gateways->find($b['gateway']) ?? throw new DomainProblem('gateway-unavailable', "Gateway {$b['gateway']} is not enabled", ['available' => $this->gateways->keys()]);
        $method = $b['method'] ?? 'CARD';
        if (! in_array($method, ['CARD', 'WALLET', 'KIOSK'], true)) {
            throw new DomainProblem('invalid-method', "Unknown method {$method}");
        }
        $return = $b['returnUrl'];
        if (! str_starts_with($return, 'https://') && ! str_starts_with($return, 'http://localhost') && ! str_starts_with($return, 'taallam://')) {
            throw new DomainProblem('invalid-return-url', 'returnUrl must be https');
        }
        if ($b['invoiceIds'] === []) {
            throw new DomainProblem('invoices-required', 'Choose at least one invoice');
        }
        $ids = array_values(array_unique($b['invoiceIds']));
        $list = Invoice::query()->whereIn('id', $ids)->get()->all();
        if (count($list) !== count($ids)) {
            $found = array_map(static fn (Invoice $i): string => $i->id, $list);
            throw new NotFoundProblem('Invoice', array_values(array_diff($ids, $found))[0]);
        }
        $students = array_values(array_unique(array_map(static fn (Invoice $i): string => $i->student_id, $list)));
        if (count($students) !== 1) {
            throw new DomainProblem('one-student', "Pay one student's invoices at a time");
        }
        $studentId = $students[0];
        $branch = $this->access->requireStudent($studentId);
        $currencies = array_values(array_unique(array_map(static fn (Invoice $i): string => $i->currency, $list)));
        if (count($currencies) !== 1) {
            throw new DomainProblem('currency-mismatch', 'Invoices use different currencies');
        }
        $currency = $currencies[0];
        $outstanding = array_sum(array_map(static fn (Invoice $i): int => in_array($i->status, Billing::UNPAID, true) ? Billing::balance($i) : 0, $list));
        $amount = $b['amount']['amountMinor'] ?? $outstanding;
        if ($amount <= 0 || $amount > $outstanding || ($b['amount'] !== null && $b['amount']['currency'] !== $currency)) {
            throw new DomainProblem('invalid-amount', 'The amount must be positive and at most the outstanding balance', ['outstanding' => Billing::money($outstanding, $currency)]);
        }
        $user = $this->context->require()->requireUser();
        $now = $this->calendar->now();
        $expires = $method === 'KIOSK' ? $now->addDays(3) : $now->addMinutes(30);
        usort($list, static fn (Invoice $a, Invoice $c): int => $a->due_on <=> $c->due_on);
        $payment = TenantDB::transaction(function () use ($studentId, $branch, $method, $amount, $currency, $now, $key, $gateway, $list, $expires): Payment {
            $p = Payment::query()->create([
                'student_id' => $studentId, 'branch_id' => $branch, 'method' => $method === 'KIOSK' ? 'KIOSK' : 'ONLINE', 'amount_minor' => $amount, 'currency' => $currency,
                'collected_at' => $now, 'idempotency_key' => $key, 'status' => 'PENDING', 'refunded_minor' => 0, 'gateway' => $gateway->key(),
                'invoice_ids' => array_map(static fn (Invoice $i): string => $i->id, $list), 'checkout_expires_at' => $expires,
            ]);
            TenantDB::insert('finance_gateway_checkout', [
                'merchant_ref' => str_replace('-', '', $p->id), 'gateway' => $gateway->key(), 'payment_id' => $p->id, 'created_at' => Instant::toDb($now),
            ]);

            return $p;
        });
        $contact = $this->identity->contacts([$user])[$user] ?? null;
        $base = rtrim((string) config('taallam.finance.public_base_url', 'http://localhost:8080'), '/');
        try {
            $session = $gateway->checkout(new CheckoutRequest(
                str_replace('-', '', $payment->id), $amount, $currency, $method, $return, "{$base}/api/v1/payments/webhooks/{$gateway->key()}",
                new PayerInfo($contact->displayName ?? 'Guardian', $contact?->phone, $contact?->email), "Ta'allam fees", $expires,
            ));
        } catch (GatewayException) {
            throw new DomainProblem('gateway-error', 'The payment gateway is not available now; try again later');
        } catch (ConnectionException $e) {
            Log::warning("Gateway {$gateway->key()} unreachable", ['exception' => $e->getMessage()]);
            throw new DomainProblem('gateway-error', 'The payment gateway is not available now; try again later');
        }
        $payment->checkout_url = $session->redirectUrl;
        $payment->reference = $session->referenceCode;
        $payment->save();
        $this->audit->record('finance.payment.online-start', 'Payment', $payment->id, after: ['gateway' => $gateway->key(), 'amount' => $amount]);

        return self::session($payment->id, $session->redirectUrl, $session->referenceCode, $expires);
    }

    /**
     * Handles a gateway notification: verifies the signature (false → 401), routes it to its tenant, ignores redelivery and
     * posts the payment once. Returns false only for a bad signature or an unknown gateway.
     *
     * @param  array<string, string>  $query
     * @param  array<string, string>  $headers
     */
    public function webhook(string $gatewayKey, string $body, array $query, array $headers): bool
    {
        $gateway = $this->gateways->find($gatewayKey);
        $n = $gateway?->verify($body, $query, $headers);
        if ($gateway === null || ! $n instanceof GatewayNotification) {
            return false;
        }
        $route = DirectoryLookup::byKey('finance_gateway_checkout', $n->merchantRef)->where('gateway', $gateway->key())->first(['tenant_id', 'payment_id']);
        if ($route === null) {
            Log::warning("Gateway {$gateway->key()} notification for unknown reference");

            return true;
        }
        $tenantId = (string) $route->tenant_id;
        $paymentId = (string) $route->payment_id;
        $this->system->asSystem($tenantId, "{$gateway->key()} payment notification", fn () => TenantDB::transaction(function () use ($gateway, $n, $paymentId): void {
            $first = TenantDB::insertOrIgnore('finance_gateway_event', [
                'id' => (string) Str::uuid7(), 'gateway' => $gateway->key(), 'event_key' => $n->eventKey, 'payment_id' => $paymentId,
                'received_at' => Instant::toDb($this->calendar->now()),
            ]) === 1;
            if ($first) {
                $this->apply($paymentId, $n, $gateway->key());
            }
        }));

        return true;
    }

    private function apply(string $paymentId, GatewayNotification $n, string $gatewayKey): void
    {
        $p = Payment::query()->whereKey($paymentId)->lockForUpdate()->first();
        if ($p === null || $n->pending || in_array($p->status, ['POSTED', 'PARTIALLY_REFUNDED', 'REVERSED'], true)) {
            return;
        }
        if (! $n->success) {
            $p->status = 'FAILED';
            $p->gateway_txn_id ??= $n->transactionId;
            $p->save();

            return;
        }
        if ($n->amountMinor !== $p->amount_minor || ($n->currency !== null && $n->currency !== $p->currency)) {
            Log::error("Gateway {$gatewayKey} paid {$n->amountMinor} {$n->currency} for payment {$p->id} of {$p->amount_minor} {$p->currency}");
            $this->audit->record('finance.payment.amount-mismatch', 'Payment', $p->id, after: ['paid' => $n->amountMinor, 'expected' => $p->amount_minor]);
            $p->status = 'FAILED';
            $p->save();

            return;
        }
        $p->gateway_txn_id = $n->transactionId;
        /** @var list<string> $order */
        $order = $p->invoice_ids;
        $open = array_values(array_filter(
            Invoice::query()->where('student_id', $p->student_id)->whereIn('status', Billing::UNPAID)->oldest('due_on')->oldest()->lockForUpdate()->get()->all(),
            static fn (Invoice $i): bool => $i->currency === $p->currency && Billing::balance($i) > 0,
        ));
        $rank = static function (Invoice $i) use ($order): int {
            $at = array_search($i->id, $order, true);

            return $at === false ? PHP_INT_MAX : $at;
        };
        usort($open, static fn (Invoice $a, Invoice $b): int => $rank($a) <=> $rank($b));
        $left = $p->amount_minor;
        $plan = [];
        foreach ($open as $inv) {
            if ($left === 0) {
                break;
            }
            $take = min($left, Billing::balance($inv));
            $left -= $take;
            $plan[] = [$inv, $take];
        }
        $this->service->post($p, $plan, null, null);
        $this->audit->record('finance.payment.online-posted', 'Payment', $p->id, after: ['gateway' => $gatewayKey, 'unallocated' => $left]);
    }

    /** PENDING checkouts a day past their expiry are marked FAILED (a late notification can still post them). */
    public function expireStale(CarbonImmutable $now): int
    {
        return Payment::query()->where('status', 'PENDING')->where('checkout_expires_at', '<', Instant::toDb($now->subDay()))
            ->update(['status' => 'FAILED', 'updated_at' => Instant::toDb($now)]);
    }

    /** @return array{paymentId: string, redirectUrl: string|null, referenceCode: string|null, expiresAt: string} */
    private static function session(string $id, ?string $redirect, ?string $reference, CarbonImmutable $expires): array
    {
        return ['paymentId' => $id, 'redirectUrl' => $redirect, 'referenceCode' => $reference, 'expiresAt' => Instant::toJson($expires)];
    }
}
