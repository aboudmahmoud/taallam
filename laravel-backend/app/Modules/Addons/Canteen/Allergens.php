<?php

declare(strict_types=1);

namespace App\Modules\Addons\Canteen;

/** Names of the same allergen in Arabic and English (Kotlin `Allergens`), so "peanuts" in a medical file stops a product marked "فول سوداني". */
final class Allergens
{
    private const array GROUPS = [
        ['peanut', 'فول سوداني', 'سوداني'],
        ['nut', 'مكسرات', 'جوز', 'لوز', 'بندق', 'كاجو', 'فستق', 'almond', 'hazelnut', 'cashew', 'walnut', 'pistachio'],
        ['milk', 'dairy', 'lactose', 'حليب', 'لبن', 'البان', 'لاكتوز', 'جبن', 'cheese'],
        ['egg', 'بيض'],
        ['gluten', 'wheat', 'جلوتين', 'غلوتين', 'قمح'],
        ['fish', 'سمك', 'اسماك'],
        ['shellfish', 'shrimp', 'جمبري', 'قشريات', 'محار'],
        ['soy', 'صويا'],
        ['sesame', 'سمسم', 'طحينه'],
        ['strawberr', 'فراوله'],
        ['chocolate', 'cocoa', 'شوكولاته', 'كاكاو'],
        ['banana', 'موز'],
    ];

    /**
     * The allergy of the student that the product's allergens match, or null.
     *
     * @param  list<string>  $allergies
     * @param  list<string>  $allergens
     */
    public static function conflict(array $allergies, array $allergens): ?string
    {
        foreach ($allergies as $a) {
            $pa = self::plain($a);
            $ga = self::groups($a);
            foreach ($allergens as $p) {
                $pp = self::plain($p);
                if (mb_strlen($pa) > 1 && mb_strlen($pp) > 1
                    && (str_contains($pp, $pa) && $ga === [] || str_contains($pa, $pp) && self::groups($p) === [] || array_intersect($ga, self::groups($p)) !== [])) {
                    return $a;
                }
            }
        }

        return null;
    }

    private static function plain(string $s): string
    {
        $s = (string) preg_replace('/[\x{064B}-\x{0652}\x{0640}]/u', '', mb_strtolower($s));

        return trim(str_replace(['أ', 'إ', 'آ', 'ة', 'ى'], ['ا', 'ا', 'ا', 'ه', 'ي'], $s));
    }

    /** @return list<int> */
    private static function groups(string $text): array
    {
        $t = self::plain($text);
        $has = static fn (int $i, string $in): bool => array_any(self::GROUPS[$i], static fn (string $w): bool => str_contains($in, self::plain($w)));
        $found = array_values(array_filter(array_keys(self::GROUPS), static fn (int $i): bool => $has($i, $t)));
        // Peanuts are not tree nuts, and shellfish are not fish, though the English words contain each other.
        if (in_array(0, $found, true) && ! $has(1, str_replace('peanut', '', $t))) {
            $found = array_values(array_diff($found, [1]));
        }
        if (in_array(6, $found, true) && ! $has(5, str_replace('shellfish', '', $t))) {
            $found = array_values(array_diff($found, [5]));
        }

        return $found;
    }
}
