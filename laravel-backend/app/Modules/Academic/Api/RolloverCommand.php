<?php

declare(strict_types=1);

namespace App\Modules\Academic\Api;

/** Kotlin `RolloverCommand`. */
final readonly class RolloverCommand
{
    /** @param list<RolloverException> $exceptions */
    public function __construct(
        public string $targetAcademicYearId,
        public bool $dryRun,
        public string $promotionRule = 'ALL',
        public bool $copyClasses = true,
        public array $exceptions = [],
    ) {}
}
