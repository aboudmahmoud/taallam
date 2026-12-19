<?php

declare(strict_types=1);

namespace App\Modules\Grading\Results;

use App\Modules\Academic\AcademicApi;
use App\Modules\Tenancy\Api\InstitutionSeeder;

/** Seeds the year-wide grading scheme from a template (Kotlin `GradingSeeder`, R33.1). */
final readonly class GradingSeeder implements InstitutionSeeder
{
    public function __construct(private ResultService $results, private AcademicApi $academic) {}

    public function section(): string
    {
        return 'grading';
    }

    public function order(): int
    {
        return 20;
    }

    public function seed(array $part, string $branchId): void
    {
        $year = $this->academic->activeYear($branchId);
        if ($year === null || $this->results->listSchemes($year->id, null, null) !== []) {
            return;
        }
        $this->results->createScheme(SchemeInput::fromBody([...$part, 'academicYearId' => $year->id]));
    }
}
