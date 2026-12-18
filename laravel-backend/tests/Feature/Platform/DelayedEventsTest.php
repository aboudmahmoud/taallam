<?php

declare(strict_types=1);

use App\Platform\Delayed\DelayedEventRelay;
use App\Platform\Delayed\DelayedEvents;
use App\Platform\Tenancy\Exceptions\CrossTenantWrite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\Events\WidgetCreated;

uses(RefreshDatabase::class);

const DE_A = '0190a4c2-0000-7000-8000-0000000005a1';
const DE_B = '0190a4c2-0000-7000-8000-0000000005b1';

function at(string $time): DateTimeImmutable
{
    return new DateTimeImmutable($time, new DateTimeZone('UTC'));
}

function scheduleIn(string $tenant, string $key, string $name, string $due): void
{
    test()->actingInTenant($tenant);
    DB::transaction(fn () => resolve(DelayedEvents::class)->schedule($key, new WidgetCreated($tenant, (string) Str::uuid7(), $name), at($due)));
}

it('releases a due event once into the outbox', function (): void {
    scheduleIn(DE_A, 'absent:s1', 'first', '2026-05-01 08:00:00');

    $relay = new DelayedEventRelay;
    expect($relay->releaseDue(at('2026-05-01 07:59:59')))->toBe(0)
        ->and($relay->releaseDue(at('2026-05-01 08:00:00')))->toBe(1)
        ->and($relay->releaseDue(at('2026-05-01 09:00:00')))->toBe(0);

    $outbox = DB::table('platform_outbox_event')->get();
    expect($outbox)->toHaveCount(1)
        ->and($outbox[0]->tenant_id)->toBe(DE_A)
        ->and($outbox[0]->event_type)->toBe('test.widget-created')
        ->and($outbox[0]->occurred_at)->toBe('2026-05-01 08:00:00.000000')
        ->and(json_decode((string) $outbox[0]->payload, true)['name'])->toBe('first')
        ->and(DB::table('platform_delayed_event')->value('status'))->toBe('RELEASED');
});

it('replaces the pending event when scheduled again with the same key', function (): void {
    scheduleIn(DE_A, 'absent:s1', 'first', '2026-05-01 08:00:00');
    scheduleIn(DE_A, 'absent:s1', 'second', '2026-05-01 10:00:00');
    scheduleIn(DE_B, 'absent:s1', 'other tenant', '2026-05-01 08:00:00');

    expect(DB::table('platform_delayed_event')->count())->toBe(2)
        ->and((new DelayedEventRelay)->releaseDue(at('2026-05-01 09:00:00')))->toBe(1)
        ->and((new DelayedEventRelay)->releaseDue(at('2026-05-01 10:00:00')))->toBe(1);

    $names = DB::table('platform_outbox_event')->oldest('occurred_at')->pluck('payload')
        ->map(fn (string $p): string => json_decode($p, true)['name'])->all();
    expect($names)->toBe(['other tenant', 'second']);
});

it('cancels a pending event, and a released key can be scheduled anew', function (): void {
    scheduleIn(DE_A, 'absent:s1', 'first', '2026-05-01 08:00:00');
    $delayed = resolve(DelayedEvents::class);

    DB::transaction(function () use ($delayed): void {
        expect($delayed->isPending(DE_A, 'absent:s1'))->toBeTrue()
            ->and($delayed->cancel(DE_A, 'absent:s1'))->toBeTrue()
            ->and($delayed->cancel(DE_A, 'absent:s1'))->toBeFalse()
            ->and($delayed->isPending(DE_A, 'absent:s1'))->toBeFalse();
    });
    expect((new DelayedEventRelay)->releaseDue(at('2026-05-02 00:00:00')))->toBe(0);

    scheduleIn(DE_A, 'absent:s1', 'again', '2026-05-03 08:00:00');
    expect(DB::table('platform_delayed_event')->where('dedup_key', 'absent:s1')->pluck('status')->sort()->values()->all())
        ->toBe(['CANCELLED', 'PENDING']);
});

it('stays inside the tenant of the context', function (): void {
    $this->actingInTenant(DE_A);
    $delayed = resolve(DelayedEvents::class);

    expect(fn () => DB::transaction(fn () => $delayed->schedule('k', new WidgetCreated(DE_B, (string) Str::uuid7(), 'x'), at('2026-05-01'))))
        ->toThrow(CrossTenantWrite::class)
        ->and(fn () => DB::transaction(fn (): bool => $delayed->cancel(DE_B, 'k')))->toThrow(CrossTenantWrite::class)
        ->and(fn () => DB::transaction(fn (): bool => $delayed->isPending(DE_B, 'k')))->toThrow(CrossTenantWrite::class);
});

it('releases due events from the command', function (): void {
    scheduleIn(DE_A, 'k1', 'past', '2020-01-01 00:00:00');
    scheduleIn(DE_A, 'k2', 'future', '2999-01-01 00:00:00');

    $this->artisan('delayed:release')->expectsOutput('Released 1 delayed events')->assertSuccessful();
});
