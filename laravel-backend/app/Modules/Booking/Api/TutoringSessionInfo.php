<?php

declare(strict_types=1);

namespace App\Modules\Booking\Api;

use Carbon\CarbonImmutable;

/** A scheduled tutoring session for live classes (Kotlin `TutoringSessionInfo`). */
final readonly class TutoringSessionInfo
{
    /**
     * @param  array{ar: string, en: string|null}  $title
     * @param  list<string>  $learnerIds  learners with a confirmed (or attended) seat
     */
    public function __construct(
        public string $id,
        public string $branchId,
        public string $teacherId,
        public array $title,
        public CarbonImmutable $startsAt,
        public CarbonImmutable $endsAt,
        public array $learnerIds,
    ) {}
}
