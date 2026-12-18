<?php

declare(strict_types=1);

namespace App\Modules\Identity\Api;

/**
 * Data needed to resolve scopes that live in other modules (Kotlin `ScopeDataProvider`): children
 * of a guardian, subjects and branches of a department. The people and curriculum modules bind
 * theirs; until then every answer is empty, so the scope is empty (fail closed).
 */
interface ScopeDataProvider
{
    /** @return list<string> class sections the teacher person currently teaches */
    public function teacherClasses(string $teacherPersonId): array;

    /** @return list<string> student ids */
    public function childrenOfGuardian(string $guardianPersonId): array;

    /** @return list<string> subject ids */
    public function departmentSubjects(string $departmentId): array;

    /** @return list<string> branch ids */
    public function departmentBranches(string $departmentId): array;
}
