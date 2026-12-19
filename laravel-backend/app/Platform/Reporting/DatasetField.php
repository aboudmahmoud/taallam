<?php

declare(strict_types=1);

namespace App\Platform\Reporting;

/**
 * A column a report or an export can show (Kotlin `DatasetField`). With a permission, callers without it neither see the
 * field in the list of sources nor may use it (a guardian's phone, for example).
 */
final readonly class DatasetField
{
    public const string STRING = 'STRING';

    public const string NUMBER = 'NUMBER';

    /** Minor units. */
    public const string MONEY = 'MONEY';

    /** `Y-m-d`. */
    public const string DATE = 'DATE';

    /** 0–100. */
    public const string PERCENT = 'PERCENT';

    public const string ENUM = 'ENUM';

    /**
     * @param  array{ar: string, en: string|null}  $label
     * @param  array<string, array{ar: string, en: string}>  $options
     */
    public function __construct(public string $key, public array $label, public string $type = self::STRING, public array $options = [], public ?string $permission = null) {}

    /** @param  array<string, array{ar: string, en: string}>  $options */
    public static function of(string $key, string $ar, string $en, string $type = self::STRING, array $options = [], ?string $permission = null): self
    {
        return new self($key, ['ar' => $ar, 'en' => $en], $type, $options, $permission);
    }

    /**
     * Codes of an ENUM field with their Arabic and English names.
     *
     * @param  array{0: string, 1: string, 2: string}  ...$items
     * @return array<string, array{ar: string, en: string}>
     */
    public static function codes(array ...$items): array
    {
        $out = [];
        foreach ($items as [$code, $ar, $en]) {
            $out[$code] = ['ar' => $ar, 'en' => $en];
        }

        return $out;
    }
}
