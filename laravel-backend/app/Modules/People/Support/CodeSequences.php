<?php

declare(strict_types=1);

namespace App\Modules\People\Support;

use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Expression;

/**
 * Gap-tolerant per-tenant counters (Kotlin `CodeSequences`). The upsert both reserves the value
 * and locks the row until the transaction ends, so concurrent callers never collide.
 */
final class CodeSequences
{
    private const string TABLE = 'people_code_sequence';

    public function next(string $scopeKey): int
    {
        return TenantDB::transaction(static function () use ($scopeKey): int {
            TenantDB::table(self::TABLE)->upsert(
                [['tenant_id' => resolve(TenantContext::class)->tenantId(), 'scope_key' => $scopeKey, 'next_value' => 2]],
                ['tenant_id', 'scope_key'],
                ['next_value' => new Expression('next_value + 1')],
            );

            return (int) TenantDB::table(self::TABLE)->where('scope_key', $scopeKey)->value('next_value') - 1;
        });
    }

    /**
     * Expands a code pattern: `{YY}`, `{YYYY}`, `{BRANCH}` and one `{SEQ:n}` (zero-padded to n digits).
     * The sequence runs per expanded prefix, e.g. `{YY}{BRANCH}{SEQ:5}` → 26MAIN00001, 26MAIN00002 …
     * and restarts next year.
     */
    public function generate(string $kind, string $pattern, string $branchCode, CarbonImmutable $today): string
    {
        if (preg_match('/\{SEQ:(\d)}/', $pattern, $seq) !== 1) {
            throw new DomainProblem('invalid-pattern', 'Code pattern needs {SEQ:n}');
        }
        $width = max(1, min(9, (int) $seq[1]));
        $expanded = str_replace(
            ['{YYYY}', '{YY}', '{BRANCH}'],
            [(string) $today->year, str_pad((string) ($today->year % 100), 2, '0', STR_PAD_LEFT), (string) preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtoupper($branchCode))],
            $pattern,
        );
        // The expanded pattern (with its {SEQ:n} token still in place) names the counter.
        $n = $this->next("{$kind}:{$expanded}");

        return str_replace($seq[0], str_pad((string) $n, $width, '0', STR_PAD_LEFT), $expanded);
    }
}
