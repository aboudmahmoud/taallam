<?php

declare(strict_types=1);

namespace App\Platform\Reporting;

/**
 * A list of records the report builder and the general export read (M35, Kotlin `Dataset`). The module that owns the
 * records provides it, tagged {@see self::TAG}, and applies the caller's data scope in {@see rows()} exactly as its own
 * screens do; the reporting module then filters, groups and sorts what it received, so a wrong filter can never widen
 * access.
 *
 * Row values by field type: STRING text or a localized `{ar, en}` array, NUMBER and PERCENT int, float or a numeric
 * string, MONEY minor units (int), DATE `Y-m-d`, ENUM a code of {@see DatasetField::$options}.
 */
interface Dataset
{
    public const string TAG = 'reporting.datasets';

    public function key(): string;

    /** @return array{ar: string, en: string} */
    public function label(): array;

    /** The permission the module's own list requires. */
    public function permission(): string;

    /** @return list<DatasetField> */
    public function fields(): array;

    /** The date field that limits how much is read; without a filter on it the last {@see defaultDays()} days are read. */
    public function dateField(): ?string;

    public function defaultDays(): int;

    /**
     * Rows in the caller's scope, with field keys. Stops at {@see DatasetQuery::$maxRows} + 1 rows.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(DatasetQuery $query): array;
}
