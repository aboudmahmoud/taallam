<?php

declare(strict_types=1);

namespace App\Modules\Grading\Cards;

use App\Modules\Files\Api\FileAccessResolver;

/** Learners download their released report cards; staff in scope download any (Kotlin `ReportCardFileAccess`). */
final readonly class ReportCardFileAccess implements FileAccessResolver
{
    public function __construct(private ReportCardService $service) {}

    public function canRead(string $fileId): ?bool
    {
        return $this->service->canRead($fileId);
    }
}
