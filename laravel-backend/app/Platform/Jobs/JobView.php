<?php

declare(strict_types=1);

namespace App\Platform\Jobs;

use JsonSerializable;

/**
 * Contract schema `Job`, plus `result` for jobs whose outcome is a document (Kotlin `JobView`).
 * Members are written as Jackson does, nulls included; `createdBy` is not exposed.
 */
final readonly class JobView implements JsonSerializable
{
    /**
     * @param  array<string, mixed>|null  $error
     * @param  array<string, mixed>|null  $result
     */
    public function __construct(
        public string $id,
        public string $kind,
        public JobStatus $status,
        public int $progress,
        public ?string $resultFileId = null,
        public ?array $error = null,
        public ?array $result = null,
        public ?string $createdBy = null,
    ) {}

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'status' => $this->status->value,
            'progress' => $this->progress,
            'resultFileId' => $this->resultFileId,
            'error' => $this->error,
            'result' => $this->result,
        ];
    }
}
