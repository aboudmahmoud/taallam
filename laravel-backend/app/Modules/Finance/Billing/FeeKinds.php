<?php

declare(strict_types=1);

namespace App\Modules\Finance\Billing;

/** Fee kinds and their Arabic names (Kotlin `FeeKind`, `FeeKind.arabic()`). */
final class FeeKinds
{
    public const array ARABIC = [
        'TUITION' => 'مصروفات دراسية', 'REGISTRATION' => 'رسوم تسجيل', 'BOOKS' => 'كتب', 'UNIFORM' => 'زي مدرسي', 'BUS' => 'باص', 'ACTIVITY' => 'أنشطة',
        'LATE_FEE' => 'غرامة تأخير', 'APPEAL' => 'رسوم تظلم', 'TUTORING' => 'دروس', 'EVENT' => 'فعالية', 'OTHER' => 'أخرى',
    ];

    /** @return list<string> */
    public static function all(): array
    {
        return array_keys(self::ARABIC);
    }

    /** Kotlin `name.lowercase().replaceFirstChar { it.uppercase() }`: LATE_FEE → Late_fee. */
    public static function english(string $kind): string
    {
        return ucfirst(strtolower($kind));
    }
}
