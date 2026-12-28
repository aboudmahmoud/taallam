<?php

declare(strict_types=1);

namespace App\Platform\Imports;

/** One column of an import template; key, Arabic and English labels are matched against the header row. */
final readonly class ImportColumn
{
    /** @param array{ar: string, en: string|null} $label */
    public function __construct(public string $key, public array $label, public bool $required = false, public string $example = '') {}

    public static function of(string $key, string $ar, string $en, bool $required = false, string $example = ''): self
    {
        return new self($key, ['ar' => $ar, 'en' => $en], $required, $example);
    }
}
