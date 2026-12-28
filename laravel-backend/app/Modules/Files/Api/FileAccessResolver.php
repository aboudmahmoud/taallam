<?php

declare(strict_types=1);

namespace App\Modules\Files\Api;

/**
 * Lets the module that owns a record decide who may download a file attached to it
 * ("authorization is resolved against the owning entity"). Return true to grant, null when the
 * file is not yours. Implementations are tagged `files.access-resolvers`.
 */
interface FileAccessResolver
{
    public const string TAG = 'files.access-resolvers';

    public function canRead(string $fileId): ?bool;
}
