<?php

declare(strict_types=1);

/*
| Scheduled tasks (outbox relay, delayed events, per-tenant sweeps) are registered here
| from P01 on; see laravel-rebuild-plan/03 §4.5.
*/

use App\Modules\Addons\Canteen\Console\SweepCanteen;
use App\Modules\Analytics\Console\EvaluateEarlyWarnings;
use App\Modules\Assessment\Console\AutoSubmitAttempts;
use App\Modules\Backoffice\Console\MeterPlatform;
use App\Modules\Booking\Console\SweepTutoring;
use App\Modules\Communication\Console\PurgeChatMessages;
use App\Modules\Communication\Console\SendDueAnnouncements;
use App\Modules\Finance\Console\RunFinanceDaily;
use App\Modules\Notification\Console\SweepNotifications;
use App\Modules\Nursery\Console\SendNurseryReports;
use App\Modules\Support\Console\SweepSupport;
use App\Platform\Console\PurgeIdempotencyKeys;
use App\Platform\Console\PurgeSyncOps;
use App\Platform\Console\RelayOutbox;
use App\Platform\Console\ReleaseDelayedEvents;
use Illuminate\Support\Facades\Schedule;

Schedule::command(PurgeIdempotencyKeys::class)->hourly()->withoutOverlapping();
Schedule::command(PurgeSyncOps::class)->cron((string) config('taallam.sync.purge_cron', '30 3 * * *'))->withoutOverlapping();
Schedule::command(RelayOutbox::class)->everySecond()->withoutOverlapping();
Schedule::command(ReleaseDelayedEvents::class)->everyFiveSeconds()->withoutOverlapping();
Schedule::command(SweepNotifications::class)->everyThirtySeconds()->withoutOverlapping();
Schedule::command(RunFinanceDaily::class)->cron((string) config('taallam.finance.daily_cron', '10 2 * * *'))->timezone('Africa/Cairo')->withoutOverlapping();
Schedule::command(AutoSubmitAttempts::class)->everyThirtySeconds()->withoutOverlapping();
Schedule::command(PurgeChatMessages::class)->everySixHours()->withoutOverlapping();
Schedule::command(SendDueAnnouncements::class)->everyMinute()->withoutOverlapping();
Schedule::command(SweepSupport::class)->everyTenMinutes()->withoutOverlapping();
Schedule::command(SweepTutoring::class)->everyMinute()->withoutOverlapping();
Schedule::command(SweepCanteen::class)->hourly()->withoutOverlapping();
Schedule::command(EvaluateEarlyWarnings::class)->cron((string) config('taallam.analytics.warnings_cron', '30 5 * * *'))->timezone('Africa/Cairo')->withoutOverlapping();
Schedule::command(MeterPlatform::class)->cron((string) config('taallam.platform.metering_cron', '30 2 * * *'))->timezone('Africa/Cairo')->withoutOverlapping();
Schedule::command(SendNurseryReports::class)->everyFiveMinutes()->withoutOverlapping();
