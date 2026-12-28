<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

/** Who the caller is for tutoring (Kotlin `Caller`): staff of some branches, a teacher, or a learner (or a guardian of learners). */
final readonly class Caller
{
    public const string STAFF = 'staff';

    public const string TEACHER = 'teacher';

    public const string LEARNERS = 'learners';

    /**
     * @param  list<string>|null  $branches  staff only; null = every branch
     * @param  list<string>  $learners  learner ids a learner or guardian acts for
     */
    private function __construct(public string $kind, public ?array $branches = null, public ?string $staffId = null, public array $learners = []) {}

    /** @param list<string>|null $branches */
    public static function staff(?array $branches): self
    {
        return new self(self::STAFF, branches: $branches);
    }

    public static function teacher(string $staffId): self
    {
        return new self(self::TEACHER, staffId: $staffId);
    }

    /** @param list<string> $ids */
    public static function learners(array $ids): self
    {
        return new self(self::LEARNERS, learners: $ids);
    }

    public function isStaff(): bool
    {
        return $this->kind === self::STAFF;
    }

    public function coversBranch(string $branchId): bool
    {
        return $this->kind === self::STAFF && ($this->branches === null || in_array($branchId, $this->branches, true));
    }
}
