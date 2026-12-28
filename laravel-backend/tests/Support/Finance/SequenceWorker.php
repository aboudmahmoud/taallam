<?php

declare(strict_types=1);

namespace Tests\Support\Finance;

use App\Modules\Finance\Support\NumberSequences;
use App\Platform\Tenancy\RequestContext;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use Illuminate\Support\Sleep;
use RuntimeException;

/** One worker of ReceiptSequenceTest: takes numbers in its own transactions, rolling every `$rollbackEvery`-th back. */
final class SequenceWorker
{
    /** @return list<int> the numbers of the committed transactions */
    public static function run(string $tenantId, string $scope, int $count, int $rollbackEvery, int $worker): array
    {
        $sequences = resolve(NumberSequences::class);
        $committed = [];
        // The tenant context directly, not asSystem: that audits each elevation, and audit rows cannot be removed.
        resolve(TenantContext::class)->set(new RequestContext($tenantId));
        for ($i = 1; $i <= $count; $i++) {
            $rollback = ($i + $worker) % $rollbackEvery === 0;
            try {
                $n = TenantDB::transaction(static function () use ($sequences, $scope, $rollback): int {
                    $n = $sequences->next($scope);
                    Sleep::usleep(random_int(0, 2000));
                    if ($rollback) {
                        throw new RuntimeException('rollback');
                    }

                    return $n;
                }, 5);
                $committed[] = $n;
            } catch (RuntimeException) {
            }
        }

        return $committed;
    }
}
