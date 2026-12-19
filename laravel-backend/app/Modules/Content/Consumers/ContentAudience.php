<?php

declare(strict_types=1);

namespace App\Modules\Content\Consumers;

use App\Modules\Content\Support\ContentAccess;
use App\Modules\Identity\IdentityApi;
use App\Modules\People\PeopleApi;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/** Shared by the content notifiers (Kotlin `ContentNotifier`): who to tell and how times and marks read. */
final readonly class ContentAudience
{
    public function __construct(private IdentityApi $identity, private PeopleApi $people, private ContentAccess $access) {}

    /**
     * The students' own accounts and their guardians' accounts.
     *
     * @param  list<string>  $students
     * @return list<string>
     */
    public function studentsAndGuardians(array $students): array
    {
        if ($students === []) {
            return [];
        }
        $own = array_merge([], ...array_values($this->identity->usersOfPersons($students)));
        $guardians = array_merge([], ...array_values($this->people->guardianUsers($students)));

        return array_values(array_unique([...$own, ...$guardians]));
    }

    /**
     * Accounts of the students themselves.
     *
     * @param  list<string>  $students
     * @return list<string>
     */
    public function students(array $students): array
    {
        return $students === [] ? [] : array_values(array_unique(array_merge([], ...array_values($this->identity->usersOfPersons($students)))));
    }

    /** `dd/MM/yyyy HH:mm` in the school's time zone. */
    public function local(string $instant): string
    {
        return CarbonImmutable::parse($instant)->setTimezone($this->access->zone())->format('d/m/Y H:i');
    }

    /** A decimal without trailing zeros (`BigDecimal.stripTrailingZeros().toPlainString()`). */
    public static function number(mixed $value): string
    {
        $s = (string) BigDecimal::of(is_scalar($value) ? (string) $value : '0');
        if (str_contains($s, '.')) {
            $s = rtrim(rtrim($s, '0'), '.');
        }

        return $s === '-0' ? '0' : $s;
    }
}
