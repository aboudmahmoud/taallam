<?php

declare(strict_types=1);

namespace App\Modules\Finance\Api;

/**
 * Lets finance bill payers that another module owns (Kotlin `ExternalPayers`). Implemented by the booking module and tagged
 * with {@see self::TAG}; finance treats such a payer like a student of its branch (branch staff, or the payer themself).
 */
interface ExternalPayers
{
    public const string TAG = 'finance.external-payers';

    /**
     * @param  list<string>  $ids
     * @return array<string, ExternalPayer>
     */
    public function find(array $ids): array;
}
