<?php

declare(strict_types=1);

namespace App\Modules\Nursery\Reports;

use App\Modules\Files\Api\FileAccessResolver;

/** Photos of reports and pickup authorizations (Kotlin `NurseryPhotoAccess`). */
final readonly class NurseryPhotoAccess implements FileAccessResolver
{
    public function __construct(private ReportService $reports) {}

    public function canRead(string $fileId): ?bool
    {
        return $this->reports->canReadPhoto($fileId);
    }
}
