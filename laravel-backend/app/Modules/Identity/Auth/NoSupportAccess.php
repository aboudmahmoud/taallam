<?php

declare(strict_types=1);

namespace App\Modules\Identity\Auth;

use App\Modules\Identity\Api\SupportAccessResolver;

/** No support sessions exist until the back office module binds its resolver. */
final class NoSupportAccess implements SupportAccessResolver
{
    public function permissions(string $tenantId, string $supportSessionId, string $operatorUserId): ?array
    {
        return null;
    }
}
