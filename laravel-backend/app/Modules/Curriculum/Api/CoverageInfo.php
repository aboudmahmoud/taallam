<?php

declare(strict_types=1);

namespace App\Modules\Curriculum\Api;

/** Coverage of one teaching plan on a day (Kotlin `CoverageInfo`, R5.4). */
final readonly class CoverageInfo
{
    public function __construct(
        public string $classSectionId,
        public string $subjectId,
        public ?string $teacherId,
        public int $plannedToDate,
        public int $taughtToDate,
        public int $totalLessons,
        public string $status,
    ) {}
}
