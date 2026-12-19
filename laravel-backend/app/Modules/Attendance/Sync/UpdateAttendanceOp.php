<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Sync;

use App\Modules\Attendance\Http\Controllers\AttendanceController;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Records\AttendanceService;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Sync\SyncOpCommand;
use App\Platform\Sync\SyncOpHandler;
use App\Platform\Sync\SyncOutcome;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;

/**
 * Offline `attendance.update`: last writer by takenAt wins. An older edit, or any teacher edit of a record an
 * administrator corrected (locked), comes back as CONFLICT with the server's record.
 */
final readonly class UpdateAttendanceOp implements SyncOpHandler
{
    public function __construct(private AttendanceService $attendance, private TenantContext $context) {}

    public function type(): string
    {
        return 'attendance.update';
    }

    public function permission(): string
    {
        return 'attendance:record:update';
    }

    public function apply(SyncOpCommand $op): SyncOutcome
    {
        $u = Binding::object($op->payload);
        $recordId = Binding::uuid($u['recordId'] ?? null);
        $status = ($u['status'] ?? null) === null ? null : Binding::enum($u['status'], AttendanceService::STATUSES);
        $minutesLate = Binding::optionalInt($u['minutesLate'] ?? null);
        $reason = Binding::optionalString($u['excuseReason'] ?? null);
        $takenAt = Binding::optionalInstant($u['takenAt'] ?? null) ?? $op->createdAt;
        $current = AttendanceRecord::query()->find($recordId) ?? throw new NotFoundProblem('AttendanceRecord', $recordId);
        $admin = in_array($this->context->require()->scope->kind, [AccessScope::TENANT, AccessScope::PLATFORM, AccessScope::BRANCHES, AccessScope::DEPARTMENT], true);
        if (($current->locked && ! $admin) || $takenAt->lt($current->taken_at)) {
            return SyncOutcome::conflict(AttendanceController::record($current));
        }
        if ($status === null && $minutesLate === null && $reason === null) {
            throw new DomainProblem('empty-update', 'Nothing to change');
        }

        return SyncOutcome::applied(AttendanceController::record(
            $this->attendance->update($recordId, ['status' => $status, 'minutesLate' => $minutesLate, 'excuseReason' => $reason], null, $takenAt),
        ));
    }
}
