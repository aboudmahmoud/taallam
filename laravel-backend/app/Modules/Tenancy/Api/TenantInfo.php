<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Api;

/** A tenant as other modules see it (Kotlin `TenantInfo`). `name` is a LocalizedText (`{ar, en?}`). */
final readonly class TenantInfo
{
    /** @param array<string, string|null> $name */
    public function __construct(
        public string $id,
        public string $code,
        public array $name,
        public InstitutionType $institutionType,
        public string $status,
        public TenantSettings $settings,
    ) {}
}
