<?php

declare(strict_types=1);

namespace App\Modules\Addons\Library;

use App\Modules\Finance\Api\ChargeRequest;
use App\Modules\Finance\FinanceApi;
use App\Modules\People\Api\StudentAccess;
use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\Api\TenantClock;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Security\Authz;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Str;
use stdClass;

/**
 * M34 library (Kotlin `LibraryService`): catalogue, loans by copy barcode, and a fine invoiced to a student who returns late.
 *
 * @phpstan-type Item array{id: string, title: string, authors: list<string>, isbn: string|null, language: string|null, copies: list<array{barcode: string, status: string}>}
 * @phpstan-type ItemInput array{title: string, authors: list<string>, isbn: string|null, language: string|null, copies: list<string>}
 */
final readonly class LibraryService
{
    public function __construct(
        private StudentAccess $access,
        private TenantClock $clock,
        private PeopleApi $people,
        private FinanceApi $finance,
        private TenantContext $context,
        private AuditTrail $audit,
    ) {}

    /** @return array{items: list<Item>, nextCursor: string|null} */
    public function items(?string $q, ?string $cursor, ?int $limit): array
    {
        $size = max(1, min(200, $limit ?? 50));
        $query = TenantDB::table('addon_library_item')->whereNull('deleted_at');
        $term = $q === null ? '' : mb_strtolower(trim($q));
        if ($term !== '') {
            $query->where('search_text', 'like', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%');
        }
        if ($cursor !== null) {
            if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $cursor) !== 1) {
                throw new DomainProblem('invalid-cursor', 'Malformed cursor');
            }
            $query->where('id', '>', strtolower($cursor));
        }
        $found = $this->read($query->orderBy('id')->limit($size + 1));

        return ['items' => array_slice($found, 0, $size), 'nextCursor' => count($found) > $size ? $found[$size - 1]['id'] : null];
    }

    /**
     * @param  ItemInput  $b
     * @return Item
     */
    public function save(?string $id, array $b): array
    {
        $title = trim($b['title']);
        if ($title === '' || mb_strlen($b['title']) > 300) {
            throw new DomainProblem('title-required', 'Enter the title');
        }
        if ($b['language'] !== null && ! in_array($b['language'], ['ar', 'en'], true)) {
            throw new DomainProblem('invalid-language', 'Language is ar or en');
        }
        $codes = array_map(trim(...), $b['copies']);
        if (array_any($codes, static fn (string $c): bool => $c === '' || mb_strlen($c) > 60) || count(array_unique($codes)) !== count($codes)) {
            throw new DomainProblem('invalid-barcode', 'Each copy needs its own barcode');
        }
        $item = $id ?? (string) Str::uuid7();
        $authors = array_values(array_filter(array_map(trim(...), $b['authors']), static fn (string $a): bool => $a !== ''));
        $isbn = $b['isbn'] === null || trim($b['isbn']) === '' ? null : trim($b['isbn']);
        $search = mb_substr(mb_strtolower(implode(' ', [$b['title'], ...$authors, ...($isbn === null ? [] : [$isbn]), ...$codes])), 0, 4000);
        $values = ['title' => $title, 'authors' => json_encode($authors, JSON_UNESCAPED_UNICODE), 'isbn' => $isbn, 'language' => $b['language'], 'search_text' => $search];
        TenantDB::transaction(function () use ($id, $item, $values, $codes, $title): void {
            if ($id === null) {
                TenantDB::insert('addon_library_item', ['id' => $item, ...$values, 'created_at' => Instant::toDb($this->clock->now()), 'created_by' => $this->context->require()->userId]);
            } elseif (TenantDB::table('addon_library_item')->where('id', $id)->whereNull('deleted_at')->update($values) === 0
                && ! TenantDB::table('addon_library_item')->where('id', $id)->whereNull('deleted_at')->exists()) {
                throw new NotFoundProblem('LibraryItem', $id);
            }
            $have = TenantDB::table('addon_library_copy')->where('item_id', $item)->pluck('barcode')->map(static fn (mixed $c): string => (string) $c)->all();
            // Copies are only added here; a copy leaves the shelves by being marked lost or damaged, so its loans keep their history.
            foreach (array_diff($codes, $have) as $code) {
                if ($this->barcodeUsed($code)) {
                    throw new ConflictProblem('barcode-used', "Barcode {$code} is already used", ['barcode' => $code]);
                }
                TenantDB::insert('addon_library_copy', ['id' => (string) Str::uuid7(), 'item_id' => $item, 'barcode' => $code]);
            }
            $this->audit->record($id === null ? 'library.item.create' : 'library.item.update', 'LibraryItem', $item, after: ['title' => $title, 'copies' => count($codes)]);
        });

        return $this->item($item);
    }

    /** @return Item */
    public function setCopyStatus(string $barcode, string $status): array
    {
        if (! in_array($status, ['AVAILABLE', 'LOST', 'DAMAGED'], true)) {
            throw new DomainProblem('invalid-status', 'A copy is available, lost or damaged');
        }
        $item = TenantDB::transaction(function () use ($barcode, $status): string {
            $copy = TenantDB::table('addon_library_copy')->where('barcode', trim($barcode))->lockForUpdate()->first() ?? throw new NotFoundProblem('LibraryCopy', $barcode);
            if (TenantDB::table('addon_library_loan')->where('copy_id', $copy->id)->whereNull('returned_on')->exists()) {
                throw new ConflictProblem('copy-on-loan', 'Return the copy first');
            }
            TenantDB::table('addon_library_copy')->where('id', $copy->id)->update(['status' => $status]);
            $this->audit->record('library.copy.status', 'LibraryCopy', (string) $copy->id, after: ['status' => $status]);

            return (string) $copy->item_id;
        });

        return $this->item($item);
    }

    /** @return array<string, mixed> */
    public function lend(string $barcode, string $borrowerId, CarbonImmutable $dueOn): array
    {
        $today = $this->clock->today();
        if ($dueOn->lessThan($today)) {
            throw new DomainProblem('due-in-past', 'The due date is in the past');
        }
        $id = (string) Str::uuid7();
        TenantDB::transaction(function () use ($barcode, $borrowerId, $dueOn, $today, $id): void {
            $copy = TenantDB::table('addon_library_copy')->where('barcode', trim($barcode))->lockForUpdate()->first() ?? throw new NotFoundProblem('LibraryCopy', $barcode);
            if ($copy->status !== 'AVAILABLE') {
                throw new ConflictProblem('copy-not-available', "The copy is {$copy->status}", ['status' => (string) $copy->status]);
            }
            if ($this->people->studentBranches([$borrowerId]) !== []) {
                $this->access->requireStudent($borrowerId);
                $type = 'STUDENT';
            } elseif (($staff = $this->people->staff([$borrowerId])[$borrowerId] ?? null) !== null && $this->access->inBranch($staff->branchId)) {
                $type = 'STAFF';
            } else {
                throw new NotFoundProblem('Borrower', $borrowerId);
            }
            $open = TenantDB::table('addon_library_loan')->where('borrower_id', $borrowerId)->whereNull('returned_on')->count();
            $max = $this->settings()['maxLoans'];
            if ($open >= $max) {
                throw new DomainProblem('too-many-loans', "The borrower already has {$max} books", ['max' => $max]);
            }
            TenantDB::table('addon_library_copy')->where('id', $copy->id)->update(['status' => 'ON_LOAN']);
            TenantDB::insert('addon_library_loan', [
                'id' => $id, 'copy_id' => (string) $copy->id, 'borrower_id' => $borrowerId, 'borrower_type' => $type, 'loaned_on' => $today->toDateString(),
                'due_on' => $dueOn->toDateString(), 'created_by' => $this->context->require()->requireUser(),
            ]);
            $this->audit->record('library.loan.create', 'LibraryLoan', $id, after: ['barcode' => $barcode, 'borrowerId' => $borrowerId, 'dueOn' => $dueOn->toDateString()]);
        });

        return $this->loan($id);
    }

    /**
     * Takes the copy back. A student's fine is days late × the daily fine, sent as an invoice due in a week; staff are not fined.
     *
     * @return array<string, mixed>
     */
    public function giveBack(string $loanId): array
    {
        TenantDB::transaction(function () use ($loanId): void {
            $l = TenantDB::table('addon_library_loan')->where('id', $loanId)->lockForUpdate()->first() ?? throw new NotFoundProblem('LibraryLoan', $loanId);
            if ($l->returned_on !== null) {
                return;
            }
            $today = $this->clock->today();
            $late = max(0, (int) CarbonImmutable::parse((string) $l->due_on, 'UTC')->diffInDays($today, false));
            $fine = $l->borrower_type === 'STUDENT' ? $late * $this->settings()['finePerDay']['amountMinor'] : 0;
            $invoice = null;
            if ($fine > 0) {
                $title = (string) TenantDB::table('addon_library_copy', 'c')
                    ->join('addon_library_item as i', static fn (JoinClause $j): JoinClause => $j->on('i.tenant_id', '=', 'c.tenant_id')->on('i.id', '=', 'c.item_id'))
                    ->where('c.id', $l->copy_id)->value('i.title');
                $invoice = $this->finance->charge(new ChargeRequest(
                    (string) $l->borrower_id, 'OTHER', ['ar' => "غرامة تأخير كتاب: {$title}", 'en' => "Late return: {$title}"], $fine, $this->clock->currency(), $today->addDays(7),
                    "library-fine:{$loanId}",
                ));
            }
            TenantDB::table('addon_library_copy')->where('id', $l->copy_id)->update(['status' => 'AVAILABLE']);
            TenantDB::table('addon_library_loan')->where('id', $loanId)->update(['returned_on' => $today->toDateString(), 'fine_minor' => $fine, 'invoice_id' => $invoice]);
            $this->audit->record('library.loan.return', 'LibraryLoan', $loanId, after: ['fine' => $fine]);
        });

        return $this->loan($loanId);
    }

    /**
     * Families and teachers see their own loans; who else borrowed what is for the librarian, who may filter by borrower or
     * see what is out or late.
     *
     * @return list<array<string, mixed>>
     */
    public function loans(?string $borrowerId, bool $overdue, bool $open): array
    {
        $mine = $this->access->family() ?? (Authz::has('addons:library:manage') ? null : array_filter([$this->access->staffId()]));
        if ($mine === null) {
            $ids = $borrowerId === null ? [] : [$borrowerId];
        } else {
            $ids = array_values(array_filter($mine, static fn (string $m): bool => $borrowerId === null || $m === $borrowerId));
            if ($ids === []) {
                return [];
            }
        }
        $today = $this->clock->today()->toDateString();

        return $this->readLoans(fn (Builder $q): Builder => $q
            ->when($ids !== [], static fn (Builder $b): Builder => $b->whereIn('l.borrower_id', $ids))
            ->when($open || $overdue, static fn (Builder $b): Builder => $b->whereNull('l.returned_on'))
            ->when($overdue, static fn (Builder $b): Builder => $b->where('l.due_on', '<', $today))
            ->orderByRaw('l.returned_on is not null')->oldest('l.due_on')->limit(500));
    }

    /** @return array{finePerDay: array{amountMinor: int, currency: string}, maxLoans: int} */
    public function settings(): array
    {
        $row = TenantDB::table('addon_library_setting')->first();
        $currency = $this->clock->currency();

        return $row === null
            ? ['finePerDay' => ['amountMinor' => 0, 'currency' => $currency], 'maxLoans' => 3]
            : ['finePerDay' => ['amountMinor' => (int) $row->fine_per_day_minor, 'currency' => $currency], 'maxLoans' => (int) $row->max_loans];
    }

    /** @return array{finePerDay: array{amountMinor: int, currency: string}, maxLoans: int} */
    public function saveSettings(int $finePerDayMinor, string $currency, int $maxLoans): array
    {
        $own = $this->clock->currency();
        if ($finePerDayMinor < 0 || $currency !== $own) {
            throw new DomainProblem('invalid-amount', "The daily fine is zero or more in {$own}");
        }
        if ($maxLoans < 1 || $maxLoans > 50) {
            throw new DomainProblem('invalid-limit', 'A borrower may have 1 to 50 books');
        }
        TenantDB::transaction(function () use ($finePerDayMinor, $maxLoans): void {
            TenantDB::upsert('addon_library_setting', ['fine_per_day_minor' => $finePerDayMinor, 'max_loans' => $maxLoans], ['tenant_id'], ['fine_per_day_minor', 'max_loans']);
            $this->audit->record('library.settings.update', 'LibrarySettings', null, after: ['finePerDay' => $finePerDayMinor, 'maxLoans' => $maxLoans]);
        });

        return $this->settings();
    }

    public function barcodeUsed(string $code): bool
    {
        return TenantDB::table('addon_library_copy')->where('barcode', $code)->exists();
    }

    /** @return Item|null */
    public function findByIsbnOrTitle(?string $isbn, string $title): ?array
    {
        $q = TenantDB::table('addon_library_item')->whereNull('deleted_at');
        $q = $isbn !== null ? $q->where('isbn', $isbn) : $q->whereNull('isbn')->where('title', $title);

        return $this->read($q->limit(1))[0] ?? null;
    }

    /** @return Item */
    private function item(string $id): array
    {
        return $this->read(TenantDB::table('addon_library_item')->where('id', $id))[0] ?? throw new NotFoundProblem('LibraryItem', $id);
    }

    /** @return list<Item> */
    private function read(Builder $query): array
    {
        $list = $query->get()->all();
        if ($list === []) {
            return [];
        }
        $copies = [];
        foreach (TenantDB::table('addon_library_copy')->whereIn('item_id', array_map(static fn (stdClass $i): string => (string) $i->id, $list))->orderBy('barcode')->get()->all() as $c) {
            $copies[(string) $c->item_id][] = ['barcode' => (string) $c->barcode, 'status' => (string) $c->status];
        }

        return array_values(array_map(static function (stdClass $i) use ($copies): array {
            $authors = json_decode((string) $i->authors, true);

            return [
                'id' => (string) $i->id, 'title' => (string) $i->title, 'authors' => is_array($authors) ? array_values(array_map(strval(...), $authors)) : [],
                'isbn' => $i->isbn === null ? null : (string) $i->isbn, 'language' => $i->language === null ? null : (string) $i->language, 'copies' => $copies[(string) $i->id] ?? [],
            ];
        }, $list));
    }

    /** @return array<string, mixed> */
    private function loan(string $id): array
    {
        return $this->readLoans(static fn (Builder $q): Builder => $q->where('l.id', $id))[0] ?? throw new NotFoundProblem('LibraryLoan', $id);
    }

    /**
     * @param  callable(Builder): Builder  $where
     * @return list<array<string, mixed>>
     */
    private function readLoans(callable $where): array
    {
        $today = $this->clock->today();
        $currency = $this->clock->currency();
        $q = TenantDB::table('addon_library_loan', 'l')
            ->join('addon_library_copy as c', static fn (JoinClause $j): JoinClause => $j->on('c.tenant_id', '=', 'l.tenant_id')->on('c.id', '=', 'l.copy_id'))
            ->join('addon_library_item as i', static fn (JoinClause $j): JoinClause => $j->on('i.tenant_id', '=', 'c.tenant_id')->on('i.id', '=', 'c.item_id'))
            ->select(['l.id', 'i.title', 'c.barcode', 'l.borrower_id', 'l.borrower_type', 'l.loaned_on', 'l.due_on', 'l.returned_on', 'l.fine_minor', 'l.invoice_id']);
        $rows = $where($q)->get()->all();
        $students = array_values(array_map(static fn (stdClass $r): string => (string) $r->borrower_id, array_filter($rows, static fn (stdClass $r): bool => $r->borrower_type === 'STUDENT')));
        $staff = array_values(array_map(static fn (stdClass $r): string => (string) $r->borrower_id, array_filter($rows, static fn (stdClass $r): bool => $r->borrower_type === 'STAFF')));
        $names = $this->access->names($students);
        foreach ($this->people->staff($staff) as $sid => $s) {
            $names[$sid] = $s->fullName;
        }

        return array_values(array_map(static function (stdClass $r) use ($today, $currency, $names): array {
            $due = CarbonImmutable::parse((string) $r->due_on, 'UTC');
            $returned = $r->returned_on === null ? null : CarbonImmutable::parse((string) $r->returned_on, 'UTC');
            $fine = (int) $r->fine_minor;

            return [
                'id' => (string) $r->id, 'itemTitle' => (string) $r->title, 'barcode' => (string) $r->barcode, 'borrowerId' => (string) $r->borrower_id,
                'borrowerName' => $names[(string) $r->borrower_id] ?? null, 'borrowerType' => (string) $r->borrower_type, 'loanedOn' => substr((string) $r->loaned_on, 0, 10),
                'dueOn' => $due->toDateString(), 'returnedOn' => $returned?->toDateString(), 'overdueDays' => max(0, (int) $due->diffInDays($returned ?? $today, false)),
                'fine' => $fine > 0 ? ['amountMinor' => $fine, 'currency' => $currency] : null, 'invoiceId' => $r->invoice_id === null ? null : (string) $r->invoice_id,
            ];
        }, $rows));
    }
}
