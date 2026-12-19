<?php

declare(strict_types=1);

namespace App\Modules\Finance\Reading;

use App\Modules\Finance\Gateways\Signatures;
use App\Modules\People\PeopleApi;
use App\Platform\Search\SearchHit;
use App\Platform\Search\SearchMatch;
use App\Platform\Search\SearchProvider;
use App\Platform\Security\Authz;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use stdClass;

/** Invoices and receipts by number (R22.1, Kotlin `FinanceSearch`). Their holders are found through the student search. */
final readonly class FinanceSearch implements SearchProvider
{
    public function __construct(private FinanceScope $scope, private PeopleApi $people, private TenantContext $context) {}

    public function types(): array
    {
        return ['INVOICE', 'RECEIPT'];
    }

    public function search(string $type, string $q, int $limit): array
    {
        $invoice = $type === 'INVOICE';
        if (! Authz::has($invoice ? 'finance:invoice:view' : 'finance:payment:view')) {
            return [];
        }
        $words = SearchMatch::words($q);
        if ($words === []) {
            return [];
        }
        $query = $invoice ? TenantDB::table('finance_invoice', 'x')->whereNull('x.deleted_at')
            : TenantDB::table('finance_payment', 'x')->join('finance_receipt as r', static fn ($j) => $j->on('r.payment_id', '=', 'x.id')->on('r.tenant_id', '=', 'x.tenant_id')->whereNull('r.deleted_at'))
                ->whereNull('x.deleted_at');
        if (! $this->scope->apply($query)) {
            return [];
        }
        $number = $invoice ? 'x.number' : 'r.number';
        foreach ($words as $w) { // numbers are ASCII and kept as typed (binary collation): a coarse filter in SQL, the word rule below
            $like = static fn (string $v): string => '%'.addcslashes($v, '%_\\').'%';
            $query->where(static fn ($m) => $m->where($number, 'like', $like($w))->orWhere($number, 'like', $like(strtoupper($w))));
        }
        $rows = $query->latest('x.created_at')->limit(200)
            ->get([$invoice ? 'x.id' : 'r.id', "{$number} as number", 'x.student_id', $invoice ? 'x.total_minor as amount' : 'x.amount_minor as amount', 'x.currency'])->all();
        $found = [];
        foreach ($rows as $r) {
            if (SearchMatch::matches((string) $r->number, $q)) {
                $found[] = [$r, SearchMatch::same((string) $r->number, $q) ? 1.0 : 0.5];
            }
        }
        usort($found, static fn (array $a, array $b): int => $b[1] <=> $a[1]);
        $found = array_slice($found, 0, $limit);
        $names = [];
        foreach ($this->people->studentSummaries(array_values(array_unique(array_map(static fn (array $f): string => (string) $f[0]->student_id, $found)))) as $s) {
            $names[$s->id] = $s->fullName;
        }
        $en = $this->context->require()->locale === 'en';

        return array_map(static function (array $f) use ($type, $names, $en): SearchHit {
            /** @var stdClass $r */
            [$r, $score] = $f;
            $name = $names[(string) $r->student_id] ?? null;
            $shown = $name === null ? null : (string) ($en && is_string($name['en'] ?? null) && $name['en'] !== '' ? $name['en'] : ($name['ar'] ?? ''));
            $subtitle = implode(' · ', array_filter([$shown, Signatures::major((int) $r->amount).' '.$r->currency], static fn (?string $s): bool => $s !== null));

            return new SearchHit($type, (string) $r->id, (string) $r->number, $subtitle, "/finance?studentId={$r->student_id}", $score);
        }, $found);
    }
}
