<?php

declare(strict_types=1);

namespace App\Modules\Identity\Api;

/** The default {@see ScopeDataProvider}: nothing is known, so scopes that need data are empty. */
final class NoScopeData implements ScopeDataProvider
{
    public function teacherClasses(string $teacherPersonId): array
    {
        return [];
    }

    public function childrenOfGuardian(string $guardianPersonId): array
    {
        return [];
    }

    public function departmentSubjects(string $departmentId): array
    {
        return [];
    }

    public function departmentBranches(string $departmentId): array
    {
        return [];
    }
}
