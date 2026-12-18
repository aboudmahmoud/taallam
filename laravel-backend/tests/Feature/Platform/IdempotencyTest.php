<?php

declare(strict_types=1);

use App\Platform\Tenancy\Contracts\RequestAuthenticator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Fixtures\Models\Widget;
use Tests\Support\Fakes\HeaderAuthenticator;

uses(RefreshDatabase::class);

const IK_A = '0190a4c2-0000-7000-8000-0000000001a1';
const IK_B = '0190a4c2-0000-7000-8000-0000000001b1';
const IK_U1 = '0190a4c2-0000-7000-8000-0000000001c1';
const IK_U2 = '0190a4c2-0000-7000-8000-0000000001c2';

/** @return array<string, string> */
function ikHeaders(string $key, string $tenant = IK_A, string $user = IK_U1): array
{
    return ['X-Test-User' => $user, 'X-Test-Tenant' => $tenant, 'Idempotency-Key' => $key];
}

beforeEach(function (): void {
    app()->instance(RequestAuthenticator::class, new HeaderAuthenticator);
    $this->calls = 0;

    // Creates a widget; the status comes from the body so tests can choose it.
    Route::middleware('api')->post('/api/v1/_test/widgets', function (Request $request) {
        $this->calls++;
        $status = (int) $request->input('status', 201);
        if ($status >= 400) {
            return response()->json(['failed' => $status], $status);
        }
        $widget = Widget::query()->create(['name' => $request->input('name').'#'.$this->calls]);

        return response()->json(['id' => $widget->id, 'call' => $this->calls], $status);
    });
    Route::middleware(['api', 'idempotency.required'])->post('/api/v1/_test/payments', fn (): array => ['ok' => true]);
});

it('replays the stored response for a retry with the same key and body', function (): void {
    $first = $this->postJson('/api/v1/_test/widgets', ['name' => 'pen'], ikHeaders('k-1'));
    $second = $this->postJson('/api/v1/_test/widgets', ['name' => 'pen'], ikHeaders('k-1'));

    $first->assertStatus(201)->assertHeaderMissing('Idempotent-Replayed');
    $second->assertStatus(201)
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertHeader('Content-Type', 'application/json');
    expect($second->getContent())->toBe($first->getContent())
        ->and($this->calls)->toBe(1)
        ->and(DB::table('test_widget')->count())->toBe(1);
});

it('rejects the same key with a different body with 422 idempotency-key-reused', function (): void {
    $this->postJson('/api/v1/_test/widgets', ['name' => 'pen'], ikHeaders('k-1'))->assertStatus(201);

    $this->postJson('/api/v1/_test/widgets', ['name' => 'book'], ikHeaders('k-1'))
        ->assertStatus(422)
        ->assertJsonPath('code', 'idempotency-key-reused');
    $this->postJson('/api/v1/_test/payments', [], ikHeaders('k-1'))
        ->assertStatus(422)
        ->assertJsonPath('code', 'idempotency-key-reused');
    expect($this->calls)->toBe(1);
});

it('scopes keys by tenant and user', function (): void {
    $this->postJson('/api/v1/_test/widgets', ['name' => 'pen'], ikHeaders('k-1'))->assertStatus(201);
    $this->postJson('/api/v1/_test/widgets', ['name' => 'pen'], ikHeaders('k-1', IK_A, IK_U2))
        ->assertStatus(201)->assertHeaderMissing('Idempotent-Replayed');
    $this->postJson('/api/v1/_test/widgets', ['name' => 'pen'], ikHeaders('k-1', IK_B, IK_U1))
        ->assertStatus(201)->assertHeaderMissing('Idempotent-Replayed');

    expect($this->calls)->toBe(3)
        ->and(DB::table('platform_idempotency_key')->pluck('tenant_id')->sort()->values()->all())->toBe([IK_A, IK_A, IK_B]);
});

it('treats keys as case-sensitive and cuts them to 64 characters', function (): void {
    $long = str_repeat('x', 64);
    $this->postJson('/api/v1/_test/widgets', ['name' => 'a'], ikHeaders('Abc'))->assertStatus(201);
    $this->postJson('/api/v1/_test/widgets', ['name' => 'b'], ikHeaders('abc'))->assertStatus(201)->assertHeaderMissing('Idempotent-Replayed');
    $this->postJson('/api/v1/_test/widgets', ['name' => 'c'], ikHeaders($long.'-first'))->assertStatus(201);
    $this->postJson('/api/v1/_test/widgets', ['name' => 'c'], ikHeaders($long.'-second'))->assertHeader('Idempotent-Replayed', 'true');

    expect($this->calls)->toBe(3);
});

it('ignores requests without user, without key or with a safe method', function (): void {
    Route::middleware('api')->get('/api/v1/_test/widgets', fn (): array => ['n' => ++$this->calls]);

    $anonymous = ['X-Tenant-Code' => 'none', 'Idempotency-Key' => 'k-1'];
    $this->postJson('/api/v1/_test/widgets', ['name' => 'a', 'status' => 400], $anonymous);
    $this->postJson('/api/v1/_test/widgets', ['name' => 'a', 'status' => 400], $anonymous);
    $this->getJson('/api/v1/_test/widgets', ikHeaders('k-2'));
    $this->getJson('/api/v1/_test/widgets', ikHeaders('k-2'))->assertHeaderMissing('Idempotent-Replayed');
    $this->postJson('/api/v1/_test/widgets', ['name' => 'x'], ['X-Test-User' => IK_U1, 'X-Test-Tenant' => IK_A, 'Idempotency-Key' => '  ']);

    expect($this->calls)->toBe(5)->and(DB::table('platform_idempotency_key')->count())->toBe(0);
});

it('stores and replays client errors, but lets 409 and 5xx be retried', function (): void {
    $this->postJson('/api/v1/_test/widgets', ['status' => 422], ikHeaders('k-422'))->assertStatus(422);
    $this->postJson('/api/v1/_test/widgets', ['status' => 422], ikHeaders('k-422'))->assertStatus(422)->assertHeader('Idempotent-Replayed', 'true');

    $this->postJson('/api/v1/_test/widgets', ['status' => 409], ikHeaders('k-409'))->assertStatus(409);
    $this->postJson('/api/v1/_test/widgets', ['status' => 409], ikHeaders('k-409'))->assertStatus(409)->assertHeaderMissing('Idempotent-Replayed');

    $this->postJson('/api/v1/_test/widgets', ['status' => 503], ikHeaders('k-503'))->assertStatus(503);
    $this->postJson('/api/v1/_test/widgets', ['status' => 503], ikHeaders('k-503'))->assertStatus(503)->assertHeaderMissing('Idempotent-Replayed');

    expect($this->calls)->toBe(5)
        ->and(DB::table('platform_idempotency_key')->pluck('key')->all())->toBe(['k-422']);
});

it('removes the key when the handler throws, so the client can retry', function (): void {
    Route::middleware('api')->post('/api/v1/_test/boom', function (): never {
        $this->calls++;
        throw new RuntimeException('boom');
    });

    $this->postJson('/api/v1/_test/boom', [], ikHeaders('k-1'))->assertStatus(500);
    $this->postJson('/api/v1/_test/boom', [], ikHeaders('k-1'))->assertStatus(500);

    expect($this->calls)->toBe(2)->and(DB::table('platform_idempotency_key')->count())->toBe(0);
});

it('answers 409 idempotency-in-progress while the same key is being processed', function (): void {
    $lock = Cache::store('database')->lock('idempotency:'.hash('sha256', IK_A.'|'.IK_U1.'|k-1'), 300);
    expect($lock->get())->toBeTrue();

    $this->postJson('/api/v1/_test/widgets', ['name' => 'pen'], ikHeaders('k-1'))
        ->assertStatus(409)
        ->assertJsonPath('code', 'idempotency-in-progress');
    $lock->release();
    $this->postJson('/api/v1/_test/widgets', ['name' => 'pen'], ikHeaders('k-1'))->assertStatus(201);

    expect($this->calls)->toBe(1);
});

it('takes over an in-progress row left by a request that died', function (): void {
    DB::table('platform_idempotency_key')->insert([
        'tenant_id' => IK_A, 'user_id' => IK_U1, 'key' => 'k-1', 'request_hash' => str_repeat('0', 64),
        'status' => 0, 'created_at' => now()->utc()->subMinutes(10)->format('Y-m-d H:i:s.u'),
    ]);

    // Different fingerprint than the dead request: still the key-reused rule applies.
    $this->postJson('/api/v1/_test/widgets', ['name' => 'pen'], ikHeaders('k-1'))->assertStatus(422);

    DB::table('platform_idempotency_key')->update(['request_hash' => hash('sha256', "POST /api/v1/_test/widgets\n".json_encode(['name' => 'pen']))]);
    $this->postJson('/api/v1/_test/widgets', ['name' => 'pen'], ikHeaders('k-1'))->assertStatus(201)->assertHeaderMissing('Idempotent-Replayed');

    expect($this->calls)->toBe(1)
        ->and(DB::table('platform_idempotency_key')->value('status'))->toBe(201);
});

it('forgets responses older than 24 hours, and the purge removes them for every tenant', function (): void {
    $this->postJson('/api/v1/_test/widgets', ['name' => 'pen'], ikHeaders('k-old'))->assertStatus(201);
    $this->postJson('/api/v1/_test/widgets', ['name' => 'pen'], ikHeaders('k-old', IK_B))->assertStatus(201);
    $this->postJson('/api/v1/_test/widgets', ['name' => 'pen'], ikHeaders('k-new'))->assertStatus(201);
    DB::table('platform_idempotency_key')->where('key', 'k-old')
        ->update(['created_at' => now()->utc()->subHours(25)->format('Y-m-d H:i:s.u')]);

    $this->postJson('/api/v1/_test/widgets', ['name' => 'pen'], ikHeaders('k-old', IK_B))
        ->assertStatus(201)->assertHeaderMissing('Idempotent-Replayed');
    DB::table('platform_idempotency_key')->where('key', 'k-old')
        ->update(['created_at' => now()->utc()->subHours(25)->format('Y-m-d H:i:s.u')]);

    $this->artisan('platform:purge-idempotency-keys')->assertSuccessful();

    expect(DB::table('platform_idempotency_key')->pluck('key')->all())->toBe(['k-new'])
        ->and(DB::table('audit_audit_event')->where('action', 'platform.access')->count())->toBe(1);
});

it('requires the key on operations that declare it', function (): void {
    $this->postJson('/api/v1/_test/payments', [], ['X-Test-User' => IK_U1, 'X-Test-Tenant' => IK_A])
        ->assertStatus(422)
        ->assertJsonPath('code', 'idempotency-key-required')
        ->assertJsonPath('detail', 'Send an Idempotency-Key header');
    $this->postJson('/api/v1/_test/payments', [], ikHeaders('k-pay'))->assertOk();
    $this->postJson('/api/v1/_test/payments', [], ikHeaders('k-pay'))->assertOk()->assertHeader('Idempotent-Replayed', 'true');
});
