<?php

declare(strict_types=1);

namespace App\Platform\Security;

/**
 * The caller's data scope as the sets a list query filters on (Kotlin `ScopeFilter`). `null`
 * means "no restriction"; an empty list means "nothing".
 */
final readonly class ScopeFilter
{
    /**
     * @param  list<string>|null  $branchIds
     * @param  list<string>|null  $studentIds
     * @param  list<string>|null  $classIds
     */
    public function __construct(public ?array $branchIds, public ?array $studentIds, public ?array $classIds) {}

    public static function all(): self
    {
        return new self(null, null, null);
    }

    public static function none(): self
    {
        return new self([], null, null);
    }

    public function isNothing(): bool
    {
        return $this->branchIds === [] || $this->studentIds === [] || $this->classIds === [];
    }
}
