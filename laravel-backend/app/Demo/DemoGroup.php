<?php

declare(strict_types=1);

namespace App\Demo;

/** A class, or a tutor's group: its students and who teaches them what. */
final class DemoGroup
{
    /** @var list<DemoPupil> */
    public array $pupils = [];

    /** @var array<string, array{assignment: string, teacher: string, quality: float}> subject code => teaching */
    public array $teaching = [];

    public function __construct(public readonly string $code, public readonly string $id) {}
}
