<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Sync;

use App\Modules\Attendance\Http\Controllers\AttendanceController;
use App\Modules\Attendance\Records\AttendanceService;
use App\Platform\Http\Binding;
use App\Platform\Sync\SyncOpCommand;
use App\Platform\Sync\SyncOpHandler;
use App\Platform\Sync\SyncOutcome;

/** Offline `staff.check`: the signed-in staff member's own check-in or check-out at the recorded time. */
final readonly class StaffCheckSyncOp implements SyncOpHandler
{
    public function __construct(private AttendanceService $attendance) {}

    public function type(): string
    {
        return 'staff.check';
    }

    public function permission(): string
    {
        return 'attendance:staff:check';
    }

    public function apply(SyncOpCommand $op): SyncOutcome
    {
        $c = Binding::object($op->payload);
        $direction = Binding::enum($c['direction'] ?? null, AttendanceService::DIRECTIONS);

        return SyncOutcome::applied(AttendanceController::staffRow(
            $this->attendance->staffCheck(null, $direction, Binding::optionalInstant($c['at'] ?? null) ?? $op->createdAt, null),
        ));
    }
}
