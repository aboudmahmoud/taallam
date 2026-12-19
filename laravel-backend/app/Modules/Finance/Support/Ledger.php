<?php

declare(strict_types=1);

namespace App\Modules\Finance\Support;

use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Append-only student ledger (Kotlin `Ledger`): rows are only ever inserted, never updated or deleted.
 *
 * @phpstan-type LedgerRow array{id: string, entryDate: CarbonImmutable, kind: string, sourceId: string, description: array{ar: string, en: string|null}, debitMinor: int, creditMinor: int, currency: string}
 */
final readonly class Ledger
{
    public const string TABLE = 'finance_ledger_entry';

    public function __construct(private FinanceCalendar $calendar, private TenantContext $context) {}

    /** @param array{ar: string, en: string|null} $description */
    public function debit(string $studentId, string $kind, string $sourceId, array $description, int $minor, string $currency, ?CarbonImmutable $on = null): void
    {
        $this->append($studentId, $kind, $sourceId, $description, $minor, 0, $currency, $on);
    }

    /** @param array{ar: string, en: string|null} $description */
    public function credit(string $studentId, string $kind, string $sourceId, array $description, int $minor, string $currency, ?CarbonImmutable $on = null): void
    {
        $this->append($studentId, $kind, $sourceId, $description, 0, $minor, $currency, $on);
    }

    /** @return list<LedgerRow> */
    public function entries(string $studentId): array
    {
        $rows = TenantDB::table(self::TABLE)->where('student_id', $studentId)->oldest('entry_date')->oldest()->orderBy('id')->get();
        $out = [];
        foreach ($rows as $r) {
            /** @var array{ar: string, en: string|null} $d */
            $d = json_decode((string) $r->description, true, flags: JSON_THROW_ON_ERROR);
            $out[] = [
                'id' => (string) $r->id, 'entryDate' => CarbonImmutable::parse(substr((string) $r->entry_date, 0, 10), 'UTC'), 'kind' => (string) $r->kind,
                'sourceId' => (string) $r->source_id, 'description' => $d, 'debitMinor' => (int) $r->debit_minor, 'creditMinor' => (int) $r->credit_minor,
                'currency' => (string) $r->currency,
            ];
        }

        return $out;
    }

    /** @param array{ar: string, en: string|null} $description */
    private function append(string $studentId, string $kind, string $sourceId, array $description, int $debit, int $credit, string $currency, ?CarbonImmutable $on): void
    {
        if ($debit === 0 && $credit === 0) {
            return;
        }
        TenantDB::insert(self::TABLE, [
            'id' => (string) Str::uuid7(), 'student_id' => $studentId, 'entry_date' => ($on ?? $this->calendar->today())->toDateString(), 'kind' => $kind,
            'source_id' => $sourceId, 'description' => json_encode($description, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'debit_minor' => $debit,
            'credit_minor' => $credit, 'currency' => $currency, 'created_at' => Instant::toDb($this->calendar->now()), 'created_by' => $this->context->require()->userId,
        ]);
    }
}
