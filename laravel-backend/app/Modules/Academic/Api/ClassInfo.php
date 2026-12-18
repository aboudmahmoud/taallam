<?php

declare(strict_types=1);

namespace App\Modules\Academic\Api;

/** A class as other modules see it. */
final readonly class ClassInfo
{
    /**
     * @param  array<string, string>  $name
     */
    public function __construct(
        public string $id,
        public string $code,
        public array $name,
        public string $gradeNodeId,
        public string $academicYearId,
        public string $branchId,
        public ?int $capacity,
        public ?string $homeroomTeacherId,
    ) {}
}
