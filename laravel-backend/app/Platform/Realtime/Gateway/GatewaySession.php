<?php

declare(strict_types=1);

namespace App\Platform\Realtime\Gateway;

use App\Platform\Tenancy\RequestContext;

/** One authenticated STOMP session: the context of its CONNECT, valid until the token expires. */
final readonly class GatewaySession
{
    public function __construct(public string $id, public RequestContext $context, public string $userId, public string $tenantId, public int $expiresAt) {}
}
