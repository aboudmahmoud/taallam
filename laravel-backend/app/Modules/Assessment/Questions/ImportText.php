<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Questions;

use App\Platform\Imports\ImportChecks;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;

/**
 * Text written in an import (a cell or a Word paragraph) as a RichDoc: one paragraph per line, and `$…$` as an inline
 * equation, so `$\frac{1}{2}$` in a spreadsheet prints as a typeset fraction (Kotlin `ImportText`).
 */
final class ImportText
{
    private const array TYPES = [
        'اختيار من متعدد' => 'SINGLE_CHOICE', 'اختيار' => 'SINGLE_CHOICE', 'اختيارات متعددة' => 'MULTIPLE_CHOICE',
        'صواب وخطأ' => 'TRUE_FALSE', 'صح وخطأ' => 'TRUE_FALSE', 'أكمل' => 'FILL_BLANK', 'توصيل' => 'MATCHING',
        'ترتيب' => 'ORDERING', 'عددي' => 'NUMERIC', 'إجابة قصيرة' => 'SHORT_ANSWER', 'مقالي' => 'ESSAY',
    ];

    /** @return array<string, mixed> */
    public static function doc(string $text): array
    {
        $lines = array_values(array_filter(array_map(trim(...), explode("\n", $text)), static fn (string $l): bool => $l !== ''));

        return ['type' => 'doc', 'content' => array_map(self::paragraph(...), $lines)];
    }

    /** @return array<string, mixed> */
    public static function paragraph(string $line): array
    {
        $parts = [];
        $at = 0;
        preg_match_all('/\$([^$]{1,4000})\$/u', $line, $hits, PREG_OFFSET_CAPTURE);
        foreach ($hits[0] as $i => [$whole, $offset]) {
            if ($offset > $at) {
                $parts[] = ['type' => 'text', 'text' => substr($line, $at, $offset - $at)];
            }
            $parts[] = ['type' => 'mathInline', 'attrs' => ['latex' => trim($hits[1][$i][0])]];
            $at = $offset + strlen($whole);
        }
        if ($at < strlen($line)) {
            $parts[] = ['type' => 'text', 'text' => substr($line, $at)];
        }

        return ['type' => 'paragraph', 'content' => $parts];
    }

    public static function type(?string $raw): ?string
    {
        $s = $raw === null ? '' : trim($raw);
        if ($s === '') {
            return null;
        }
        $name = strtoupper(str_replace([' ', '-'], '_', $s));

        return in_array($name, QuestionRules::TYPES, true) ? $name : (self::TYPES[$s] ?? null);
    }

    public static function bool(?string $raw): ?bool
    {
        return match (mb_strtolower(trim($raw ?? ''))) {
            'true', 't', 'yes', 'صح', 'صواب', 'ص', 'نعم', '1' => true,
            'false', 'f', 'no', 'خطأ', 'خطا', 'خ', 'لا', '0' => false,
            default => null,
        };
    }

    /** A decimal written with Arabic or Latin digits, `.`, `,` or `٫`; null when it is not one. */
    public static function decimal(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $s = str_replace(['٫', ','], '.', trim(ImportChecks::latinDigits($raw)));
        if (preg_match('/^[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?$/', $s) !== 1) {
            return null;
        }
        try {
            return (string) BigDecimal::of($s);
        } catch (MathException) {
            return null;
        }
    }

    /**
     * "12.5 ± 0.1 سم" or "12.5 +- 0.1" → value, tolerance, unit (numbers as JSON numbers).
     *
     * @return array{value: int|float, tolerance: int|float, unit: string|null}|null
     */
    public static function numeric(string $raw): ?array
    {
        $s = str_replace('٫', '.', trim(ImportChecks::latinDigits($raw)));
        if (preg_match('/^(-?\d+(?:\.\d+)?)\s*(?:(?:±|\+-|\+\/-)\s*(\d+(?:\.\d+)?))?\s*(.*)$/us', $s, $m) !== 1) {
            return null;
        }
        $unit = trim($m[3]);

        return ['value' => self::number($m[1]), 'tolerance' => $m[2] === '' ? 0 : self::number($m[2]), 'unit' => $unit === '' ? null : $unit];
    }

    private static function number(string $s): int|float
    {
        return str_contains($s, '.') ? (float) $s : (int) $s;
    }
}
