<?php

declare(strict_types=1);

namespace App\Modules\Attendance;

use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;

/** Public interface of the attendance module (M8/M9) for payroll and teacher evaluation (Kotlin `AttendanceApi`). Dates are inclusive. */
final readonly class AttendanceApi
{
    /**
     * Attendance sessions each teacher (staff id) took in the range: the delivered-session count for per-session pay.
     *
     * @return array<string, int>
     */
    public function sessionsTaught(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_map(intval(...), TenantDB::table('attendance_session')->whereNull('deleted_at')->whereNotNull('teacher_id')
            ->whereBetween('on_date', [$from->toDateString(), $to->toDateString()])->groupBy('teacher_id')->selectRaw('teacher_id, count(*) as n')->pluck('n', 'teacher_id')->all());
    }

    /**
     * The days each staff member was recorded ABSENT in the range (ON_LEAVE is paid and not included).
     *
     * @return array<string, list<string>> staff id => dates (yyyy-MM-dd)
     */
    public function staffAbsences(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $out = [];
        $rows = TenantDB::table('attendance_staff_attendance')->whereNull('deleted_at')->where('status', 'ABSENT')
            ->whereBetween('on_date', [$from->toDateString(), $to->toDateString()])->oldest('on_date')->get(['staff_id', 'on_date']);
        foreach ($rows as $r) {
            $out[(string) $r->staff_id][] = substr((string) $r->on_date, 0, 10);
        }

        return array_map(static fn (array $d): array => array_values(array_unique($d)), $out);
    }

    /**
     * Recorded days per status (PRESENT, LATE, ABSENT, ON_LEAVE) of one staff member in the range (teacher punctuality).
     *
     * @return array<string, int>
     */
    public function staffStatusCounts(string $staffId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_map(intval(...), TenantDB::table('attendance_staff_attendance')->whereNull('deleted_at')->where('staff_id', $staffId)
            ->whereBetween('on_date', [$from->toDateString(), $to->toDateString()])->groupBy('status')->selectRaw('status, count(*) as n')->pluck('n', 'status')->all());
    }
}
