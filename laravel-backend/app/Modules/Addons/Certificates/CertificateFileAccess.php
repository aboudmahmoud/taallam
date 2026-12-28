<?php

declare(strict_types=1);

namespace App\Modules\Addons\Certificates;

use App\Modules\Files\Api\FileAccessResolver;

/** A certificate's PDF is read by whoever may see the certificate (Kotlin `CertificateFileAccess`). */
final readonly class CertificateFileAccess implements FileAccessResolver
{
    public function __construct(private CertificateService $service) {}

    public function canRead(string $fileId): ?bool
    {
        return $this->service->canRead($fileId);
    }
}
