<?php

declare(strict_types=1);

namespace App\Modules\Curriculum\Api;

/** A syllabus unit or lesson with the subject and grade it belongs to (Kotlin `SyllabusNodeInfo`); for a unit, unitId is its id. */
final readonly class SyllabusNodeInfo
{
    /** @param array<string, string> $title */
    public function __construct(
        public string $id,
        public string $syllabusId,
        public string $unitId,
        public string $subjectId,
        public string $gradeNodeId,
        public string $code,
        public array $title,
    ) {}
}
