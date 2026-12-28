<?php

declare(strict_types=1);

use App\Modules\Notification\Api\SmsGateway;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

// Each command the scheduler starts, run once with a live tenant: a sweep that is refused its system access only logs
// an error and carries on, so the exit code alone would not show it (exams:auto-submit did, on the first deploy).
it('runs every scheduled command over a live tenant without errors', function (): void {
    // As deploy/hostinger/.env.production.example: no SMS provider yet, codes go to the log (otherwise that is reported).
    config(['taallam.notification.sms' => 'log']);
    app()->forgetInstance(SmsGateway::class);
    Provisioning::provision('sched-all', '+201000000411');
    $commands = collect(resolve(Schedule::class)->events())
        ->map(static fn (ScheduledEvent $e): string => trim((string) preg_replace('/^.*[\'"]?artisan[\'"]?\s+/', '', (string) $e->command)))
        ->filter()->unique()->values();
    expect($commands->count())->toBeGreaterThan(10);

    $errors = [];
    $current = '';
    Event::listen(MessageLogged::class, static function (MessageLogged $m) use (&$errors, &$current): void {
        if (in_array($m->level, ['error', 'critical', 'alert', 'emergency'], true)) {
            $errors[] = "{$current}: {$m->message}";
        }
    });
    foreach ($commands as $command) {
        $current = $command;
        expect(Artisan::call($command))->toBe(0, $command);
    }
    expect($errors)->toBe([]);
});
