<?php

declare(strict_types=1);

namespace App\Modules\Files\Api;

/** Kotlin `StoredFile`. */
final readonly class StoredFile
{
    public function __construct(
        public string $id,
        public string $fileName,
        public string $mime,
        public ?int $size,
        public FileStatus $status,
        public FilePurpose $purpose,
        public ?string $ownerUserId,
        public ?string $sha256 = null,
    ) {}
}
