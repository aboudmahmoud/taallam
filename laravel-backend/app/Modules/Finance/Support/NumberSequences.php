<?php

declare(strict_types=1);

namespace App\Modules\Finance\Support;

use App\Platform\Tenancy\TenantDB;
use Illuminate\Database\Query\Expression;
use InvalidArgumentException;
use LogicException;

/**
 * Gap-free counters (Kotlin `NumberSequences`, ADR-0015): `insert … on duplicate key update` takes a row lock held to
 * commit, so concurrent callers queue and a rolled-back transaction leaves no hole. Must run inside the caller's tenant
 * transaction.
 */
final readonly class NumberSequences
{
    public const string TABLE = 'finance_number_sequence';

    public function next(string $scope): int
    {
        return $this->reserve($scope, 1)[0];
    }

    /** @return array{int, int} the first and last number reserved */
    public function reserve(string $scope, int $count): array
    {
        if ($count <= 0 || $count > 1_000_000) {
            throw new InvalidArgumentException('count must be positive');
        }
        $increment = 'next_value + '.$count;
        TenantDB::upsert(self::TABLE, ['scope' => $scope, 'next_value' => $count + 1], ['tenant_id', 'scope'], ['next_value' => new Expression($increment)]); // @phpstan-ignore argument.type (the count is a checked int)
        // The upsert holds the row lock until commit: this read sees our own increment.
        $end = TenantDB::table(self::TABLE)->where('scope', $scope)->value('next_value');
        if (! is_numeric($end)) {
            throw new LogicException("Sequence {$scope} vanished");
        }

        return [(int) $end - $count, (int) $end - 1];
    }
}
