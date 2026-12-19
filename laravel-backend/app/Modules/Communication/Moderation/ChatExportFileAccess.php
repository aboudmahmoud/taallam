<?php

declare(strict_types=1);

namespace App\Modules\Communication\Moderation;

use App\Modules\Files\Api\FileAccessResolver;

/** A chat export is readable only by the person who asked for it. */
final readonly class ChatExportFileAccess implements FileAccessResolver
{
    public function __construct(private ModerationService $moderation) {}

    public function canRead(string $fileId): ?bool
    {
        return $this->moderation->canRead($fileId);
    }
}
