<?php

declare(strict_types=1);

namespace App\Modules\Imports\Sheets;

use App\Platform\Imports\ImportColumn;
use App\Platform\Sheets\Xlsx;

/** The xlsx template of an entity: a data sheet with headers, and an instructions sheet (Kotlin `TemplateWriter`). */
final class TemplateWriter
{
    /** @param list<ImportColumn> $columns */
    public static function write(array $columns, string $locale): string
    {
        $en = str_starts_with($locale, 'en');
        $label = static fn (ImportColumn $c): string => ($en && $c->label['en'] !== null ? $c->label['en'] : $c->label['ar']).' ('.$c->key.')';
        $titles = $en ? ['Column', 'Required', 'Example'] : ['العمود', 'إلزامي', 'مثال'];

        return Xlsx::write([
            [
                'name' => $en ? 'Data' : 'البيانات', 'rtl' => ! $en, 'widths' => array_fill(0, count($columns), 22),
                'rows' => [array_map(static fn (ImportColumn $c): array => ['value' => $label($c), 'style' => $c->required ? 'required' : 'bold'], $columns)],
            ],
            [
                'name' => $en ? 'Instructions' : 'تعليمات', 'rtl' => ! $en, 'widths' => [30, 30, 30],
                'rows' => [
                    array_map(static fn (string $t): array => ['value' => $t, 'style' => 'bold'], $titles),
                    ...array_map(static fn (ImportColumn $c): array => [
                        ['value' => $label($c)], ['value' => $c->required ? ($en ? 'Yes' : 'نعم') : ($en ? 'No' : 'لا')], ['value' => $c->example],
                    ], $columns),
                ],
            ],
        ]);
    }
}
