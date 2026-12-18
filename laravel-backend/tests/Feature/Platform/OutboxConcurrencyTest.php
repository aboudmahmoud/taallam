<?php

declare(strict_types=1);

use App\Platform\Outbox\ConsumedEvents;
use App\Platform\Outbox\OutboxConsumers;
use App\Platform\Outbox\OutboxRelay;
use App\Platform\Outbox\OutboxWriter;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\Consumers\CatchAllConsumer;
use Tests\Fixtures\Consumers\RecordingConsumer;
use Tests\Fixtures\Events\WidgetCreated;

/*
| Relays in separate processes and connections need committed data: no RefreshDatabase
| transaction here. The tables these tests write are emptied before and after each test,
| so nothing committed leaks into other test files.
*/
const OC_TABLES = ['platform_outbox_event', 'platform_consumed_event', 'jobs', 'failed_jobs', 'test_delivery', 'audit_audit_event'];

function emptyOutboxTables(): void
{
    foreach (OC_TABLES as $table) {
        DB::table($table)->delete();
    }
}

const OC_TENANTS = ['0190a4c2-0000-7000-8000-0000000004a1', '0190a4c2-0000-7000-8000-0000000004b1'];

function commitEvents(int $count): void
{
    $writer = resolve(OutboxWriter::class);
    foreach (range(1, $count) as $i) {
        $tenant = OC_TENANTS[$i % 2];
        test()->actingInTenant($tenant);
        DB::transaction(fn () => $writer->record(new WidgetCreated($tenant, (string) Str::uuid7(), "w{$i}")));
    }
    test()->setContext(null);
}

beforeEach(function (): void {
    if (! RefreshDatabaseState::$migrated) {
        $this->artisan('migrate:fresh');
        RefreshDatabaseState::$migrated = true;
    }
    emptyOutboxTables();
    $consumers = resolve(OutboxConsumers::class);
    $consumers->register(RecordingConsumer::class);
    $consumers->register(CatchAllConsumer::class);
});

afterEach(function (): void {
    emptyOutboxTables();
});

it('skips rows another relay has locked', function (): void {
    commitEvents(6);
    config(['database.connections.mysql_other' => config('database.connections.mysql')]);
    $other = DB::connection('mysql_other');

    $other->beginTransaction();
    $locked = $other->table('platform_outbox_event')->whereNull('published_at')->oldest('occurred_at')->limit(4)->lock('for update skip locked')->pluck('id')->all();

    $taken = resolve(OutboxRelay::class)->relayOnce();
    $published = DB::table('platform_outbox_event')->whereNotNull('published_at')->pluck('id')->all();
    $other->rollBack();

    expect($locked)->toHaveCount(4)
        ->and($taken)->toBe(2)
        ->and(array_intersect($published, $locked))->toBe([]);
});

it('queues each delivery exactly once under concurrent relay processes', function (): void {
    $events = 30; // each commit costs a disk flush; 4 relays × batches of 2 still interleave
    commitEvents($events);

    $env = [...getenv(), 'APP_ENV' => 'testing', 'DB_DATABASE' => (string) config('database.connections.mysql.database'), 'QUEUE_CONNECTION' => 'database', 'CACHE_STORE' => 'array'];
    $processes = [];
    foreach (range(1, 4) as $n) {
        $process = proc_open([PHP_BINARY, base_path('tests/Support/bin/outbox-relay.php'), '2'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
        expect($process)->toBeResource();
        $processes[] = [$process, $pipes];
    }
    $taken = 0;
    foreach ($processes as [$process, $pipes]) {
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        expect(proc_close($process))->toBe(0, $err);
        $taken += (int) $out;
    }

    // Every row was taken by exactly one relay, and each (event, consumer) queued once.
    expect($taken)->toBe($events)
        ->and(DB::table('platform_outbox_event')->whereNull('published_at')->count())->toBe(0)
        ->and(DB::table('jobs')->where('queue', 'outbox')->count())->toBe($events * 2);

    $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'outbox', '--stop-when-empty' => true]);

    $rows = DB::table('test_delivery')->get();
    expect($rows)->toHaveCount($events * 2)
        ->and($rows->groupBy(fn (object $r): string => $r->consumer.'|'.$r->event_id)->count())->toBe($events * 2)
        ->and($rows->every(fn (object $r): bool => $r->context_tenant_id === $r->event_tenant_id))->toBeTrue()
        ->and(DB::table('platform_consumed_event')->count())->toBe($events * 2)
        ->and(resolve(TenantContext::class)->current())->toBeNull();
});

it('writes outbox events and delivery marks only inside a transaction', function (): void {
    $this->actingInTenant(OC_TENANTS[0]);

    expect(fn () => resolve(OutboxWriter::class)->record(new WidgetCreated(OC_TENANTS[0], (string) Str::uuid7(), 'x')))
        ->toThrow(LogicException::class, 'inside the transaction')
        ->and(fn () => resolve(ConsumedEvents::class)->markFirstDelivery('x', (string) Str::uuid7()))
        ->toThrow(LogicException::class, 'inside the transaction')
        ->and(DB::table('platform_outbox_event')->count())->toBe(0);
});
