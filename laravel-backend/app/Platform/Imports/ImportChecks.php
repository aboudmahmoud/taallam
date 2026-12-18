<?php

declare(strict_types=1);

namespace App\Platform\Imports;

use Carbon\CarbonImmutable;

/** Common field checks shared by importers and the people module (Kotlin `ImportChecks`). */
final class ImportChecks
{
    /**
     * A `required` error for each listed column that is blank in the row.
     *
     * @param  list<string>  $columns
     * @return list<ImportError>
     */
    public static function required(ImportRow $row, array $columns): array
    {
        $errors = [];
        foreach ($columns as $c) {
            if (trim($row->get($c) ?? '') === '') {
                $errors[] = new ImportError($c, 'required', "{$c} is required");
            }
        }

        return $errors;
    }

    /** Normalizes local Egyptian mobile formats (01xxxxxxxxx) and Arabic-Indic digits to E.164. */
    public static function normalizePhone(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        $s = (string) preg_replace('/[\s\-]/u', '', self::latinDigits($raw));

        return match (true) {
            preg_match('/^\+[1-9]\d{7,14}$/', $s) === 1 => $s,
            preg_match('/^00[1-9]\d{7,14}$/', $s) === 1 => '+'.substr($s, 2),
            preg_match('/^01[0125]\d{8}$/', $s) === 1 => '+2'.$s,
            preg_match('/^1[0125]\d{8}$/', $s) === 1 => '+20'.$s,
            default => null,
        };
    }

    /** ISO (2015-03-21), day-first (21/3/2015, 21-03-2015) or Excel date cells (already ISO); Arabic-Indic digits allowed. */
    public static function parseDate(?string $raw): ?CarbonImmutable
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        $s = trim(self::latinDigits($raw));
        $s = explode(' ', explode('T', $s, 2)[0], 2)[0];
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $s, $m) === 1) {
            return self::date((int) $m[1], (int) $m[2], (int) $m[3]);
        }
        if (preg_match('/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{4})$/', $s, $m) === 1) {
            return self::date((int) $m[3], (int) $m[2], (int) $m[1]);
        }

        return null;
    }

    public static function parseInt(?string $raw): ?int
    {
        if ($raw === null) {
            return null;
        }
        $s = trim(self::latinDigits($raw));
        if (str_ends_with($s, '.0')) {
            $s = substr($s, 0, -2);
        }

        return preg_match('/^[+-]?\d{1,10}$/', $s) === 1 && (int) $s <= 2147483647 && (int) $s >= -2147483648 ? (int) $s : null;
    }

    /** Arabic-Indic (٠-٩) and Persian (۰-۹) digits to 0-9. */
    public static function latinDigits(string $s): string
    {
        return strtr($s, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);
    }

    private static function date(int $y, int $m, int $d): ?CarbonImmutable
    {
        return checkdate($m, $d, $y) ? CarbonImmutable::create($y, $m, $d, 0, 0, 0, 'UTC') : null;
    }
}
