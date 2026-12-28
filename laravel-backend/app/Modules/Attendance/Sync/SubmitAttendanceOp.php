<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Sync;

use App\Modules\Attendance\Http\Controllers\AttendanceController;
use App\Modules\Attendance\Records\AttendanceService;
use App\Platform\Sync\SyncOpCommand;
use App\Platform\Sync\SyncOpHandler;
use App\Platform\Sync\SyncOutcome;

/** Offline `attendance.submit`: a whole session; per record the newest takenAt wins (op createdAt when absent). */
final readonly class SubmitAttendanceOp implements SyncOpHandler
{
    public function __construct(private AttendanceService $attendance) {}

    public function type(): string
    {
        return 'attendance.submit';
    }

    public function permission(): string
    {
        return 'attendance:record:create';
    }

    public function apply(SyncOpCommand $op): SyncOutcome
    {
        $session = $this->attendance->submit(AttendanceController::sessionInput($op->payload), 'MANUAL', $op->createdAt);

        return SyncOutcome::applied(AttendanceController::session($session, $this->attendance->recordsOf($session->id)));
    }
}
