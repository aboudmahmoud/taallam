<?php

declare(strict_types=1);

namespace App\Modules\Finance\Http\Controllers;

use App\Modules\Finance\Consumers\ReceiptNotifier;
use App\Modules\Finance\Payments\PaymentService;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Collection, receipts, reversals and cashier shifts (Kotlin `FinanceController`, payments half). */
final readonly class PaymentsController
{
    public function __construct(private PaymentService $payments, private ReceiptNotifier $notifier) {}

    /** @return array{items: list<array<string, mixed>>, nextCursor: string|null} */
    public function index(Request $request): array
    {
        $cursor = $request->query('cursor');

        return $this->payments->list(
            Binding::optionalUuid($request->query('studentId')), Binding::optionalUuid($request->query('shiftId')), Binding::optionalDate($request->query('from')),
            Binding::optionalDate($request->query('to')), is_string($cursor) ? $cursor : null, Binding::optionalInt($request->query('limit')),
        );
    }

    public function record(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        $allocations = $b['allocations'] ?? null;

        return response()->json($this->payments->record([
            'studentId' => Binding::uuid($b['studentId'] ?? null), 'method' => Binding::enum($b['method'] ?? null, PaymentService::METHODS),
            'amount' => FeesController::money($b['amount'] ?? null), 'payerGuardianId' => Binding::optionalUuid($b['payerGuardianId'] ?? null),
            'shiftId' => Binding::optionalUuid($b['shiftId'] ?? null), 'reference' => Binding::optionalString($b['reference'] ?? null),
            'allocations' => $allocations === null ? null : array_map(static function (mixed $a): array {
                $a = Binding::object($a);

                return ['invoiceId' => Binding::uuid($a['invoiceId'] ?? null), 'amount' => FeesController::money($a['amount'] ?? null)];
            }, Binding::list($allocations)),
            'offlineReceiptNumber' => Binding::optionalString($b['offlineReceiptNumber'] ?? null), 'collectedAt' => Binding::optionalInstant($b['collectedAt'] ?? null),
        ], $request->headers->get('Idempotency-Key')), 201);
    }

    public function requestReversal(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        $amount = $b['amount'] ?? null;

        return response()->json($this->payments->requestReversal(
            Binding::uuid($id), Binding::enum($b['kind'] ?? null, PaymentService::REVERSAL_KINDS), $amount === null ? null : FeesController::money($amount),
            Binding::string($b['reason'] ?? null),
        ), 201);
    }

    /** @return list<array<string, mixed>> */
    public function reversals(Request $request): array
    {
        $status = $request->query('status');

        return $this->payments->listReversals($status === null ? null : Binding::enum($status, PaymentService::REVERSAL_STATUSES));
    }

    /** @return array<string, mixed> */
    public function reviewReversal(Request $request, string $id): array
    {
        $b = Binding::object($request->json()->all());

        return $this->payments->reviewReversal(Binding::uuid($id), Binding::string($b['decision'] ?? null), Binding::optionalString($b['comment'] ?? null));
    }

    public function sendReceipt(string $id): JsonResponse
    {
        return response()->json($this->notifier->resend(Binding::uuid($id)), 202);
    }

    public function reserveBlock(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return response()->json($this->payments->reserveBlock(Binding::uuid($b['shiftId'] ?? null), Binding::string($b['deviceId'] ?? null), Binding::int($b['size'] ?? null)), 201);
    }

    /** @return list<array<string, mixed>> */
    public function shifts(Request $request): array
    {
        return $this->payments->listShifts(Binding::optionalDate($request->query('from')), Binding::optionalDate($request->query('to')), Binding::optionalUuid($request->query('branchId')));
    }

    public function openShift(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return response()->json($this->payments->openShiftFor(Binding::uuid($b['branchId'] ?? null), FeesController::money($b['openingFloat'] ?? null)), 201);
    }

    /** @return array<string, mixed> */
    public function closeShift(Request $request, string $id): array
    {
        $b = Binding::object($request->json()->all());

        return $this->payments->closeShift(Binding::uuid($id), array_map(static function (mixed $d): array {
            $d = Binding::object($d);
            $value = $d['valueMinor'] ?? null;
            if (! is_int($value)) {
                throw new MalformedBodyProblem;
            }

            return ['valueMinor' => $value, 'count' => Binding::int($d['count'] ?? null)];
        }, Binding::list($b['denominations'] ?? null)), Binding::optionalString($b['note'] ?? null));
    }
}
