<?php

declare(strict_types=1);

namespace App\Demo;

/** A student of the demonstration data and how they do: what makes one strong in a subject and another often away. */
final readonly class DemoPupil
{
    /**
     * @param  float  $ability  the usual mark, in percent
     * @param  float  $trend  points gained (or lost) over the term
     * @param  float  $presence  the chance of being there on a day
     * @param  array<string, float>  $subjects  points above or below the usual mark, per subject
     */
    public function __construct(
        public string $id,
        public float $ability,
        public float $trend,
        public float $presence,
        public array $subjects = [],
        public ?string $guardianPhone = null,
    ) {}
}
