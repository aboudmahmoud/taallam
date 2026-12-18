<?php

declare(strict_types=1);

namespace App\Modules\People\Imports;

use App\Modules\Tenancy\Api\BranchInfo;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Imports\ImportError;
use App\Platform\Imports\ImportRow;

/** Resolves the branch of a row: the branchCode column, else the branch chosen for the import, else the tenant's only branch. */
final readonly class BranchResolver
{
    /**
     * @param  list<BranchInfo>  $branches
     * @param  list<string>|null  $visible  the branches of the user's data scope (null: all)
     */
    public function __construct(private array $branches, private ?string $defaultBranchId, private ?array $visible) {}

    /**
     * Reads the optional branchId import option: the branch rows without a branchCode go to.
     *
     * @param  array<string, mixed>  $options
     */
    public static function option(array $options): ?string
    {
        $raw = $options['branchId'] ?? null;
        if ($raw === null) {
            return null;
        }
        if (! is_string($raw) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $raw) !== 1) {
            throw new DomainProblem('invalid-option', 'branchId is not a valid id');
        }

        return strtolower($raw);
    }

    /** @param list<ImportError> $errors */
    public function resolve(ImportRow $row, array &$errors): ?BranchInfo
    {
        $code = $row->get('branchCode');
        $b = null;
        if ($code !== null) {
            $b = $this->find(static fn (BranchInfo $b): bool => strcasecmp($b->code, $code) === 0);
            if (! $b instanceof BranchInfo) {
                $errors[] = new ImportError('branchCode', 'unknown-branch', "Unknown branch {$code}");
            }
        } elseif ($this->defaultBranchId !== null) {
            $b = $this->find(fn (BranchInfo $b): bool => $b->id === $this->defaultBranchId);
            if (! $b instanceof BranchInfo) {
                $errors[] = new ImportError('branchCode', 'unknown-branch', 'The selected branch does not exist');
            }
        } elseif (count($this->branches) === 1) {
            $b = $this->branches[0];
        } else {
            $errors[] = new ImportError('branchCode', 'required', 'branchCode is required when the institution has several branches');
        }
        if ($b instanceof BranchInfo && $this->visible !== null && ! in_array($b->id, $this->visible, true)) {
            $errors[] = new ImportError('branchCode', 'branch-out-of-scope', "You cannot import into branch {$b->code}");

            return null;
        }

        return $b;
    }

    /** @param callable(BranchInfo): bool $test */
    private function find(callable $test): ?BranchInfo
    {
        foreach ($this->branches as $b) {
            if ($test($b)) {
                return $b;
            }
        }

        return null;
    }
}
