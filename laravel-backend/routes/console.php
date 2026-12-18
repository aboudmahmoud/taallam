<?php

declare(strict_types=1);

/*
| Scheduled tasks (outbox relay, delayed events, per-tenant sweeps) are registered here
| from P01 on; see laravel-rebuild-plan/03 §4.5.
*/

use App\Platform\Console\PurgeIdempotencyKeys;
use App\Platform\Console\RelayOutbox;
use Illuminate\Support\Facades\Schedule;

Schedule::command(PurgeIdempotencyKeys::class)->hourly()->withoutOverlapping();
Schedule::command(RelayOutbox::class)->everySecond()->withoutOverlapping();
