<?php

declare(strict_types=1);

namespace App\Modules\People\Api;

/** Implemented by the grading module: whether each student passed a year (rollover rule PASSED_ONLY). */
interface PromotionDecisions
{
    /**
     * @param  list<string>  $studentIds
     * @return array<string, bool>
     */
    public function passed(array $studentIds, string $academicYearId): array;
}
