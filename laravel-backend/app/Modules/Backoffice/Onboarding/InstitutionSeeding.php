<?php

declare(strict_types=1);

namespace App\Modules\Backoffice\Onboarding;

use App\Modules\Tenancy\Api\InstitutionSeeder;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Tenancy\SystemAccess;
use App\Platform\Tenancy\TenantDB;
use RuntimeException;

/**
 * Runs the modules' seeders over a template inside the new institution, as its system with the operator's user, in one
 * transaction (Kotlin `tx.asSystem(info.id, operator) { seeders… }`). Allow-listed in `tenancy.system_callers`.
 */
final readonly class InstitutionSeeding
{
    /** @param iterable<InstitutionSeeder> $seeders */
    public function __construct(private TenancyApi $tenancy, private SystemAccess $system, private iterable $seeders) {}

    /** @param array<string, mixed> $template */
    public function seed(string $tenantId, array $template, string $operatorId): void
    {
        $seeders = [...$this->seeders];
        usort($seeders, static fn (InstitutionSeeder $a, InstitutionSeeder $b): int => $a->order() <=> $b->order());
        $this->system->asSystem($tenantId, 'institution template', fn () => TenantDB::transaction(function () use ($seeders, $template): void {
            $branch = $this->tenancy->branchIds()[0] ?? throw new RuntimeException('The institution has no branch');
            foreach ($seeders as $s) {
                $part = $template[$s->section()] ?? null;
                if (is_array($part)) {
                    /** @var array<string, mixed> $part */
                    $s->seed($part, $branch);
                }
            }
        }), $operatorId);
    }
}
