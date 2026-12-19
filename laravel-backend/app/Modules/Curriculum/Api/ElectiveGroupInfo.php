<?php

declare(strict_types=1);

namespace App\Modules\Curriculum\Api;

/** An elective group for other modules (Kotlin `ElectiveGroupInfo`). */
final readonly class ElectiveGroupInfo
{
    /** @param array<string, string> $name */
    public function __construct(public string $id, public string $academicYearId, public string $subjectId, public array $name) {}
}
