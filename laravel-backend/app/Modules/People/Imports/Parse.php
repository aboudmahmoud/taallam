<?php

declare(strict_types=1);

namespace App\Modules\People\Imports;

use App\Platform\Http\Problems\DomainProblem;

/** Arabic and English spellings of import values (Kotlin `Parse`). */
final class Parse
{
    public static function gender(?string $raw): ?string
    {
        return match (mb_strtolower(trim($raw ?? ''))) {
            'm', 'male', 'ذكر', 'ولد' => 'MALE',
            'f', 'female', 'أنثى', 'انثى', 'بنت' => 'FEMALE',
            default => null,
        };
    }

    public static function relation(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $s = trim($raw);
        $upper = str_replace(' ', '_', strtoupper($s));
        if (in_array($upper, ['FATHER', 'MOTHER', 'GRANDPARENT', 'SIBLING', 'UNCLE', 'AUNT', 'LEGAL_GUARDIAN', 'OTHER'], true)) {
            return $upper;
        }

        return match ($s) {
            'أب', 'الأب', 'اب', 'والد' => 'FATHER',
            'أم', 'الأم', 'ام', 'والدة' => 'MOTHER',
            'جد', 'جدة' => 'GRANDPARENT',
            'أخ', 'أخت', 'اخ', 'اخت' => 'SIBLING',
            'عم', 'خال' => 'UNCLE',
            'عمة', 'خالة' => 'AUNT',
            'وصي', 'ولي أمر' => 'LEGAL_GUARDIAN',
            'أخرى', 'اخرى', 'آخر' => 'OTHER',
            default => null,
        };
    }

    /** @param array<string, mixed> $options */
    public static function uuidOption(array $options, string $key): ?string
    {
        $raw = $options[$key] ?? null;
        if ($raw === null) {
            return null;
        }
        if (! is_string($raw) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $raw) !== 1) {
            throw new DomainProblem('invalid-option', "{$key} is not a valid id");
        }

        return strtolower($raw);
    }
}
