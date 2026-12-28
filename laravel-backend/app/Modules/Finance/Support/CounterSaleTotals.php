<?php

declare(strict_types=1);

namespace App\Modules\Finance\Support;

use App\Platform\Tenancy\TenantDB;

/** Counter sales (books, uniforms) a shift took, by method (Kotlin `CounterSalesService.totals`). */
final readonly class CounterSaleTotals
{
    /** @return array<string, int> */
    public function of(string $shiftId): array
    {
        $out = [];
        foreach (TenantDB::table('finance_counter_sale')->where('shift_id', $shiftId)->whereNull('voided_at')->groupBy('method')
            ->select(['method'])->selectRaw('sum(amount_minor) as total')->get() as $r) {
            $out[(string) $r->method] = (int) $r->total;
        }

        return $out;
    }
}
