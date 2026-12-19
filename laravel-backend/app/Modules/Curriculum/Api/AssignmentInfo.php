<?php

declare(strict_types=1);

namespace App\Modules\Curriculum\Api;

use Carbon\CarbonImmutable;

/** A teaching assignment for other modules (Kotlin `AssignmentInfo`). */
final readonly class AssignmentInfo
{
    public function __construct(
        public string $id,
        public string $academicYearId,
        public string $teacherId,
        public string $subjectId,
        public ?string $classSectionId,
        public ?string $electiveGroupId,
        public string $role,
        public CarbonImmutable $validFrom,
        public ?CarbonImmutable $validTo,
    ) {}
}
