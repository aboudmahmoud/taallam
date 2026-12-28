<?php

declare(strict_types=1);

namespace App\Modules\Addons\Forms;

use App\Modules\Files\Api\FileAccessResolver;

/** A file answered to a form is readable by those who read its answers (Kotlin `FormFileAccess`). */
final readonly class FormFileAccess implements FileAccessResolver
{
    public function __construct(private FormService $service) {}

    public function canRead(string $fileId): ?bool
    {
        return $this->service->canRead($fileId);
    }
}
