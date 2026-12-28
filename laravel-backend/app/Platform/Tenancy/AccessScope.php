<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

/**
 * Data scope of the active role assignment (Kotlin `AccessScope`, docs/02-permission-matrix.md §4).
 */
final readonly class AccessScope
{
    public const string NONE = 'none';

    public const string PLATFORM = 'platform';

    public const string TENANT = 'tenant';

    public const string BRANCHES = 'branches';

    public const string DEPARTMENT = 'department';

    public const string ASSIGNMENTS = 'assignments';

    public const string CHILDREN = 'children';

    public const string SELF = 'self';

    /**
     * @param  list<string>  $branchIds
     * @param  list<string>  $subjectIds
     * @param  list<string>  $studentIds
     */
    public function __construct(
        public string $kind,
        public array $branchIds = [],
        public array $subjectIds = [],
        public array $studentIds = [],
        public ?string $teacherId = null,
        public ?string $personId = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        /** @var array{kind: string, branchIds?: list<string>, subjectIds?: list<string>, studentIds?: list<string>, teacherId?: ?string, personId?: ?string} $data */
        return new self(
            $data['kind'],
            $data['branchIds'] ?? [],
            $data['subjectIds'] ?? [],
            $data['studentIds'] ?? [],
            $data['teacherId'] ?? null,
            $data['personId'] ?? null,
        );
    }

    public static function none(): self
    {
        return new self(self::NONE);
    }

    public static function platform(): self
    {
        return new self(self::PLATFORM);
    }

    public static function tenant(): self
    {
        return new self(self::TENANT);
    }

    /** @param list<string> $branchIds */
    public static function branches(array $branchIds): self
    {
        return new self(self::BRANCHES, branchIds: $branchIds);
    }

    /**
     * @param  list<string>  $branchIds
     * @param  list<string>  $subjectIds
     */
    public static function department(array $branchIds, array $subjectIds): self
    {
        return new self(self::DEPARTMENT, branchIds: $branchIds, subjectIds: $subjectIds);
    }

    public static function assignments(string $teacherId): self
    {
        return new self(self::ASSIGNMENTS, teacherId: $teacherId);
    }

    /** @param list<string> $studentIds */
    public static function children(array $studentIds): self
    {
        return new self(self::CHILDREN, studentIds: $studentIds);
    }

    public static function self(?string $personId): self
    {
        return new self(self::SELF, personId: $personId);
    }
}
