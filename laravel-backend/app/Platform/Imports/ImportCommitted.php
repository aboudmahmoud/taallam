<?php

declare(strict_types=1);

namespace App\Platform\Imports;

final readonly class ImportCommitted
{
    public function __construct(public ImportRowOutcome $outcome, public ?string $id) {}

    public static function created(string $id): self
    {
        return new self(ImportRowOutcome::Created, $id);
    }
}
