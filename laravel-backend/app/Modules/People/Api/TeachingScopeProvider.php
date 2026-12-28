<?php

declare(strict_types=1);

namespace App\Modules\People\Api;

use Carbon\CarbonImmutable;

/**
 * Implemented by the curriculum module (Kotlin `TeachingScopeProvider`): what a teacher (staff
 * id) teaches now, for the ASSIGNMENTS data scope. Until it is bound, teachers see no students.
 */
interface TeachingScopeProvider
{
    /** @return list<string> class ids */
    public function classesOf(string $teacherId, CarbonImmutable $day): array;

    /** @return list<string> student ids */
    public function electiveStudentsOf(string $teacherId, CarbonImmutable $day): array;

    /** Weekly periods of the teacher's active assignments (R3.2 current workload). */
    public function weeklyPeriodsOf(string $teacherId, CarbonImmutable $day): int;
}
