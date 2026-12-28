<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Http\Controllers;

use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Attendance\Models\StaffAttendance;
use App\Modules\Attendance\Records\AttendanceService;
use App\Platform\Http\Binding;
use App\Platform\Time\Instant;
use App\Platform\Versioning\Versioning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Class attendance, QR scans, excuses, summaries and staff attendance (Kotlin `AttendanceController`).
 *
 * @phpstan-import-type SessionInput from AttendanceService
 */
final readonly class AttendanceController
{
    public function __construct(private AttendanceService $service) {}

    /** @return list<array<string, mixed>> */
    public function sessions(Request $request): array
    {
        return array_map(static fn (array $s): array => self::session($s['session'], $s['records']), $this->service->list(
            Binding::optionalUuid($request->query('classId')), Binding::optionalDate($request->query('from')), Binding::optionalDate($request->query('to')),
        ));
    }

    public function submit(Request $request): JsonResponse
    {
        $session = $this->service->submit(self::sessionInput($request->json()->all()));

        return response()->json(self::session($session, $this->service->recordsOf($session->id)), 201);
    }

    /** @return array<string, mixed> */
    public function update(Request $request, string $id): array
    {
        $b = Binding::object($request->json()->all());

        return self::record($this->service->update(Binding::uuid($id), [
            'status' => ($b['status'] ?? null) === null ? null : Binding::enum($b['status'], AttendanceService::STATUSES),
            'minutesLate' => Binding::optionalInt($b['minutesLate'] ?? null), 'excuseReason' => Binding::optionalString($b['excuseReason'] ?? null),
        ], Versioning::expected($request)));
    }

    /** @return array<string, mixed> */
    public function scan(Request $request): array
    {
        $b = Binding::object($request->json()->all());

        return self::record($this->service->scan(
            Binding::string($b['qrPayload'] ?? null), Binding::instant($b['scannedAt'] ?? null),
            ($b['direction'] ?? null) === null ? null : Binding::enum($b['direction'], AttendanceService::DIRECTIONS),
        ));
    }

    public function excuse(Request $request): Response
    {
        $b = Binding::object($request->json()->all());
        $this->service->submitExcuse(
            Binding::uuid($b['studentId'] ?? null), Binding::date($b['from'] ?? null), Binding::date($b['to'] ?? null), Binding::string($b['reason'] ?? null),
            Binding::optionalUuid($b['documentFileId'] ?? null),
        );

        return new Response('', 201);
    }

    public function summary(Request $request): JsonResponse
    {
        return response()->json($this->service->summary(
            Binding::optionalUuid($request->query('studentId')), Binding::optionalUuid($request->query('classId')),
            Binding::optionalDate($request->query('from')), Binding::optionalDate($request->query('to')),
        ), 200, [], JSON_PRESERVE_ZERO_FRACTION);
    }

    /** @return list<array<string, mixed>> */
    public function staff(Request $request): array
    {
        return array_map(self::staffRow(...), $this->service->staffList(
            Binding::optionalDate($request->query('from')), Binding::optionalDate($request->query('to')), Binding::optionalUuid($request->query('branchId')),
        ));
    }

    /** @return array<string, mixed> */
    public function staffCheck(Request $request): array
    {
        $b = Binding::object($request->json()->all());

        return self::staffRow($this->service->staffCheck(
            Binding::optionalUuid($b['staffId'] ?? null), Binding::enum($b['direction'] ?? null, AttendanceService::DIRECTIONS),
            Binding::optionalInstant($b['at'] ?? null), Binding::optionalString($b['qrPayload'] ?? null),
        ));
    }

    /** @return SessionInput */
    public static function sessionInput(mixed $raw): array
    {
        $b = Binding::object($raw);
        Binding::optionalUuid($b['id'] ?? null);
        Binding::optionalInstant($b['submittedAt'] ?? null);

        return [
            'classSectionId' => Binding::uuid($b['classSectionId'] ?? null), 'onDate' => Binding::date($b['onDate'] ?? null),
            'periodNo' => Binding::optionalInt($b['periodNo'] ?? null), 'subjectId' => Binding::optionalUuid($b['subjectId'] ?? null),
            'mode' => Binding::enum($b['mode'] ?? null, AttendanceService::MODES),
            'records' => array_map(static function (mixed $raw): array {
                $r = Binding::object($raw);
                Binding::optionalUuid($r['id'] ?? null);

                return [
                    'studentId' => Binding::uuid($r['studentId'] ?? null), 'status' => Binding::enum($r['status'] ?? null, AttendanceService::STATUSES),
                    'minutesLate' => Binding::optionalInt($r['minutesLate'] ?? null), 'excuseReason' => Binding::optionalString($r['excuseReason'] ?? null),
                    'takenAt' => Binding::optionalInstant($r['takenAt'] ?? null),
                ];
            }, Binding::list($b['records'] ?? null)),
        ];
    }

    /**
     * @param  list<AttendanceRecord>  $records
     * @return array<string, mixed>
     */
    public static function session(AttendanceSession $s, array $records): array
    {
        return [
            'id' => $s->id, 'classSectionId' => $s->class_section_id, 'onDate' => $s->on_date->toDateString(), 'periodNo' => $s->period_no, 'subjectId' => $s->subject_id,
            'mode' => $s->mode, 'records' => array_map(self::record(...), $records), 'submittedAt' => Instant::toJson($s->submitted_at),
        ];
    }

    /** @return array<string, mixed> */
    public static function record(AttendanceRecord $r): array
    {
        return [
            'id' => $r->id, 'studentId' => $r->student_id, 'status' => $r->status, 'minutesLate' => $r->minutes_late, 'excuseReason' => $r->excuse_reason,
            'source' => $r->source, 'takenAt' => Instant::toJson($r->taken_at), 'version' => $r->currentVersion(),
        ];
    }

    /** @return array<string, mixed> */
    public static function staffRow(StaffAttendance $a): array
    {
        return [
            'id' => $a->id, 'staffId' => $a->staff_id, 'onDate' => $a->on_date->toDateString(),
            'checkIn' => $a->check_in === null ? null : Instant::toJson($a->check_in), 'checkOut' => $a->check_out === null ? null : Instant::toJson($a->check_out),
            'status' => $a->status,
        ];
    }
}
