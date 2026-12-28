<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers;

use App\Modules\Booking\Bookings\BookingService;
use App\Modules\Booking\Learners\LearnerService;
use App\Modules\Booking\Offerings\OfferingService;
use App\Modules\Booking\Settlements\SettlementService;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\MalformedBodyProblem;
use App\Platform\Qr\QrImage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** M26 tutoring endpoints (Kotlin `TutoringController`). */
final readonly class TutoringController
{
    public const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(
        private OfferingService $offerings,
        private BookingService $bookings,
        private LearnerService $learners,
        private SettlementService $settlements,
    ) {}

    public function offerings(): JsonResponse
    {
        return self::json($this->offerings->list());
    }

    public function create(Request $request): JsonResponse
    {
        return self::json($this->offerings->create(self::offeringBody($request)), 201);
    }

    public function offering(string $id): JsonResponse
    {
        return self::json($this->offerings->get(Binding::uuid($id)));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return self::json($this->offerings->update(Binding::uuid($id), self::offeringBody($request), $this->bookings->promote(...)));
    }

    public function schedule(Request $request, string $id): JsonResponse
    {
        $list = array_map(static function (mixed $s): array {
            $s = Binding::object($s);
            if (! isset($s['startsAt'], $s['endsAt'])) {
                throw new MalformedBodyProblem;
            }

            return [
                'startsAt' => Binding::instant($s['startsAt']), 'endsAt' => Binding::instant($s['endsAt']), 'roomId' => Binding::optionalUuid($s['roomId'] ?? null),
                'onlineUrl' => Binding::optionalString($s['onlineUrl'] ?? null),
            ];
        }, Binding::list($request->json()->all()));

        return self::json($this->offerings->schedule(Binding::uuid($id), $list), 201);
    }

    public function cancelSession(string $id): JsonResponse
    {
        return self::json($this->bookings->cancelSession(Binding::uuid($id)));
    }

    public function bookings(Request $request): JsonResponse
    {
        $session = self::query($request, 'sessionId');
        $mine = self::query($request, 'mine');
        if ($mine !== null && ! in_array($mine, ['true', 'false'], true)) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->bookings->list($session === null ? null : Binding::uuid($session), $mine === null ? null : $mine === 'true'));
    }

    public function book(Request $request): JsonResponse
    {
        $b = self::body($request);
        if (! isset($b['sessionId'])) {
            throw new MalformedBodyProblem;
        }
        $key = $request->header('Idempotency-Key');

        return self::json($this->bookings->book([
            'sessionId' => Binding::uuid($b['sessionId']), 'offeringId' => Binding::optionalUuid($b['offeringId'] ?? null),
            'learnerId' => Binding::optionalUuid($b['learnerId'] ?? null), 'payAt' => Binding::optionalString($b['payAt'] ?? null),
        ], is_string($key) ? $key : null), 201);
    }

    public function booking(string $id): JsonResponse
    {
        return self::json($this->bookings->get(Binding::uuid($id)));
    }

    /** The check-in code as a black-on-white PNG, for clients that have no QR encoder of their own. */
    public function code(string $id): Response
    {
        $payload = $this->bookings->get(Binding::uuid($id))['checkInQr'] ?? null;
        if (! is_string($payload)) {
            throw new DomainProblem('no-code', 'There is a check-in code only while the seat is confirmed');
        }

        return response(QrImage::png($payload, 480, 4), 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, no-store']);
    }

    public function cancel(string $id): JsonResponse
    {
        return self::json($this->bookings->cancel(Binding::uuid($id)));
    }

    public function checkIn(Request $request): JsonResponse
    {
        $b = self::body($request);

        return self::json($this->bookings->checkIn(Binding::optionalUuid($b['bookingId'] ?? null), Binding::optionalString($b['qrPayload'] ?? null)));
    }

    public function me(): JsonResponse
    {
        return self::json($this->learners->profile());
    }

    public function consent(Request $request): JsonResponse
    {
        $b = self::body($request);
        if (! isset($b['code'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->learners->confirmConsent(Binding::string($b['code'])));
    }

    public function resend(): JsonResponse
    {
        return self::json($this->learners->resendConsent());
    }

    public function settlements(Request $request): JsonResponse
    {
        $teacher = self::query($request, 'teacherId');

        return self::json($this->settlements->list(self::query($request, 'period'), $teacher === null ? null : Binding::uuid($teacher)));
    }

    public function generate(Request $request): JsonResponse
    {
        $period = self::body($request)['period'] ?? '';
        $job = $this->settlements->start(is_string($period) ? $period : '');

        return response()->json($job, 202, [], self::JSON)->header('Location', "/api/v1/jobs/{$job->id}");
    }

    public function settlementStatus(Request $request, string $id): JsonResponse
    {
        $b = self::body($request);
        if (! isset($b['status'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->settlements->setStatus(Binding::uuid($id), Binding::string($b['status'])));
    }

    /**
     * @return array{branchId: string, subjectId: string, gradeNodeId: string|null, teacherId: string, title: array{ar: string, en: string|null},
     *     description: array{ar: string, en: string|null}|null, pricing: string, price: array{amountMinor: int, currency: string}, capacity: int, teacherSharePct: float|null,
     *     openToExternal: bool|null, cancellationPolicy: array{fullRefundHoursBefore: int|null, partialRefundHoursBefore: int|null, partialRefundPct: float|null}|null, status: string|null}
     */
    private static function offeringBody(Request $request): array
    {
        $b = self::body($request);
        if (! isset($b['branchId'], $b['subjectId'], $b['teacherId'], $b['title'], $b['pricing'], $b['price'], $b['capacity'])) {
            throw new MalformedBodyProblem;
        }
        $price = Binding::object($b['price']);
        if (! isset($price['amountMinor'], $price['currency'])) {
            throw new MalformedBodyProblem;
        }
        $policy = isset($b['cancellationPolicy']) ? Binding::object($b['cancellationPolicy']) : null;

        return [
            'branchId' => Binding::uuid($b['branchId']), 'subjectId' => Binding::uuid($b['subjectId']), 'gradeNodeId' => Binding::optionalUuid($b['gradeNodeId'] ?? null),
            'teacherId' => Binding::uuid($b['teacherId']), 'title' => Binding::text($b['title']), 'description' => Binding::optionalText($b['description'] ?? null),
            'pricing' => Binding::string($b['pricing']), 'price' => ['amountMinor' => Binding::int($price['amountMinor']), 'currency' => Binding::string($price['currency'])],
            'capacity' => Binding::int($b['capacity']), 'teacherSharePct' => self::number($b['teacherSharePct'] ?? null),
            'openToExternal' => Binding::optionalBool($b['openToExternal'] ?? null),
            'cancellationPolicy' => $policy === null ? null : [
                'fullRefundHoursBefore' => Binding::optionalInt($policy['fullRefundHoursBefore'] ?? null),
                'partialRefundHoursBefore' => Binding::optionalInt($policy['partialRefundHoursBefore'] ?? null),
                'partialRefundPct' => self::number($policy['partialRefundPct'] ?? null),
            ],
            'status' => Binding::optionalString($b['status'] ?? null),
        ];
    }

    private static function number(mixed $v): ?float
    {
        if ($v === null) {
            return null;
        }
        if (! is_int($v) && ! is_float($v)) {
            throw new MalformedBodyProblem;
        }

        return (float) $v;
    }

    /** @return array<string, mixed> */
    private static function body(Request $request): array
    {
        return Binding::object($request->json()->all());
    }

    private static function query(Request $request, string $name): ?string
    {
        $v = $request->query($name);

        return is_string($v) ? $v : null;
    }

    private static function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], self::JSON);
    }
}
