<?php

declare(strict_types=1);

namespace App\Modules\University;

use App\Modules\Tenancy\Api\InstitutionSeeder;
use App\Modules\University\Rules\UniversityRules;
use App\Platform\Tenancy\TenantDB;

/** Seeds the grading scale, credit limits and standing rules from the institution template (Kotlin `UniversitySeeder`, R33.1). */
final readonly class UniversitySeeder implements InstitutionSeeder
{
    public function section(): string
    {
        return 'university';
    }

    public function order(): int
    {
        return 50;
    }

    public function seed(array $part, string $branchId): void
    {
        $rules = UniversityRules::fromArray(is_array($part['rules'] ?? null) ? $part['rules'] : []);
        $rules->validate();
        TenantDB::insertOrIgnore('university_setting', ['rules' => json_encode($rules->toArray(), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)]);
    }
}
