<?php

declare(strict_types=1);

namespace App\Modules\Files\Storage;

/** Blob store for file content. Keys follow `tenants/{tenantId}/{purpose}/{yyyy}/{mm}/{uuid}`. */
interface FileStorage
{
    /**
     * Writes the content read from `$content` under `$key`; returns the number of plaintext bytes.
     * Throws {@see TooLarge} when more than `$maxBytes` arrive. `$onPlain` sees every plain chunk.
     *
     * @param  resource  $content
     * @param  callable(string): void  $onPlain
     */
    public function put(string $key, $content, int $maxBytes, callable $onPlain): int;

    /**
     * The decrypted content, as a stream positioned at its start.
     *
     * @return resource
     */
    public function get(string $key);

    public function delete(string $key): void;
}
