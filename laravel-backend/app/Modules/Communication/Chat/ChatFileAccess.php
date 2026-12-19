<?php

declare(strict_types=1);

namespace App\Modules\Communication\Chat;

use App\Modules\Files\Api\FileAccessResolver;

/** Members of a conversation read the files attached to its messages. */
final readonly class ChatFileAccess implements FileAccessResolver
{
    public function __construct(private ChatService $chat) {}

    public function canRead(string $fileId): ?bool
    {
        return $this->chat->canReadFile($fileId);
    }
}
