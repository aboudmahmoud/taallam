<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Api;

/**
 * Fills a newly onboarded institution from its type's template (Kotlin `InstitutionSeeder`, R33.1). Each module seeds its
 * own part from its section of the template, in order, inside the new tenant as its system. Must skip what already exists,
 * so an interrupted onboarding can run again. Tagged {@see self::TAG}.
 */
interface InstitutionSeeder
{
    public const string TAG = 'tenancy.institution-seeders';

    public function section(): string;

    public function order(): int;

    /** @param array<string, mixed> $part */
    public function seed(array $part, string $branchId): void;
}
