<?php

declare(strict_types=1);

namespace App\Providers;

use App\Platform\Audit\AuditTrail;
use App\Platform\Audit\DatabaseAuditTrail;
use App\Platform\Console\PurgeIdempotencyKeys;
use App\Platform\Console\PurgeSyncOps;
use App\Platform\Console\RelayOutbox;
use App\Platform\Console\ReleaseDelayedEvents;
use App\Platform\Crypto\FieldEncryptor;
use App\Platform\Outbox\OutboxConsumers;
use App\Platform\Queue\RestoreTenantContext;
use App\Platform\Realtime\Console\ServeRealtime;
use App\Platform\Realtime\Drivers\DatabaseRealtimeBus;
use App\Platform\Realtime\Drivers\RedisRealtimeBus;
use App\Platform\Realtime\Gateway\RealtimeApplication;
use App\Platform\Realtime\Gateway\StompGateway;
use App\Platform\Realtime\NullRealtimeBus;
use App\Platform\Realtime\RealtimeBus;
use App\Platform\RunMode;
use App\Platform\Sync\SyncCollection;
use App\Platform\Sync\SyncOpHandler;
use App\Platform\Sync\SyncService;
use App\Platform\Tenancy\AnonymousOnly;
use App\Platform\Tenancy\Contracts\RequestAuthenticator;
use App\Platform\Tenancy\Contracts\TenantCodeResolver;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

/**
 * Wires the platform kernel (03 §3 app/Platform).
 */
final class PlatformServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped: a fresh, empty context per request and per queued job (the worker forgets scoped instances).
        $this->app->scoped(TenantContext::class);

        $this->app->scoped(AuditTrail::class, DatabaseAuditTrail::class);

        $this->app->singletonIf(RequestAuthenticator::class, AnonymousOnly::class);
        $this->app->singletonIf(TenantCodeResolver::class, AnonymousOnly::class);
        $this->app->singleton(RestoreTenantContext::class);
        $this->app->singleton(OutboxConsumers::class);
        $this->app->singletonIf(RealtimeBus::class, static fn (): RealtimeBus => match ((string) config('taallam.realtime.bus', 'database')) {
            'null' => new NullRealtimeBus,
            'redis' => self::redisBus((string) config('taallam.realtime.redis_connection', 'default')),
            default => new DatabaseRealtimeBus((int) config('taallam.realtime.keep_seconds', 300)),
        });
        $this->app->bind(StompGateway::class, static fn (Application $app): StompGateway => new StompGateway(
            $app->make(RealtimeApplication::class), $app->make(RequestAuthenticator::class), $app->make(TenantContext::class), $app->make(RealtimeBus::class),
            array_values(array_map(strval(...), (array) config('taallam.cors.allowed_origins', []))), '/ws',
            (int) config('taallam.realtime.heartbeat_ms', 10_000), (int) config('taallam.realtime.presence_seconds', 30),
        ));
        $this->app->when(SyncService::class)->needs('$collections')->giveTagged(SyncCollection::TAG);
        $this->app->when(SyncService::class)->needs('$handlers')->giveTagged(SyncOpHandler::TAG);
        // A mode that is not stage, beta or production stops the application, as in Kotlin.
        $this->app->instance(RunMode::class, RunMode::current());
        $this->app->singleton(FieldEncryptor::class, fn (): FieldEncryptor => self::fieldEncryptor());
    }

    /** The Redis bus on a connection of `database.redis`: PUBLISH through Laravel's client, SUBSCRIBE on a socket of its own. */
    private static function redisBus(string $connection): RedisRealtimeBus
    {
        /** @var array{host?: string, port?: int|string, username?: string|null, password?: string|null} $c */
        $c = (array) config("database.redis.{$connection}", []);

        return new RedisRealtimeBus(
            static fn (string $channel, string $message): mixed => Redis::connection($connection)->publish($channel, $message),
            (string) ($c['host'] ?? '127.0.0.1'), (int) ($c['port'] ?? 6379), $c['username'] ?? null, $c['password'] ?? null,
        );
    }

    public function boot(): void
    {
        $this->app->make(RestoreTenantContext::class)->register($this->app->make('events'));

        // As Kotlin, a guarded (production) server does not serve without its field key. Console
        // runs (composer's package:discover, migrations) only fail when they need the key.
        if (! $this->app->runningInConsole()) {
            $this->app->make(FieldEncryptor::class);
        }

        if ($this->app->runningInConsole()) {
            $this->commands([PurgeIdempotencyKeys::class, PurgeSyncOps::class, RelayOutbox::class, ReleaseDelayedEvents::class, ServeRealtime::class]);
        }
    }

    /**
     * The field key is required when the sign-in is guarded (production); elsewhere an
     * ephemeral key is used with a warning, as in Kotlin `CoreBeans`.
     */
    public static function fieldEncryptor(): FieldEncryptor
    {
        $key = config('taallam.security.field_key');
        if (is_string($key) && trim($key) !== '') {
            return new FieldEncryptor(trim($key));
        }
        if (RunMode::current()->guarded()) {
            throw new RuntimeException('Set TAALLAM_FIELD_KEY (openssl rand -base64 32): without it, encrypted data is lost at the next restart');
        }
        Log::warning('taallam.security.field_key is not set: using an ephemeral key (development only; encrypted data will not survive restarts)');

        return new FieldEncryptor(FieldEncryptor::generateKey());
    }
}
