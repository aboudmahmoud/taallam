<?php

declare(strict_types=1);

namespace App\Platform\Imports;

/** One data row: values by column key (trimmed, blank → absent) and its 1-based spreadsheet row number. */
final readonly class ImportRow
{
    /** @param array<string, string> $values */
    public function __construct(public int $number, public array $values) {}

    public function get(string $key): ?string
    {
        return $this->values[$key] ?? null;
    }
}
