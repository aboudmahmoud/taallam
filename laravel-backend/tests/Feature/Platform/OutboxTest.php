<?php

declare(strict_types=1);

use App\Platform\Outbox\DeliverOutboxEvent;
use App\Platform\Outbox\OutboxConsumers;
use App\Platform\Outbox\OutboxMessage;
use App\Platform\Outbox\OutboxRelay;
use App\Platform\Outbox\OutboxWriter;
use App\Platform\Tenancy\Exceptions\CrossTenantWrite;
use App\Platform\Tenancy\Exceptions\TenantContextMissing;
use App\Platform\Tenancy\SystemAccess;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Time\Instant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\Consumers\CatchAllConsumer;
use Tests\Fixtures\Consumers\RecordingConsumer;
use Tests\Fixtures\Events\WidgetCreated;

uses(RefreshDatabase::class);

const OB_A = '0190a4c2-0000-7000-8000-0000000003a1';
const OB_B = '0190a4c2-0000-7000-8000-0000000003b1';

function recordEvent(string $tenant, string $name = 'pen'): WidgetCreated
{
    $event = new WidgetCreated($tenant, (string) Str::uuid7(), $name);
    $previous = resolve(TenantContext::class)->current();
    test()->actingInTenant($tenant);
    DB::transaction(fn () => resolve(OutboxWriter::class)->record($event));
    test()->setContext($previous);

    return $event;
}

/** @return list<array{consumer: string, event: string, tenant: string, context: ?string}> */
function deliveries(): array
{
    return DB::table('test_delivery')->orderBy('id')->get()->map(fn (object $r): array => [
        'consumer' => $r->consumer, 'event' => $r->event_id, 'tenant' => $r->event_tenant_id, 'context' => $r->context_tenant_id,
    ])->all();
}

beforeEach(function (): void {
    RecordingConsumer::$failures = 0;
    $consumers = resolve(OutboxConsumers::class);
    $consumers->register(RecordingConsumer::class);
    $consumers->register(CatchAllConsumer::class);
});

it('writes the event with the whole event as payload', function (): void {
    $at = new DateTimeImmutable('2026-03-01 08:00:00.120000', new DateTimeZone('UTC'));
    $event = new WidgetCreated(OB_A, '0190a4c2-0000-7000-8000-000000000301', 'قلم', $at);
    $this->actingInTenant(OB_A);

    DB::transaction(fn () => resolve(OutboxWriter::class)->record($event));

    $row = DB::table('platform_outbox_event')->first();
    expect($row->id)->toBe($event->eventId())
        ->and($row->tenant_id)->toBe(OB_A)
        ->and($row->event_type)->toBe('test.widget-created')
        ->and($row->aggregate_type)->toBe('Widget')
        ->and($row->occurred_at)->toBe('2026-03-01 08:00:00.120000')
        ->and($row->published_at)->toBeNull()
        ->and(json_decode((string) $row->payload, true))->toEqual([
            'widgetId' => '0190a4c2-0000-7000-8000-000000000301',
            'name' => 'قلم',
            'eventId' => $event->eventId(),
            'tenantId' => OB_A,
            'occurredAt' => '2026-03-01T08:00:00.120Z',
            'aggregateType' => 'Widget',
            'aggregateId' => '0190a4c2-0000-7000-8000-000000000301',
            'eventType' => 'test.widget-created',
        ]);
});

it('only writes in the tenant of the context, and nothing of a rolled back change', function (): void {
    $writer = resolve(OutboxWriter::class);

    expect(fn () => DB::transaction(fn () => $writer->record(new WidgetCreated(OB_A, (string) Str::uuid7(), 'x'))))
        ->toThrow(TenantContextMissing::class);

    $this->actingInTenant(OB_A);
    expect(fn () => DB::transaction(fn () => $writer->record(new WidgetCreated(OB_B, (string) Str::uuid7(), 'x'))))->toThrow(CrossTenantWrite::class);

    try {
        DB::transaction(function () use ($writer): void {
            $writer->record(new WidgetCreated(OB_A, (string) Str::uuid7(), 'rolled back'));
            throw new RuntimeException('business change failed');
        });
    } catch (RuntimeException) {
    }

    expect(DB::table('platform_outbox_event')->count())->toBe(0);
});

it('lets a platform path write events of the tenant it works on', function (): void {
    resolve(SystemAccess::class)->asPlatform('provisioning', fn () => DB::transaction(
        fn () => resolve(OutboxWriter::class)->record(new WidgetCreated(OB_B, (string) Str::uuid7(), 'x')),
    ));

    expect(DB::table('platform_outbox_event')->value('tenant_id'))->toBe(OB_B);
});

it('delivers each event once to each consumer, in the event tenant', function (): void {
    $a = recordEvent(OB_A);
    $b = recordEvent(OB_B);

    expect(resolve(OutboxRelay::class)->relayOnce())->toBe(2)
        ->and(resolve(OutboxRelay::class)->relayOnce())->toBe(0)
        ->and(deliveries())->toEqualCanonicalizing([
            ['consumer' => 'test.recorder', 'event' => $a->eventId(), 'tenant' => OB_A, 'context' => OB_A],
            ['consumer' => 'test.all', 'event' => $a->eventId(), 'tenant' => OB_A, 'context' => OB_A],
            ['consumer' => 'test.recorder', 'event' => $b->eventId(), 'tenant' => OB_B, 'context' => OB_B],
            ['consumer' => 'test.all', 'event' => $b->eventId(), 'tenant' => OB_B, 'context' => OB_B],
        ])
        ->and(DB::table('platform_outbox_event')->whereNull('published_at')->count())->toBe(0)
        ->and(resolve(TenantContext::class)->current())->toBeNull();
});

it('has no second effect when a delivery runs again', function (): void {
    $event = recordEvent(OB_A);
    $row = DB::table('platform_outbox_event')->first();
    $message = new OutboxMessage($event->eventId(), 'test.widget-created', OB_A, 'Widget', $event->aggregateId(), (string) $row->occurred_at, (string) $row->payload);

    dispatch(new DeliverOutboxEvent($message, 'test.recorder'));
    dispatch(new DeliverOutboxEvent($message, 'test.recorder'));

    expect(deliveries())->toHaveCount(1)
        ->and(DB::table('platform_consumed_event')->where('consumer', 'test.recorder')->pluck('event_id')->all())->toBe([$event->eventId()]);
});

it('keeps a failing event for the next relay and counts its attempts', function (): void {
    $event = recordEvent(OB_A);
    RecordingConsumer::$failures = 1;

    expect(resolve(OutboxRelay::class)->relayOnce())->toBe(1);
    $row = DB::table('platform_outbox_event')->first();
    expect($row->published_at)->toBeNull()
        ->and($row->attempts)->toBe(1)
        ->and($row->last_error)->toBe('consumer failed on purpose');

    resolve(OutboxRelay::class)->relayOnce();

    // The failed attempt was rolled back; the catch-all consumer handled it once only.
    expect(deliveries())->toEqualCanonicalizing([
        ['consumer' => 'test.all', 'event' => $event->eventId(), 'tenant' => OB_A, 'context' => OB_A],
        ['consumer' => 'test.recorder', 'event' => $event->eventId(), 'tenant' => OB_A, 'context' => OB_A],
    ])->and(DB::table('platform_outbox_event')->value('published_at'))->not->toBeNull();
});

it('gives up on an event after 10 attempts', function (): void {
    recordEvent(OB_A);
    DB::table('platform_outbox_event')->update(['attempts' => 10]);

    expect(resolve(OutboxRelay::class)->relayOnce())->toBe(0)->and(deliveries())->toBe([]);
});

it('relays from the command until the outbox is drained', function (): void {
    foreach (range(1, 5) as $i) {
        recordEvent(OB_A, "w{$i}");
    }

    $this->artisan('outbox:relay', ['--batch' => 2])->expectsOutput('Relayed 5 outbox events')->assertSuccessful();

    expect(deliveries())->toHaveCount(10);
});

it('formats instants as Java Instant.toString()', function (string $db, string $json): void {
    expect(Instant::toJson(Instant::fromDb($db)))->toBe($json);
})->with([
    ['2026-03-01 08:00:00.000000', '2026-03-01T08:00:00Z'],
    ['2026-03-01 08:00:00.120000', '2026-03-01T08:00:00.120Z'],
    ['2026-03-01 08:00:00.123456', '2026-03-01T08:00:00.123456Z'],
    ['2026-03-01 08:00:00.000100', '2026-03-01T08:00:00.000100Z'],
]);

it('routes event types to their consumers', function (): void {
    expect(resolve(OutboxConsumers::class)->for('test.widget-created'))->toBe(['test.recorder', 'test.all'])
        ->and(resolve(OutboxConsumers::class)->for('other.event'))->toBe(['test.all']);
});
