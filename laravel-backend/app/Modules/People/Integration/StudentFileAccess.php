<?php

declare(strict_types=1);

namespace App\Modules\People\Integration;

use App\Modules\Files\Api\FileAccessResolver;
use App\Modules\People\Students\StudentRecords;

/** Downloads of documents attached to students follow the student's visibility (Kotlin `StudentFileAccess`). */
final readonly class StudentFileAccess implements FileAccessResolver
{
    public function __construct(private StudentRecords $records) {}

    public function canRead(string $fileId): ?bool
    {
        return $this->records->canReadFile($fileId);
    }
}
