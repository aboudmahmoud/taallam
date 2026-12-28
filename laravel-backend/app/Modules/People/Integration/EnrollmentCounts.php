<?php

declare(strict_types=1);

namespace App\Modules\People\Integration;

use App\Modules\Academic\Api\EnrollmentCounter;
use App\Modules\People\Models\Enrollment;

/** Open enrolments per class, for the academic module's ClassSection view (Kotlin `EnrollmentCounts`). */
final class EnrollmentCounts implements EnrollmentCounter
{
    public function enrolledCounts(array $classIds): array
    {
        if ($classIds === []) {
            return [];
        }

        /** @var array<string, int> */
        return Enrollment::query()->whereIn('class_section_id', $classIds)->whereNull('left_on')
            ->selectRaw('class_section_id, count(*) as n')->groupBy('class_section_id')->pluck('n', 'class_section_id')
            ->map(static fn (mixed $n): int => (int) $n)->all();
    }
}
