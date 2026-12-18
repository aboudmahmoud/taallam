<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use App\Platform\Tenancy\Exceptions\TenantContextMissing;

/**
 * Who is calling and in which tenant / role context (Kotlin `RequestContext`). Immutable: a change of
 * context is a new instance set on {@see TenantContext}.
 *
 * `systemReason` is set for system actors (jobs, consumers, sweeps) and `platform` for platform
 * operator paths that may cross tenants (03 §5.1 L6).
 */
final readonly class RequestContext
{
    /**
     * @param  list<string>  $permissions
     */
    public function __construct(
        public ?string $tenantId,
        public ?string $userId = null,
        public ?string $assignmentId = null,
        public ?string $sessionId = null,
        public array $permissions = [],
        public AccessScope $scope = new AccessScope(AccessScope::NONE),
        public string $locale = 'ar',
        public ?string $requestId = null,
        public ?string $supportSessionId = null,
        public ?string $systemReason = null,
        public bool $platform = false,
    ) {}

    public function requireTenant(): string
    {
        return $this->tenantId ?? throw new TenantContextMissing('No tenant in context');
    }

    public function requireUser(): string
    {
        return $this->userId ?? throw new TenantContextMissing('No user in context');
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function with(array $changes): self
    {
        $values = get_object_vars($this);

        return new self(...array_replace($values, $changes));
    }

    /**
     * @param  array<string, mixed>  $data  as produced by {@see toArray()}
     */
    public static function fromArray(array $data): self
    {
        /** @var array<string, mixed> $scope */
        $scope = is_array($data['scope'] ?? null) ? $data['scope'] : ['kind' => AccessScope::NONE];
        $data['scope'] = AccessScope::fromArray($scope);

        return new self(...$data);
    }

    /**
     * Plain array for queue payloads.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $values = get_object_vars($this);
        $values['scope'] = get_object_vars($this->scope);

        return $values;
    }
}
