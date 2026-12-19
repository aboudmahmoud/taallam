<?php

declare(strict_types=1);

namespace App\Modules\Finance\Fees;

use App\Modules\Tenancy\Api\InstitutionSeeder;

/** Seeds the fee catalogue from a template (Kotlin `FinanceSeeder`, R33.1). Amounts are the institution's to set. */
final readonly class FinanceSeeder implements InstitutionSeeder
{
    public function __construct(private FeeService $fees) {}

    public function section(): string
    {
        return 'finance';
    }

    public function order(): int
    {
        return 30;
    }

    public function seed(array $part, string $branchId): void
    {
        $have = array_column($this->fees->listItems(), 'code');
        foreach (is_array($part['feeItems'] ?? null) ? $part['feeItems'] : [] as $i) {
            if (! is_array($i) || in_array((string) $i['code'], $have, true)) {
                continue;
            }
            $name = is_array($i['name'] ?? null) ? $i['name'] : [];
            $this->fees->createItem((string) $i['code'], ['ar' => (string) ($name['ar'] ?? ''), 'en' => isset($name['en']) ? (string) $name['en'] : null],
                (string) $i['kind'], isset($i['optional']) ? (bool) $i['optional'] : null, null);
        }
    }
}
