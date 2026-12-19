<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use Carbon\CarbonImmutable;

/** An external learner (Kotlin `ExternalLearnerRow`, R26.2). */
final readonly class ExternalLearner
{
    public function __construct(
        public string $id,
        public string $userId,
        public string $fullName,
        public string $phone,
        public CarbonImmutable $birthDate,
        public string $homeBranchId,
        public ?string $guardianPhone,
        public ?string $guardianUserId,
        public ?string $guardianConsentId,
        public ?string $guardianChallengeId,
    ) {}

    public function isMinor(CarbonImmutable $today): bool
    {
        return $this->birthDate->addYears(18)->isAfter($today);
    }
}
