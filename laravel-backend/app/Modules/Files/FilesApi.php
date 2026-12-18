<?php

declare(strict_types=1);

namespace App\Modules\Files;

use App\Modules\Files\Api\FilePurpose;
use App\Modules\Files\Api\SignedFileLink;
use App\Modules\Files\Api\StoredFile;

/** Public interface of the files module (Kotlin `FilesApi`). All calls run in the current tenant. */
final readonly class FilesApi
{
    public function __construct(private FilesService $files) {}

    public function info(string $fileId): StoredFile
    {
        return $this->files->info($fileId);
    }

    /** @return resource the decrypted content of a READY file; the caller closes it */
    public function open(string $fileId)
    {
        return $this->files->open($fileId);
    }

    /** Stores server-generated content (exports, templates, cards) as a READY file owned by the current user. */
    public function store(string $fileName, string $mime, FilePurpose $purpose, string $content): StoredFile
    {
        return $this->files->store($fileName, $mime, $purpose, $content);
    }

    /**
     * A short-lived signed download link for a READY file, or null. The calling module must
     * already have decided that the caller may see the file.
     */
    public function signedUrl(string $fileId): ?string
    {
        return $this->signedLink($fileId)?->url;
    }

    public function signedLink(string $fileId): ?SignedFileLink
    {
        return $this->files->signedLink($fileId, app()->runningInConsole() ? '' : request()->root());
    }

    /**
     * @param  iterable<string>  $fileIds
     * @return array<string, StoredFile> unknown ids are skipped
     */
    public function infos(iterable $fileIds): array
    {
        return $this->files->infos($fileIds);
    }

    public function requireOwnReadyFile(string $fileId, ?FilePurpose $purpose = null): StoredFile
    {
        return $this->files->requireOwnReadyFile($fileId, $purpose);
    }
}
