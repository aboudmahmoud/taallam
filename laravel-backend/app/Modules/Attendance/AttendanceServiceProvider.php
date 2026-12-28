<?php

declare(strict_types=1);

namespace App\Modules\Attendance;

use App\Modules\Attendance\Consumers\AbsenceNotifier;
use App\Modules\Attendance\Reading\AttendanceDataset;
use App\Modules\Attendance\Sync\AttendanceSessionsSync;
use App\Modules\Attendance\Sync\RostersSync;
use App\Modules\Attendance\Sync\StaffCheckSyncOp;
use App\Modules\Attendance\Sync\SubmitAttendanceOp;
use App\Modules\Attendance\Sync\UpdateAttendanceOp;
use App\Platform\Outbox\OutboxConsumers;
use App\Platform\Reporting\Dataset;
use App\Platform\Sync\SyncCollection;
use App\Platform\Sync\SyncOpHandler;
use Illuminate\Support\ServiceProvider;

/** Wires the attendance module's offline collections and ops and its absence notifier. */
final class AttendanceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([AttendanceDataset::class], Dataset::TAG);
        $this->app->tag([RostersSync::class, AttendanceSessionsSync::class], SyncCollection::TAG);
        $this->app->tag([SubmitAttendanceOp::class, UpdateAttendanceOp::class, StaffCheckSyncOp::class], SyncOpHandler::TAG);
    }

    public function boot(OutboxConsumers $consumers): void
    {
        $consumers->register(AbsenceNotifier::class);
    }
}
