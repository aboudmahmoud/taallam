<?php

declare(strict_types=1);

namespace App\Modules\People\Students;

use App\Modules\People\Models\Student;

/**
 * Which students the caller may see (docs/02-permission-matrix.md §3), resolved once per call
 * (Kotlin `StudentScope`): ALL, NOTHING, BRANCHES (ids), STUDENTS (ids) or TEACHING (classes
 * the teacher teaches now plus elective-group members).
 */
final readonly class StudentScope
{
    public const string ALL = 'ALL';

    public const string NOTHING = 'NOTHING';

    public const string BRANCHES = 'BRANCHES';

    public const string STUDENTS = 'STUDENTS';

    public const string TEACHING = 'TEACHING';

    /**
     * @param  list<string>  $branchIds
     * @param  list<string>  $studentIds
     * @param  list<string>  $classIds
     */
    public function __construct(public string $kind, public array $branchIds = [], public array $studentIds = [], public array $classIds = []) {}

    public function allows(Student $student, ?string $currentClassId): bool
    {
        return match ($this->kind) {
            self::ALL => true,
            self::BRANCHES => in_array($student->branch_id, $this->branchIds, true),
            self::STUDENTS => in_array($student->id, $this->studentIds, true),
            self::TEACHING => ($currentClassId !== null && in_array($currentClassId, $this->classIds, true)) || in_array($student->id, $this->studentIds, true),
            default => false,
        };
    }
}
