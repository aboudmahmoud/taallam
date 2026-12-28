<?php

declare(strict_types=1);

namespace App\Platform\Cache;

use App\Platform\Tenancy\TenantContext;
use Closure;
use DateInterval;
use DateTimeImmutable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Keeps the result of a heavy report for a short time (`taallam.analytics.result_cache`, 30 seconds by default), shared
 * by the people of one institution whose scope and permissions are the same: they would get the same answer (Kotlin
 * `ResultCache`). People who ask for a report that is being computed wait for it instead of computing it again. A result
 * may therefore be that much behind.
 *
 * The whole scope and every permission are part of the key, so a result never reaches somebody whose own request could
 * have been refused or narrower. Refusals are not kept. Unlike Kotlin's per-server Caffeine cache, results live in the
 * default cache store, so every server of the deployment shares them.
 */
final readonly class ResultCache
{
    public function __construct(private TenantContext $context) {}

    /**
     * @template T
     *
     * @param  list<mixed>  $args
     * @param  Closure(): T  $compute
     * @return T
     */
    public function get(string $report, array $args, Closure $compute): mixed
    {
        $ttl = self::seconds();
        if ($ttl <= 0) {
            return $compute();
        }
        $ctx = $this->context->require();
        $tenant = $ctx->requireTenant();
        $permissions = $ctx->permissions;
        sort($permissions);
        $key = 'rc:'.$tenant.':'.self::generation($tenant).':'.hash('sha256', json_encode([$ctx->scope, $permissions, $report, $args], JSON_THROW_ON_ERROR));
        $store = Cache::store();
        $hit = $store->get($key);
        if (is_array($hit) && array_key_exists('v', $hit)) {
            return $hit['v'];
        }
        $locks = $store->getStore();
        if (! $locks instanceof LockProvider) {
            $value = $compute();
            $store->put($key, ['v' => $value], $ttl);

            return $value;
        }

        return $locks->lock($key.':lock', 60)->block(60, static function () use ($store, $key, $compute, $ttl): mixed {
            $again = $store->get($key);
            if (is_array($again) && array_key_exists('v', $again)) {
                return $again['v'];
            }
            $value = $compute();
            $store->put($key, ['v' => $value], $ttl);

            return $value;
        });
    }

    /** Forgets what is kept for an institution, after its figures were rebuilt. */
    public function clear(string $tenantId): void
    {
        Cache::store()->forever('rc:'.$tenantId.':gen', self::generation($tenantId) + 1);
    }

    private static function generation(string $tenantId): int
    {
        $g = Cache::store()->get('rc:'.$tenantId.':gen');

        return is_int($g) ? $g : 0;
    }

    private static function seconds(): int
    {
        $v = config('taallam.analytics.result_cache', 'PT30S');
        try {
            $from = new DateTimeImmutable('@0');

            return is_string($v) ? $from->add(new DateInterval($v))->getTimestamp() : (int) $v;
        } catch (Throwable) {
            return 30;
        }
    }
}
