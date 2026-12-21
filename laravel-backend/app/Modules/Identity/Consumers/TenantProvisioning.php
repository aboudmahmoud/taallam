<?php

declare(strict_types=1);

namespace App\Modules\Identity\Consumers;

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
        $email = $payload['ownerEmail'] ?? null;
        $this->identity->provisionOwner((string) ($payload['ownerName'] ?? ''), (string) ($payload['ownerPhone'] ?? ''), is_string($email) ? $email : null);
    }
}
