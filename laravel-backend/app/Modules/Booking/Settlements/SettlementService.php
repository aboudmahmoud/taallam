<?php

declare(strict_types=1);

namespace App\Modules\Booking\Settlements;

use App\Modules\Booking\Support\Caller;
use App\Modules\Booking\Support\OfferingRow;
use App\Modules\Booking\Support\SessionRow;
use App\Modules\Booking\Support\TutoringAccess;
use App\Modules\Booking\Support\TutoringCalendar;
use App\Modules\Booking\Support\TutoringStore;
use App\Modules\Finance\FinanceApi;
use App\Modules\People\PeopleApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Jobs\JobService;
use App\Platform\Jobs\JobView;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Str;

/**
 * Teacher settlements (Kotlin `SettlementService`, R26.4): for a month, each teacher's share of the money taken for the seats
 * of their finished sessions. A seat counts when it was attended or a no-show and its invoice is paid (or the seat was
 * free); cancelled seats never count. Drafts are recomputed on each run; approved or paid settlements are left as they are.
 */
final readonly class SettlementService
{
    public function __construct(
        private TutoringStore $store,
        private TutoringAccess $access,
        private TutoringCalendar $calendar,
        private FinanceApi $finance,
        private PeopleApi $people,
        private JobService $jobs,
        private TenantContext $context,
        private AuditTrail $audit,
    ) {}

    private static function period(string $p): string
    {
        if (preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/', $p) !== 1) {
            throw new DomainProblem('invalid-period', 'Use a month as yyyy-MM');
        }

        return $p;
    }

    public function start(string $p): JobView
    {
        $month = self::period($p);
        $c = $this->access->caller();
        if (! $c->isStaff()) {
            throw new NotFoundProblem('Settlement', $p);
        }

        return $this->jobs->start('tutoring.settlements', new SettlementWork($month, $c->branches));
    }

    /**
     * Computes the month's settlements for the teachers of offerings in `$branches` (null = all); returns how many were written.
     *
     * @param  list<string>|null  $branches
     */
    public function generate(string $month, ?array $branches): int
    {
        return TenantDB::transaction(function () use ($month, $branches): int {
            [$from, $to] = $this->calendar->monthRange($month);
            $now = $this->calendar->now();
            $sessions = $this->store->sessions(static fn (Builder $q): Builder => $q->where('status', '<>', 'CANCELLED')->where('starts_at', '>=', Instant::toDb($from))
                ->where('starts_at', '<', Instant::toDb($to))->where('ends_at', '<=', Instant::toDb($now)));
            /** @var array<string, OfferingRow> $offerings */
            $offerings = [];
            foreach ($sessions as $s) {
                if (! array_key_exists($s->offeringId, $offerings)) {
                    $o = $this->store->offering($s->offeringId);
                    if ($o !== null && ($branches === null || in_array($o->branchId, $branches, true))) {
                        $offerings[$s->offeringId] = $o;
                    }
                }
            }
            /** @var array<string, list<SessionRow>> $byTeacher */
            $byTeacher = [];
            foreach ($sessions as $s) {
                if (isset($offerings[$s->offeringId])) {
                    $byTeacher[$offerings[$s->offeringId]->teacherId][] = $s;
                }
            }
            $paid = [];
            $written = 0;
            $user = $this->context->require()->userId;
            $at = Instant::toDb($now);
            foreach ($byTeacher as $teacher => $list) {
                $teacher = (string) $teacher;
                $existing = TenantDB::table('booking_settlement')->where('teacher_id', $teacher)->where('period', $month)->first(['id', 'status']);
                if ($existing !== null && $existing->status !== 'DRAFT') {
                    continue;
                }
                if ($existing !== null) {
                    TenantDB::table('booking_settlement_line')->where('settlement_id', $existing->id)->delete();
                    TenantDB::table('booking_settlement')->where('id', $existing->id)->delete();
                }
                $lines = [];
                foreach ($list as $s) {
                    $seats = array_values(array_filter(
                        TenantDB::table('booking_booking')->where('session_id', $s->id)->whereIn('status', ['ATTENDED', 'NO_SHOW'])->whereNull('deleted_at')
                            ->get(['invoice_id', 'price_minor', 'share_minor', 'status'])->all(),
                        function (object $r) use (&$paid): bool {
                            if ($r->invoice_id === null) {
                                return true;
                            }
                            $invoice = (string) $r->invoice_id;

                            return $paid[$invoice] ??= $this->finance->isPaid($invoice);
                        },
                    ));
                    $lines[] = [
                        'session' => $s->id,
                        'attendees' => count(array_filter($seats, static fn (object $r): bool => $r->status === 'ATTENDED')),
                        'revenue' => array_sum(array_map(static fn (object $r): int => (int) $r->price_minor, $seats)),
                        'share' => array_sum(array_map(static fn (object $r): int => (int) $r->share_minor, $seats)),
                    ];
                }
                $id = (string) Str::uuid7();
                $share = array_sum(array_column($lines, 'share'));
                TenantDB::insert('booking_settlement', [
                    'id' => $id, 'teacher_id' => $teacher, 'period' => $month, 'gross_minor' => array_sum(array_column($lines, 'revenue')), 'share_minor' => $share,
                    'currency' => $offerings[$list[0]->offeringId]->currency, 'created_at' => $at, 'created_by' => $user, 'updated_at' => $at, 'updated_by' => $user,
                ]);
                foreach ($lines as $l) {
                    TenantDB::insert('booking_settlement_line', [
                        'settlement_id' => $id, 'session_id' => $l['session'], 'attendees' => $l['attendees'], 'revenue_minor' => $l['revenue'], 'share_minor' => $l['share'],
                    ]);
                }
                $this->audit->record('tutoring.settlement.generate', 'TeacherSettlement', $id, after: ['period' => $month, 'share' => $share]);
                $written++;
            }

            return $written;
        });
    }

    /** @return list<array<string, mixed>> */
    public function list(?string $p, ?string $teacherId): array
    {
        if ($p !== null) {
            self::period($p);
        }
        $c = $this->access->caller();
        if ($c->kind === Caller::LEARNERS) {
            return [];
        }
        if ($c->kind === Caller::TEACHER) {
            if ($teacherId !== null && $teacherId !== $c->staffId) {
                return [];
            }
            $teacherId = $c->staffId;
        }
        $q = TenantDB::table('booking_settlement')->whereNull('deleted_at');
        if ($p !== null) {
            $q->where('period', $p);
        }
        if ($teacherId !== null) {
            $q->where('teacher_id', $teacherId);
        }
        $rows = $q->orderByDesc('period')->orderBy('teacher_id')->get()->all();
        // Branch staff see the settlements of teachers who teach offerings in their branches.
        if ($c->kind === Caller::STAFF && $c->branches !== null) {
            $allowed = array_map(static fn (OfferingRow $o): string => $o->teacherId, array_filter($this->store->offerings(), static fn (OfferingRow $o): bool => $c->coversBranch($o->branchId)));
            $rows = array_values(array_filter($rows, static fn (object $r): bool => in_array((string) $r->teacher_id, $allowed, true)));
        }
        $names = $this->people->staff(array_values(array_unique(array_map(static fn (object $r): string => (string) $r->teacher_id, $rows))));

        return array_values(array_map(static function (object $r) use ($names): array {
            $cur = trim((string) $r->currency);
            $money = static fn (mixed $minor): array => ['amountMinor' => (int) $minor, 'currency' => $cur];
            $lines = TenantDB::table('booking_settlement_line', 'l')
                ->leftJoin('booking_session as s', static fn (JoinClause $j): JoinClause => $j->on('s.tenant_id', '=', 'l.tenant_id')->on('s.id', '=', 'l.session_id'))
                ->where('l.settlement_id', $r->id)->oldest('s.starts_at')->get(['l.session_id', 's.starts_at', 'l.attendees', 'l.revenue_minor', 'l.share_minor'])
                ->map(static fn (object $l): array => [
                    'sessionId' => (string) $l->session_id, 'startsAt' => ($t = TutoringStore::time($l->starts_at)) === null ? null : Instant::toJson($t),
                    'attendees' => (int) $l->attendees, 'revenue' => $money($l->revenue_minor), 'share' => $money($l->share_minor),
                ])->all();

            return [
                'id' => (string) $r->id, 'teacherId' => (string) $r->teacher_id, 'teacherName' => $names[(string) $r->teacher_id]->fullName['ar'] ?? null,
                'period' => (string) $r->period, 'gross' => $money($r->gross_minor), 'share' => $money($r->share_minor), 'status' => (string) $r->status,
                'lines' => array_values($lines),
            ];
        }, $rows));
    }

    /**
     * DRAFT → APPROVED → PAID; each step is recorded.
     *
     * @return array<string, mixed>
     */
    public function setStatus(string $id, string $status): array
    {
        return TenantDB::transaction(function () use ($id, $status): array {
            $row = TenantDB::table('booking_settlement')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first(['status', 'teacher_id', 'period'])
                ?? throw new NotFoundProblem('TeacherSettlement', $id);
            $teacher = (string) $row->teacher_id;
            $c = $this->access->caller();
            if (! $c->isStaff()) {
                throw new NotFoundProblem('TeacherSettlement', $id);
            }
            if ($c->branches !== null && array_filter($this->store->offerings(static fn (Builder $q): Builder => $q->where('teacher_id', $teacher)),
                static fn (OfferingRow $o): bool => $c->coversBranch($o->branchId)) === []) {
                throw new NotFoundProblem('TeacherSettlement', $id);
            }
            $from = (string) $row->status;
            $now = Instant::toDb($this->calendar->now());
            $user = $this->context->require()->requireUser();
            $changes = match ("{$from}>{$status}") {
                'DRAFT>APPROVED' => ['approved_by' => $user, 'approved_at' => $now],
                'APPROVED>PAID' => ['paid_at' => $now],
                default => throw new ConflictProblem('invalid-transition', 'A '.strtolower($from).' settlement cannot become '.strtolower($status)),
            };
            TenantDB::table('booking_settlement')->where('id', $id)->update([
                'status' => $status, ...$changes, 'version' => new Expression('version + 1'), 'updated_at' => $now, 'updated_by' => $user,
            ]);
            $this->audit->record('tutoring.settlement.'.strtolower($status), 'TeacherSettlement', $id);

            return array_values(array_filter($this->list((string) $row->period, $teacher), static fn (array $s): bool => $s['id'] === $id))[0];
        });
    }
}
