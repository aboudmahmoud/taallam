<?php

declare(strict_types=1);

/*
| config/taallam.php mirrors every taallam.* key of the Kotlin backend (P00-T06).
| fixtures/kotlin-config-keys.txt was collected from application.yml and the
| @Value("${taallam.…}") placeholders of backend/.
*/

/** `taallam.security.jwt.access-ttl` → `taallam.security.jwt.access_ttl` */
function laravelConfigKey(string $kotlinKey): string
{
    return str_replace('-', '_', $kotlinKey);
}

$kotlinKeys = array_values(array_filter(array_map(
    trim(...),
    file(__DIR__.'/fixtures/kotlin-config-keys.txt') ?: [],
)));

it('has a counterpart for every Kotlin key', function (string $kotlinKey): void {
    expect(config()->has(laravelConfigKey($kotlinKey)))->toBeTrue("missing config key for {$kotlinKey}");
})->with($kotlinKeys);

it('keeps the Kotlin defaults', function (): void {
    expect(config('taallam.mode'))->toBe('production')
        ->and(config('taallam.demo_data'))->toBeFalse()
        ->and(config('taallam.time_zone'))->toBe('Africa/Cairo')
        ->and(config('taallam.stage.tenants'))->toBe(['demo', 'demo-tutor', 'demo-center', 'demo-university', 'demo-nursery', 'taallam-platform'])
        ->and(config('taallam.security.jwt.issuer'))->toBe('https://taallam.app')
        ->and(config('taallam.security.jwt.access_ttl'))->toBe('PT10M')
        ->and(config('taallam.cors.allowed_origins'))->toBe(['http://localhost:5173'])
        ->and(config('taallam.outbox.relay_enabled'))->toBeTrue()
        ->and(config('taallam.outbox.poll_interval_ms'))->toBe(500)
        ->and(config('taallam.delayed_events.poll_interval_ms'))->toBe(5000)
        ->and(config('taallam.files.clamav.port'))->toBe(3310)
        ->and(config('taallam.attendance.late_grace_minutes'))->toBe(10)
        ->and(config('taallam.finance.daily_cron'))->toBe('10 2 * * *')
        ->and(config('taallam.finance.paymob.base_url'))->toBe('https://accept.paymob.com')
        ->and(config('taallam.ai.model'))->toBe('claude-opus-5-5')
        ->and(config('taallam.addons.canteen.sweep_ms'))->toBe(3600000);
});

it('reads durations as ISO-8601 and crons as 5-field expressions', function (): void {
    foreach (['security.jwt.access_ttl', 'attendance.absence_notify_delay', 'analytics.result_cache'] as $key) {
        expect(new DateInterval((string) config("taallam.{$key}")))->toBeInstanceOf(DateInterval::class);
    }

    foreach (['platform.metering_cron', 'sync.purge_cron', 'analytics.warnings_cron', 'finance.daily_cron'] as $key) {
        expect(explode(' ', (string) config("taallam.{$key}")))->toHaveCount(5);
    }
});
