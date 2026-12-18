<?php

declare(strict_types=1);

namespace App\Modules\People\Integration;

use App\Modules\Academic\AcademicApi;
use App\Modules\Identity\Api\ScopeDataProvider;
use App\Modules\People\Api\TeachingScopeProvider;
use App\Modules\People\Models\Student;
use App\Modules\People\Models\StudentGuardian;
use Carbon\CarbonImmutable;

/** Resolves person-based data scopes for the identity module (Kotlin `PeopleScopeData`). */
final readonly class PeopleScopeData implements ScopeDataProvider
{
    public function __construct(private AcademicApi $academic) {}

    /** Only links with can_view and students that are not alumni: a guardian without view rights sees nothing (R2.1). */
    public function childrenOfGuardian(string $guardianPersonId): array
    {
        $ids = StudentGuardian::query()->where('guardian_id', $guardianPersonId)->where('can_view', true)->pluck('student_id')->all();

        return $ids === [] ? [] : array_values(Student::query()->whereIn('id', $ids)->where('status', '<>', 'ALUMNI')->orderBy('id')->pluck('id')->all());
    }

    public function departmentSubjects(string $departmentId): array
    {
        return $this->academic->departmentScope($departmentId)->subjectIds;
    }

    public function departmentBranches(string $departmentId): array
    {
        return $this->academic->departmentScope($departmentId)->branchIds;
    }

    public function teacherClasses(string $teacherPersonId): array
    {
        return app()->bound(TeachingScopeProvider::class)
            ? resolve(TeachingScopeProvider::class)->classesOf($teacherPersonId, CarbonImmutable::now('UTC')->startOfDay())
            : [];
    }
}
