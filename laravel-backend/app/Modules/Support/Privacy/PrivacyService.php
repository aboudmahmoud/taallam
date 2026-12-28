<?php

declare(strict_types=1);

namespace App\Modules\Support\Privacy;

use App\Modules\Files\FilesApi;
use App\Modules\Identity\IdentityApi;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\NotificationApi;
use App\Modules\Support\SupportAccess;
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
use Illuminate\Support\Str;
use stdClass;

/**
 * Data-subject requests (Law 151/2020, Kotlin `PrivacyService`): anyone may ask to see, correct, delete, restrict or take
 * away their own data, and a parent their child's. The office works through them before `dueAt` and answers with a text
 * and, for a copy of the data, a file that only the office and the person who asked can open.
 */
final readonly class PrivacyService
{
    public const array KINDS = ['ACCESS', 'CORRECTION', 'DELETION', 'RESTRICTION', 'PORTABILITY'];

    private const array CLOSED = ['COMPLETED', 'REJECTED'];

    private const array STATUSES = ['COMPLETED', 'REJECTED', 'VERIFYING', 'IN_PROGRESS'];

    public function __construct(
        private SupportAccess $access,
        private IdentityApi $identity,
        private FilesApi $files,
        private NotificationApi $notifications,
        private AuditTrail $audit,
        private TenantContext $context,
    ) {}

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        return TenantDB::transaction(fn (): array => Authz::has('common:privacy:view')
            ? $this->query(static fn (Builder $q): Builder => $q->orderByRaw("case when status in ('COMPLETED', 'REJECTED') then 1 else 0 end")->oldest('due_at')->orderBy('id')->limit(500))
            : $this->query(fn (Builder $q): Builder => $q->where('requested_by', $this->access->me())->latest()->orderByDesc('id')));
    }

    /** @return array<string, mixed> */
    public function create(string $kind, string $subjectUserId, ?string $details): array
    {
        return TenantDB::transaction(function () use ($kind, $subjectUserId, $details): array {
            if (! in_array($kind, self::KINDS, true)) {
                throw new DomainProblem('invalid-kind', 'Unknown kind of request');
            }
            $details = $details === null ? null : trim($details);
            $details = $details === '' ? null : $details;
            if ($details !== null && mb_strlen($details) > 2000) {
                throw new DomainProblem('details-too-long', 'At most 2000 characters');
            }
            if ($details === null && $kind === 'CORRECTION') {
                throw new DomainProblem('details-required', 'Say what is wrong and what it should be');
            }
            $me = $this->access->me();
            $students = $this->access->callerStudents();
            $children = [];
            foreach ($students === null ? [] : $this->identity->usersOfPersons($students) as $users) {
                array_push($children, ...$users);
            }
            if ($subjectUserId !== $me && ! in_array($subjectUserId, $children, true)) {
                throw new NotFoundProblem('User', $subjectUserId);
            }
            $open = TenantDB::table('support_privacy_request')->where('subject_user_id', $subjectUserId)->where('requested_by', $me)->where('kind', $kind)
                ->whereNotIn('status', self::CLOSED)->exists();
            if ($open) {
                throw new ConflictProblem('request-open', 'The same request is still being handled');
            }
            $id = (string) Str::uuid7();
            $now = Instant::toDb($this->access->now());
            $due = self::dueBy($this->access->today());
            TenantDB::insert('support_privacy_request', [
                'id' => $id, 'kind' => $kind, 'subject_user_id' => $subjectUserId, 'requested_by' => $me, 'details' => $details,
                'due_at' => Instant::toDb(CarbonImmutable::parse($due->toDateString().' 23:59:00', $this->access->zone())->utc()), 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit->record('common.privacy-request.create', 'PrivacyRequest', $id, after: ['kind' => $kind, 'subject' => $subjectUserId]);
            $created = $this->one($id);
            $owners = $this->identity->usersWithRoles(['owner'], null);
            if ($owners !== []) {
                $this->notifications->notify(new NotificationRequest($owners, 'privacy.request-created', NotificationCategory::System,
                    ['name' => (string) ($created['requestedByName'] ?? ''), 'dueOn' => $due->toDateString()], "privacy:{$id}", "taallam://privacy/{$id}"));
            }

            return $created;
        });
    }

    /** @return array<string, mixed> */
    public function answer(string $id, string $status, ?string $response, ?string $resultFileId, ?int $expected): array
    {
        return TenantDB::transaction(function () use ($id, $status, $response, $resultFileId, $expected): array {
            $r = $this->query(static fn (Builder $q): Builder => $q->where('id', $id))[0] ?? throw new NotFoundProblem('PrivacyRequest', $id);
            if (in_array($r['status'], self::CLOSED, true)) {
                throw new ConflictProblem('request-closed', 'This request is already answered');
            }
            if (! in_array($status, self::STATUSES, true)) {
                throw new DomainProblem('invalid-status', 'Unknown status');
            }
            $response = $response === null ? null : trim($response);
            $response = $response === null || $response === '' ? $r['response'] : $response;
            if (in_array($status, self::CLOSED, true) && $response === null) {
                throw new DomainProblem('response-required', 'Write the answer for the person who asked');
            }
            if ($response !== null && mb_strlen((string) $response) > 4000) {
                throw new DomainProblem('response-too-long', 'At most 4000 characters');
            }
            if ($resultFileId !== null) {
                $this->files->requireOwnReadyFile($resultFileId);
            }
            $changed = TenantDB::table('support_privacy_request')->where('id', $id)->where('version', $expected ?? $r['version'])->update([
                'status' => $status, 'response' => $response, ...($resultFileId !== null ? ['result_file_id' => $resultFileId] : []),
                'updated_at' => Instant::toDb($this->access->now()), 'version' => $r['version'] + 1,
            ]);
            if ($changed === 0) {
                throw new ConflictProblem('stale', 'Someone else changed this request; open it again');
            }
            $this->audit->record('common.privacy-request.update', 'PrivacyRequest', $id, before: ['status' => $r['status']], after: ['status' => $status]);
            if (in_array($status, self::CLOSED, true)) {
                $this->notifications->notify(new NotificationRequest([(string) $r['requestedBy']], 'privacy.request-answered', NotificationCategory::System,
                    ['response' => (string) $response], "privacy-answer:{$id}", "taallam://privacy/{$id}"));
            }

            return $this->one($id);
        });
    }

    public function canReadFile(string $fileId): ?bool
    {
        $by = TenantDB::table('support_privacy_request')->where('result_file_id', $fileId)->pluck('requested_by')->map(static fn (mixed $v): string => (string) $v)->all();

        return $by === [] ? null : Authz::has('common:privacy:view') || in_array($this->context->userIdOrNull(), $by, true);
    }

    /** Six working days (Sunday to Thursday) after $day. */
    public static function dueBy(CarbonImmutable $day): CarbonImmutable
    {
        $n = 0;
        $d = $day;
        while ($n < 6) {
            $d = $d->addDay();
            if (! $d->isFriday() && ! $d->isSaturday()) {
                $n++;
            }
        }

        return $d;
    }

    /** @return array<string, mixed> */
    private function one(string $id): array
    {
        return $this->query(static fn (Builder $q): Builder => $q->where('id', $id))[0];
    }

    /**
     * @param  callable(Builder): Builder  $where
     * @return list<array{id: string, kind: string, subjectUserId: string, subjectName: string|null, requestedBy: string, requestedByName: string|null, details: string|null, status: string, dueAt: string, overdue: bool, response: string|null, resultFileId: string|null, createdAt: string, version: int}>
     */
    private function query(callable $where): array
    {
        $now = $this->access->now();
        $rows = array_values($where(TenantDB::table('support_privacy_request'))->get()->all());
        $users = [];
        foreach ($rows as $r) {
            $users[] = (string) $r->subject_user_id;
            $users[] = (string) $r->requested_by;
        }
        $names = $this->access->names($users);

        return array_map(static function (stdClass $r) use ($names, $now): array {
            $due = Instant::fromDb((string) $r->due_at);

            return [
                'id' => (string) $r->id, 'kind' => (string) $r->kind, 'subjectUserId' => (string) $r->subject_user_id, 'subjectName' => $names[(string) $r->subject_user_id] ?? null,
                'requestedBy' => (string) $r->requested_by, 'requestedByName' => $names[(string) $r->requested_by] ?? null,
                'details' => $r->details === null ? null : (string) $r->details, 'status' => (string) $r->status, 'dueAt' => Instant::toJson($due),
                'overdue' => ! in_array($r->status, self::CLOSED, true) && $due < $now, 'response' => $r->response === null ? null : (string) $r->response,
                'resultFileId' => $r->result_file_id === null ? null : (string) $r->result_file_id, 'createdAt' => Instant::toJson(Instant::fromDb((string) $r->created_at)),
                'version' => (int) $r->version,
            ];
        }, $rows);
    }
}
