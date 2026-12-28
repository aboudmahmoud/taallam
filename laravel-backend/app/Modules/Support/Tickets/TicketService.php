<?php

declare(strict_types=1);

namespace App\Modules\Support\Tickets;

use App\Modules\Identity\IdentityApi;
use App\Modules\People\PeopleApi;
use App\Modules\Support\SupportAccess;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\ForbiddenProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use App\Platform\Versioning\Versioning;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use stdClass;

/**
 * Tickets (R10.3, Kotlin `TicketService`). Students and parents raise complaints, suggestions and requests; the office of
 * the branch and the person a ticket is assigned to work it. The SLA clock depends on the priority; overdue tickets are
 * announced once to the assignee (or the branch managers). Internal comments are never shown to the person who raised
 * the ticket.
 *
 * @phpstan-type TicketWrite array{kind: string|null, category: string|null, subject: string|null, body: string|null, studentId: string|null, status: string|null, priority: string|null, assigneeId: string|null, satisfaction: int|null}
 */
final readonly class TicketService
{
    public const array KINDS = ['COMPLAINT', 'SUGGESTION', 'REQUEST'];

    public const array STATUSES = ['OPEN', 'IN_PROGRESS', 'WAITING', 'RESOLVED', 'CLOSED'];

    /** Time to resolve by priority (R10.3), in hours. */
    public const array SLA_HOURS = ['URGENT' => 4, 'HIGH' => 24, 'NORMAL' => 72, 'LOW' => 168];

    public const array STAFF_ROLES = ['owner', 'branch-manager', 'supervisor', 'department-head', 'teacher', 'accountant', 'registrar'];

    public function __construct(
        private SupportAccess $access,
        private PeopleApi $people,
        private IdentityApi $identity,
        private AuditTrail $audit,
    ) {}

    /** @return array{items: list<array<string, mixed>>, nextCursor: string|null} */
    public function list(?string $status, ?string $cursor, ?int $limit): array
    {
        return TenantDB::transaction(function () use ($status, $cursor, $limit): array {
            $size = max(1, min(200, $limit ?? 50));
            $offset = $cursor !== null && preg_match('/^\d+$/', $cursor) === 1 ? (int) $cursor : 0;
            $q = $this->visible()->latest('t.created_at')->limit($size + 1)->offset($offset);
            if ($status !== null) {
                $q->where('t.status', $status);
            }
            $rows = array_values($q->get()->all());

            return ['items' => $this->named(array_slice($rows, 0, $size)), 'nextCursor' => count($rows) > $size ? (string) ($offset + $size) : null];
        });
    }

    /**
     * Tickets raised in [from, to) that the caller may see, oldest first, for reports.
     *
     * @return list<array<string, mixed>>
     */
    public function between(CarbonImmutable $from, CarbonImmutable $to, int $max): array
    {
        return array_map($this->dto(...), array_values($this->visible()->where('t.created_at', '>=', Instant::toDb($from))
            ->where('t.created_at', '<', Instant::toDb($to))->oldest('t.created_at')->limit($max)->get()->all()));
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        return TenantDB::transaction(function () use ($id): array {
            $row = $this->load($id);
            $q = TenantDB::table('support_ticket_comment')->where('ticket_id', $id)->oldest()->orderBy('id');
            if (! $this->canManage($row)) {
                $q->where('internal', false);
            }
            $comments = array_values($q->get()->all());
            $names = $this->access->names(array_map(static fn (stdClass $c): string => (string) $c->author_id, $comments));

            return [...$this->named([$row])[0], 'comments' => array_map(static fn (stdClass $c): array => self::commentJson($c, $names), $comments)];
        });
    }

    /**
     * @param  TicketWrite  $w
     * @return array<string, mixed>
     */
    public function create(array $w): array
    {
        return TenantDB::transaction(function () use ($w): array {
            $kind = $w['kind'] === null ? throw new DomainProblem('kind-required', 'Choose complaint, suggestion or request') : strtoupper($w['kind']);
            if (! in_array($kind, self::KINDS, true)) {
                throw new DomainProblem('invalid-kind', 'Unknown ticket kind');
            }
            $subject = mb_substr(trim($w['subject'] ?? ''), 0, 200);
            if ($subject === '') {
                throw new DomainProblem('subject-required', 'Write a subject');
            }
            $body = trim($w['body'] ?? '');
            if ($body === '') {
                throw new DomainProblem('body-required', 'Describe the issue');
            }
            if (mb_strlen($body) > 5000) {
                throw new DomainProblem('body-too-long', 'At most 5000 characters');
            }
            $category = mb_substr(trim($w['category'] ?? ''), 0, 60);
            $category = $category === '' ? 'GENERAL' : $category;
            $priority = strtoupper($w['priority'] ?? 'NORMAL');
            if (! isset(self::SLA_HOURS[$priority])) {
                throw new DomainProblem('invalid-priority', 'Unknown priority');
            }
            $mine = $this->access->callerStudents();
            $student = match (true) {
                $w['studentId'] !== null => $mine !== null && ! in_array($w['studentId'], $mine, true) ? throw new NotFoundProblem('Student', $w['studentId']) : $w['studentId'],
                $mine !== null && count($mine) === 1 => $mine[0],
                default => null,
            };
            $staff = $this->access->callerStaffId();
            $office = $this->access->officeBranches();
            $branch = ($student === null ? null : ($this->people->studentBranches([$student])[$student] ?? null))
                ?? ($staff === null ? null : ($this->people->staff([$staff])[$staff] ?? null)?->branchId)
                ?? ($office !== null && count($office) === 1 ? $office[0] : null)
                ?? throw new DomainProblem('student-required', 'Choose the student this is about');
            if ($student !== null && $mine === null && ! $this->access->officeSees($branch)
                && ($staff === null || ! in_array($student, $this->access->teacherStudents($staff), true))) {
                throw new NotFoundProblem('Student', $student);
            }
            $now = $this->access->now();
            $id = (string) Str::uuid7();
            $year = (int) $this->access->today()->format('Y');
            TenantDB::insertOrIgnore('support_ticket_counter', ['year' => $year, 'next_no' => 0]);
            $counter = TenantDB::table('support_ticket_counter')->where('year', $year)->lockForUpdate()->first();
            $no = (int) ($counter->next_no ?? 0) + 1;
            TenantDB::table('support_ticket_counter')->where('year', $year)->update(['next_no' => $no]);
            $number = "T-{$year}-".str_pad((string) $no, 6, '0', STR_PAD_LEFT);
            TenantDB::insert('support_ticket', [
                'id' => $id, 'branch_id' => $branch, 'number' => $number, 'raised_by' => $this->access->me(), 'student_id' => $student, 'kind' => $kind,
                'category' => $category, 'subject' => $subject, 'body' => $body, 'priority' => $priority,
                'sla_due_at' => Instant::toDb($now->addHours(self::SLA_HOURS[$priority])), 'created_at' => Instant::toDb($now), 'updated_at' => Instant::toDb($now),
            ]);
            $this->audit->record('support.ticket.create', 'Ticket', $id, null, ['number' => $number, 'kind' => $kind, 'category' => $category]);
            $this->access->notify($this->identity->usersWithRoles(['branch-manager'], $branch), 'support.ticket-created',
                ['ticket.number' => $number, 'ticket.subject' => $subject], "ticket-created:{$id}", "/support/tickets/{$id}");

            return $this->get($id);
        });
    }

    /**
     * @param  TicketWrite  $w
     * @return array<string, mixed>
     */
    public function update(string $id, array $w, ?int $expected): array
    {
        return TenantDB::transaction(function () use ($id, $w, $expected): array {
            $t = $this->load($id);
            Versioning::check((int) $t->version, $expected);
            $manager = $this->canManage($t);
            $raiser = $t->raised_by === $this->access->me();
            if (! $manager && ! $raiser) {
                throw new ForbiddenProblem('not-ticket-handler', 'Only the office or the assignee works this ticket');
            }
            $now = $this->access->now();
            $status = (string) $t->status;
            $priority = (string) $t->priority;
            $assignee = $t->assignee_id === null ? null : (string) $t->assignee_id;
            $satisfaction = $t->satisfaction === null ? null : (int) $t->satisfaction;
            $category = (string) $t->category;
            if ($w['status'] !== null) {
                $s = strtoupper($w['status']);
                if (! in_array($s, self::STATUSES, true)) {
                    throw new DomainProblem('invalid-status', 'Unknown status');
                }
                // The person who raised it may close a resolved ticket or reopen it.
                if (! $manager && ! (($s === 'CLOSED' && $t->status === 'RESOLVED') || ($s === 'OPEN' && in_array($t->status, ['RESOLVED', 'CLOSED'], true)))) {
                    throw new ForbiddenProblem('not-ticket-handler', 'You can close a resolved ticket or reopen it');
                }
                $status = $s;
            }
            if ($manager) {
                if ($w['priority'] !== null) {
                    $priority = strtoupper($w['priority']);
                    if (! isset(self::SLA_HOURS[$priority])) {
                        throw new DomainProblem('invalid-priority', 'Unknown priority');
                    }
                }
                $c = trim($w['category'] ?? '');
                if ($c !== '') {
                    $category = mb_substr($c, 0, 60);
                }
                if ($w['assigneeId'] !== null) {
                    $who = $this->identity->chatIdentities([$w['assigneeId']])[$w['assigneeId']] ?? throw new NotFoundProblem('User', $w['assigneeId']);
                    if (array_intersect($who->roleKeys, self::STAFF_ROLES) === []) {
                        throw new DomainProblem('assignee-not-staff', 'Assign the ticket to a staff member');
                    }
                    $assignee = $w['assigneeId'];
                }
            } elseif ($w['priority'] !== null || $w['assigneeId'] !== null || $w['category'] !== null) {
                throw new ForbiddenProblem('not-ticket-handler', 'Only the office changes priority, category or assignee');
            }
            if ($w['satisfaction'] !== null) {
                if (! $raiser) {
                    throw new ForbiddenProblem('not-raiser', 'Only the person who raised the ticket rates it');
                }
                if ($w['satisfaction'] < 1 || $w['satisfaction'] > 5) {
                    throw new DomainProblem('invalid-satisfaction', 'Rate from 1 to 5');
                }
                if (! in_array($status, ['RESOLVED', 'CLOSED'], true)) {
                    throw new DomainProblem('ticket-not-resolved', 'Rate the ticket once it is resolved');
                }
                $satisfaction = $w['satisfaction'];
            }
            $resolvedAt = in_array($status, ['RESOLVED', 'CLOSED'], true) ? ($t->resolved_at ?? Instant::toDb($now)) : null;
            $created = Instant::fromDb((string) $t->created_at);
            $due = $priority !== $t->priority ? Instant::toDb($created->modify('+'.self::SLA_HOURS[$priority].' hours')) : (string) $t->sla_due_at;
            $dueChanged = $due !== (string) $t->sla_due_at;
            TenantDB::table('support_ticket')->where('id', $id)->update([
                'status' => $status, 'priority' => $priority, 'category' => $category, 'assignee_id' => $assignee, 'satisfaction' => $satisfaction,
                'resolved_at' => $resolvedAt, 'sla_due_at' => $due, ...($dueChanged ? ['sla_notified_at' => null] : []),
                'version' => (int) $t->version + 1, 'updated_at' => Instant::toDb($now),
            ]);
            $this->audit->record('support.ticket.update', 'Ticket', $id,
                ['status' => $t->status, 'priority' => $t->priority, 'assigneeId' => $t->assignee_id, 'satisfaction' => $t->satisfaction],
                ['status' => $status, 'priority' => $priority, 'assigneeId' => $assignee, 'satisfaction' => $satisfaction]);
            $vars = ['ticket.number' => (string) $t->number, 'ticket.subject' => (string) $t->subject, 'ticket.status' => $status];
            if ($assignee !== null && $assignee !== $t->assignee_id) {
                $this->access->notify([$assignee], 'support.ticket-assigned', $vars, "ticket-assigned:{$id}:{$assignee}", "/support/tickets/{$id}");
            }
            if ($status !== $t->status && ! $raiser) {
                $this->access->notify([(string) $t->raised_by], 'support.ticket-updated', $vars, "ticket-status:{$id}:{$status}:".$now->getTimestamp(), "/support/tickets/{$id}");
            }

            return $this->get($id);
        });
    }

    /** @return array<string, mixed> */
    public function comment(string $id, string $text, bool $internal): array
    {
        return TenantDB::transaction(function () use ($id, $text, $internal): array {
            $t = $this->load($id);
            $manager = $this->canManage($t);
            $body = trim($text);
            if ($body === '') {
                throw new DomainProblem('body-required', 'Write a comment');
            }
            if (mb_strlen($body) > 5000) {
                throw new DomainProblem('body-too-long', 'At most 5000 characters');
            }
            if ($internal && ! $manager) {
                throw new ForbiddenProblem('not-ticket-handler', 'Only staff write internal notes');
            }
            if ($t->status === 'CLOSED') {
                throw new DomainProblem('ticket-closed', 'Reopen the ticket to comment');
            }
            $me = $this->access->me();
            $now = Instant::toDb($this->access->now());
            $cid = (string) Str::uuid7();
            TenantDB::insert('support_ticket_comment', ['id' => $cid, 'ticket_id' => $id, 'author_id' => $me, 'body' => $body, 'internal' => $internal, 'created_at' => $now]);
            $first = $manager && ! $internal && $t->first_response_at === null && $t->raised_by !== $me;
            TenantDB::table('support_ticket')->where('id', $id)->update([
                'updated_at' => $now, ...($first ? ['first_response_at' => $now, 'status' => $t->status === 'OPEN' ? 'IN_PROGRESS' : $t->status] : []),
            ]);
            $vars = ['ticket.number' => (string) $t->number, 'ticket.subject' => (string) $t->subject, 'ticket.status' => (string) $t->status];
            if (! $internal) {
                if ($me === $t->raised_by) {
                    if ($t->assignee_id !== null) {
                        $this->access->notify([(string) $t->assignee_id], 'support.ticket-updated', $vars, "ticket-comment:{$cid}", "/support/tickets/{$id}");
                    }
                } else {
                    $this->access->notify([(string) $t->raised_by], 'support.ticket-updated', $vars, "ticket-comment:{$cid}", "/support/tickets/{$id}");
                }
            }

            return ['id' => $cid, 'authorId' => $me, 'authorName' => $this->access->names([$me])[$me] ?? null, 'body' => $body, 'internal' => $internal,
                'createdAt' => Instant::toJson(Instant::fromDb($now))];
        });
    }

    private function load(string $id): stdClass
    {
        $row = $this->visible()->where('t.id', $id)->first();

        return $row instanceof stdClass ? $row : throw new NotFoundProblem('Ticket', $id);
    }

    /** The office of the ticket's branch and its assignee work the ticket. */
    private function canManage(stdClass $t): bool
    {
        return $this->access->officeSees((string) $t->branch_id) || $t->assignee_id === $this->access->me();
    }

    /** The tickets the caller may see. */
    private function visible(): Builder
    {
        $me = $this->access->me();
        $branches = $this->access->officeBranches();
        $q = TenantDB::table('support_ticket', 't')->select('t.*');
        if ($branches === null) {
            return $q;
        }

        return $q->where(static function (Builder $w) use ($me, $branches): void {
            $w->where('t.raised_by', $me);
            if ($branches !== []) {
                $w->orWhereIn('t.branch_id', $branches);
            } else {
                $w->orWhere('t.assignee_id', $me);
            }
        });
    }

    /** @return array<string, mixed> */
    private function dto(stdClass $r): array
    {
        $status = (string) $r->status;
        $due = Instant::fromDb((string) $r->sla_due_at);
        $at = static fn (mixed $v): ?string => $v === null ? null : Instant::toJson(Instant::fromDb((string) $v));

        return [
            'id' => (string) $r->id, 'number' => (string) $r->number, 'kind' => (string) $r->kind, 'category' => (string) $r->category,
            'subject' => (string) $r->subject, 'body' => (string) $r->body, 'studentId' => $r->student_id === null ? null : (string) $r->student_id,
            'studentName' => null, 'branchId' => (string) $r->branch_id, 'raisedBy' => (string) $r->raised_by, 'raisedByName' => null, 'status' => $status,
            'priority' => (string) $r->priority, 'assigneeId' => $r->assignee_id === null ? null : (string) $r->assignee_id, 'assigneeName' => null,
            'slaDueAt' => Instant::toJson($due), 'overdue' => in_array($status, ['OPEN', 'IN_PROGRESS', 'WAITING'], true) && $due < $this->access->now(),
            'firstResponseAt' => $at($r->first_response_at), 'resolvedAt' => $at($r->resolved_at), 'satisfaction' => $r->satisfaction === null ? null : (int) $r->satisfaction,
            'createdAt' => Instant::toJson(Instant::fromDb((string) $r->created_at)), 'version' => (int) $r->version, 'comments' => null,
        ];
    }

    /**
     * @param  list<stdClass>  $rows
     * @return list<array<string, mixed>>
     */
    private function named(array $rows): array
    {
        $users = [];
        $students = [];
        foreach ($rows as $r) {
            $users[] = (string) $r->raised_by;
            if ($r->assignee_id !== null) {
                $users[] = (string) $r->assignee_id;
            }
            if ($r->student_id !== null) {
                $students[(string) $r->student_id] = true;
            }
        }
        $names = $this->access->names($users);
        $studentNames = [];
        foreach ($this->people->studentSummaries(array_map(strval(...), array_keys($students))) as $s) {
            $studentNames[$s->id] = $s->fullName['ar'] ?? null;
        }

        return array_map(function (stdClass $r) use ($names, $studentNames): array {
            $d = $this->dto($r);

            return [...$d, 'raisedByName' => $names[$d['raisedBy']] ?? null, 'assigneeName' => $d['assigneeId'] === null ? null : ($names[$d['assigneeId']] ?? null),
                'studentName' => $d['studentId'] === null ? null : ($studentNames[$d['studentId']] ?? null)];
        }, $rows);
    }

    /**
     * @param  array<string, string>  $names
     * @return array<string, mixed>
     */
    private static function commentJson(stdClass $c, array $names): array
    {
        return ['id' => (string) $c->id, 'authorId' => (string) $c->author_id, 'authorName' => $names[(string) $c->author_id] ?? null, 'body' => (string) $c->body,
            'internal' => (bool) $c->internal, 'createdAt' => Instant::toJson(Instant::fromDb((string) $c->created_at))];
    }
}
