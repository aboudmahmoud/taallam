<?php

declare(strict_types=1);

namespace App\Modules\Identity\Consumers;

use App\Modules\Identity\Api\EnsureUser;
use App\Modules\Identity\Api\PersonType;
use App\Modules\Identity\Api\ScopeType;
use App\Modules\Identity\Users\IdentityService;
use App\Platform\Outbox\OutboxConsumer;
use App\Platform\Outbox\OutboxMessage;

/**
 * On `tenancy.tenant-provisioned` (Kotlin `TenantProvisioningListener`): seeds the system roles and
 * creates the owner account (invited; signs in by phone code) with the owner role.
 */
final readonly class TenantProvisioning implements OutboxConsumer
{
    public function __construct(private IdentityService $identity) {}

    public static function name(): string
    {
        return 'identity.provisioning';
    }

    public static function eventTypes(): array
    {
        return ['tenancy.tenant-provisioned'];
    }

    public function handle(OutboxMessage $message): void
    {
        $payload = $message->data();
        $this->identity->seedSystemRoles();
        $email = $payload['ownerEmail'] ?? null;
        $ownerId = $this->identity->ensureUser(new EnsureUser(
            displayName: (string) ($payload['ownerName'] ?? ''),
            phone: (string) ($payload['ownerPhone'] ?? ''),
            email: is_string($email) ? $email : null,
            personType: PersonType::Staff,
        ));
        $this->identity->grantSystemRole($ownerId, 'owner', ScopeType::Tenant, null);
    }
}
