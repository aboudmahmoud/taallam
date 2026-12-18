<?php

declare(strict_types=1);

namespace App\Platform\Imports;

use JsonSerializable;

final readonly class ImportError implements JsonSerializable
{
    public function __construct(public string $column, public string $code, public string $message) {}

    /** @return array{column: string, code: string, message: string} */
    public function jsonSerialize(): array
    {
        return ['column' => $this->column, 'code' => $this->code, 'message' => $this->message];
    }
}
