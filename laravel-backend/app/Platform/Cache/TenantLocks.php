<?php

declare(strict_types=1);

namespace App\Platform\Cache;

use App\Platform\Tenancy\TenantContext;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use LogicException;

/**
 * Named locks of the current tenant on the database cache store (03 §4.6: modules never use the Cache facade; keys
 * are prefixed `t:{tenantId}:`). Stands in for Kotlin's advisory locks where a job must run once at a time.
 */
final readonly class TenantLocks
{
    public function __construct(private TenantContext $context) {}

    public function lock(string $name, int $seconds): Lock
    {
        $store = Cache::store('database')->getStore();
        if (! $store instanceof LockProvider) {
            throw new LogicException('The database cache store must provide locks');
        }

        return $store->lock('t:'.$this->context->tenantId().':'.$name, $seconds);
    }
}
