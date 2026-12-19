<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Api;

use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;

/** A tenant as the platform console lists it (Kotlin `TenantSummary`). */
final readonly class TenantSummary
{
    /** @param array<string, string|null> $name */
    public function __construct(
        public string $id,
        public string $code,
        public array $name,
        public InstitutionType $institutionType,
        public string $status,
        public string $deployment,
        public ?string $planKey,
        public CarbonImmutable $createdAt,
        public int $version,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'code' => $this->code, 'name' => $this->name, 'institutionType' => $this->institutionType->value, 'status' => $this->status,
            'deployment' => $this->deployment, 'planKey' => $this->planKey, 'createdAt' => Instant::toJson($this->createdAt), 'version' => $this->version,
        ];
    }
}
