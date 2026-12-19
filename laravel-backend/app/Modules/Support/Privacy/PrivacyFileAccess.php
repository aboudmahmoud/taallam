<?php

declare(strict_types=1);

namespace App\Modules\Support\Privacy;

use App\Modules\Files\Api\FileAccessResolver;

/** The file answering a data request: the office and the person who asked. */
final readonly class PrivacyFileAccess implements FileAccessResolver
{
    public function __construct(private PrivacyService $privacy) {}

    public function canRead(string $fileId): ?bool
    {
        return $this->privacy->canReadFile($fileId);
    }
}
