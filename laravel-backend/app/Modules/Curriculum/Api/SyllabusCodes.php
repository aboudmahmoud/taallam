<?php

declare(strict_types=1);

namespace App\Modules\Curriculum\Api;

/** Units and lessons of a subject by code (Kotlin `SyllabusCodes`). */
final readonly class SyllabusCodes
{
    /**
     * @param  array<string, SyllabusNodeInfo>  $units
     * @param  array<string, SyllabusNodeInfo>  $lessons
     */
    public function __construct(public array $units, public array $lessons) {}
}
