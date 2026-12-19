<?php

declare(strict_types=1);

namespace App\Modules\Content\Library;

use App\Modules\Content\Homework\HomeworkService;
use App\Modules\Files\Api\FileAccessResolver;
use App\Platform\Tenancy\TenantDB;

/** Grants downloads of files attached to content or homework the caller may see (Kotlin `ContentFileAccess`). */
final readonly class ContentFileAccess implements FileAccessResolver
{
    public function __construct(private ContentService $content, private HomeworkService $homework) {}

    public function canRead(string $fileId): ?bool
    {
        $id = strtolower($fileId);
        $items = TenantDB::table('content_item')->whereNull('deleted_at')
            ->where(static fn ($q) => $q->whereJsonContains('file_ids', $id)->orWhere('body', 'like', '%'.$id.'%'))->pluck('id');
        $versions = TenantDB::table('content_item_version')
            ->where(static fn ($q) => $q->whereJsonContains('file_ids', $id)->orWhere('body', 'like', '%'.$id.'%'))->pluck('item_id');
        $itemIds = array_values(array_unique(array_map(strval(...), [...$items->all(), ...$versions->all()])));
        $fromContent = $this->content->canReadFile($itemIds);
        if ($fromContent === true) {
            return true;
        }
        $fromHomework = $this->homework->canReadFile($fileId);

        return match (true) {
            $fromHomework === true => true,
            $fromContent === false || $fromHomework === false => false,
            default => null,
        };
    }
}
