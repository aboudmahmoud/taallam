<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Api;

final readonly class BranchInfo
{
    /** @param array<string, string|null> $name */
    public function __construct(public string $id, public string $code, public array $name) {}
}
