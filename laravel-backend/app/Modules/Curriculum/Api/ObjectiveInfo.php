<?php

declare(strict_types=1);

namespace App\Modules\Curriculum\Api;

/** A learning objective of a syllabus lesson (Kotlin `ObjectiveInfo`, R5.1). */
final readonly class ObjectiveInfo
{
    /** @param array<string, string> $text */
    public function __construct(public string $id, public string $lessonId, public string $code, public array $text) {}
}
