<?php

declare(strict_types=1);

use App\Platform\Crypto\FieldEncryptor;
use App\Platform\RunMode;
use App\Providers\PlatformServiceProvider;
use Illuminate\Support\Facades\Route;

/*
| Run modes (ADR-0024, P01-T16). From Kotlin RunModeIT: "the mode is strict about its name
| and production about its keys". The sign-in scenarios of StageModeIT, BetaModeIT and
| ProductionModeIT need the auth endpoints and are ported with them (P03).
*/

it('is strict about the name of the mode', function (): void {
    expect(RunMode::of(' Beta '))->toBe(RunMode::Beta)
        ->and(RunMode::of('STAGE'))->toBe(RunMode::Stage)
        ->and(RunMode::of('production'))->toBe(RunMode::Production)
        ->and(fn (): RunMode => RunMode::of('live'))->toThrow(InvalidArgumentException::class, 'it must be stage, beta or production');
});

it('runs as production when nothing is configured, and only production is guarded', function (): void {
    config(['taallam.mode' => null]);
    expect(RunMode::current())->toBe(RunMode::Production);
    config(['taallam.mode' => ' ']);
    expect(RunMode::current())->toBe(RunMode::Production)
        ->and(RunMode::Production->guarded())->toBeTrue()
        ->and(RunMode::Beta->guarded())->toBeFalse()
        ->and(RunMode::Stage->guarded())->toBeFalse();

    config(['taallam.mode' => 'live']);
    expect(fn (): RunMode => RunMode::current())->toThrow(InvalidArgumentException::class);
});

it('binds the mode of the configuration at boot', function (): void {
    expect(resolve(RunMode::class))->toBe(RunMode::Production);
});

it('stops a production server without its field key, not a stage one', function (): void {
    config(['taallam.security.field_key' => '', 'taallam.mode' => 'production']);
    expect(fn (): FieldEncryptor => PlatformServiceProvider::fieldEncryptor())->toThrow(RuntimeException::class, 'TAALLAM_FIELD_KEY');

    config(['taallam.mode' => 'stage']);
    expect(PlatformServiceProvider::fieldEncryptor())->toBeInstanceOf(FieldEncryptor::class);
});

it('opens only the demonstration tenants without credentials, and only in stage mode', function (): void {
    config(['taallam.stage.tenants' => ['mode-stage', 'demo']]);

    expect(RunMode::Stage->opensWithoutCredentials('mode-stage'))->toBeTrue()
        ->and(RunMode::Stage->opensWithoutCredentials('mode-other'))->toBeFalse()
        ->and(RunMode::Beta->opensWithoutCredentials('mode-stage'))->toBeFalse()
        ->and(RunMode::Production->opensWithoutCredentials('demo'))->toBeFalse();
});

it('hides a stage-only route in the other modes as if it did not exist', function (): void {
    Route::get('/api/v1/test/stage-only', fn (): array => ['ok' => true])->middleware('run-mode:stage');

    $absent = $this->getJson('/api/v1/test/no-such-route');
    $hidden = $this->getJson('/api/v1/test/stage-only');
    $hidden->assertNotFound()->assertHeader('Content-Type', 'application/problem+json');
    $ignore = ['instance' => 1, 'requestId' => 1, 'detail' => 1];
    expect(array_diff_key($hidden->json(), $ignore))->toBe(array_diff_key($absent->json(), $ignore))
        ->and($absent->json('detail'))->toBe('No static resource api/v1/test/no-such-route.')
        ->and($hidden->json('detail'))->toBe('No static resource api/v1/test/stage-only.');

    $this->app->instance(RunMode::class, RunMode::Stage);
    $this->getJson('/api/v1/test/stage-only')->assertOk()->assertExactJson(['ok' => true]);
});
