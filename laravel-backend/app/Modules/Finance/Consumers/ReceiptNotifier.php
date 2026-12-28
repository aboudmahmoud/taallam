<?php

declare(strict_types=1);

namespace App\Modules\Finance\Consumers;

use App\Modules\Finance\Events\PaymentPosted;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\Receipt;
use App\Modules\Finance\Support\FinanceAccess;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\NotificationApi;
use App\Modules\People\PeopleApi;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Outbox\OutboxConsumer;
use App\Platform\Outbox\OutboxMessage;
use Brick\Math\BigDecimal;
use Illuminate\Support\Str;

/** Tells the student's guardians about each receipt (finance.payment-posted) and on request (Kotlin `ReceiptNotifier`). */
final readonly class ReceiptNotifier implements OutboxConsumer
{
    public function __construct(private PeopleApi $people, private NotificationApi $notifications, private FinanceAccess $access) {}

    public static function name(): string
    {
        return 'finance.receipt-notifier';
    }

    public static function eventTypes(): array
    {
        return [PaymentPosted::TYPE];
    }

    public function handle(OutboxMessage $message): void
    {
        $paymentId = $message->data()['paymentId'] ?? null;
        $receipt = is_string($paymentId) ? Receipt::query()->where('payment_id', $paymentId)->first() : null;
        if ($receipt !== null) {
            $this->send($receipt, "receipt:{$receipt->id}");
        }
    }

    /** @return array{queued: int} */
    public function resend(string $receiptId): array
    {
        $r = Receipt::query()->find($receiptId) ?? throw new NotFoundProblem('Receipt', $receiptId);
        $p = Payment::query()->findOrFail($r->payment_id);
        if (! $this->access->visible($p->student_id, $p->branch_id)) {
            throw new NotFoundProblem('Receipt', $receiptId);
        }

        return ['queued' => $this->send($r, "receipt:{$r->id}:".Str::uuid())];
    }

    private function send(Receipt $r, string $dedup): int
    {
        $p = Payment::query()->findOrFail($r->payment_id);
        $users = $this->people->guardianUsers([$p->student_id])[$p->student_id] ?? [];
        if ($users === []) {
            $external = $this->access->external($p->student_id)?->userId;
            $users = $external === null ? [] : [$external];
        }
        if ($users === []) {
            return 0;
        }

        return $this->notifications->notify(new NotificationRequest(
            $users, 'finance.receipt-issued', NotificationCategory::Finance,
            ['receiptNumber' => $r->number, 'amount' => (string) BigDecimal::ofUnscaledValue($p->amount_minor, 2), 'currency' => $p->currency],
            $dedup, "taallam://students/{$p->student_id}/fees",
        ));
    }
}
