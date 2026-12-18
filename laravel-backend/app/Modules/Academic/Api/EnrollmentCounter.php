<?php

declare(strict_types=1);

namespace App\Modules\Academic\Api;

/** Implemented by the people module, which owns enrollments: currently enrolled students per class. */
interface EnrollmentCounter
{
    /**
     * @param  list<string>  $classIds
     * @return array<string, int>
     */
    public function enrolledCounts(array $classIds): array;
}
