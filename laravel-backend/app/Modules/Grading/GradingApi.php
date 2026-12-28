<?php

declare(strict_types=1);

namespace App\Modules\Grading;

use App\Modules\Academic\AcademicApi;
use App\Modules\Grading\Results\ResultService;
use App\Modules\People\PeopleApi;
use App\Platform\Tenancy\TenantDB;

/** What other modules may ask the grading module (Kotlin `GradingApi`). */
final readonly class GradingApi
{
    public function __construct(private ResultService $results, private PeopleApi $people, private AcademicApi $academic) {}

    /**
     * The letter each percentage earns under the grading scheme of the student's current class (the most specific of
     * grade and subject). Subjects whose scheme has no letters are left out.
     *
     * @param  array<string, float>  $percentBySubject
     * @return array<string, string>
     */
    public function letters(string $studentId, array $percentBySubject): array
    {
        if ($percentBySubject === []) {
            return [];
        }

        return TenantDB::transaction(function () use ($studentId, $percentBySubject): array {
            $classId = $this->people->currentClasses([$studentId])[$studentId] ?? null;
            $class = $classId === null ? null : $this->academic->classInfo($classId);

            return $class === null ? [] : $this->results->letters($class->academicYearId, $class->gradeNodeId, $percentBySubject);
        });
    }
}
