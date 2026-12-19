<?php

declare(strict_types=1);

namespace App\Modules\Communication\Chat;

use App\Modules\Academic\AcademicApi;
use App\Modules\Communication\Realtime\ChatFanout;
use App\Modules\Communication\Realtime\PresenceRegistry;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\Files\Api\FilePurpose;
use App\Modules\Files\FilesApi;
use App\Modules\Identity\Api\ChatIdentity;
use App\Modules\Identity\Api\PersonType;
use App\Modules\Identity\IdentityApi;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\NotificationApi;
use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\ForbiddenProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Search\ArabicNormalizer;
use App\Platform\Search\FullText;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

/**
 * Chat (M23) with its safety rules (M24), Kotlin `ChatService`. Every send is checked against the tenant's policy at the
 * moment of sending (hours change), blocks and the profanity filter; messages get the conversation's next sequence number,
 * so all clients order them the same way; a resent `clientMsgId` returns the first message. Delivery is published after
 * commit by {@see ChatFanout}; members who are offline and have not muted the conversation get a push.
 *
 * @phpstan-import-type Policy from PolicyEngine
 *
 * @phpstan-type Conv array{id: string, kind: string, readOnly: bool, supervised: bool, branchId: string|null}
 * @phpstan-type Member array{role: string, lastReadSeq: int, mutedUntil: DateTimeImmutable|null}
 * @phpstan-type Attachment array{fileId: string, mime: string|null, size: int|null, durationMs: int|null, fileName: string|null}
 * @phpstan-type MessageView array{id: string, conversationId: string, seq: int, clientMsgId: string, senderId: string, senderName: string|null, kind: string, body: string|null, attachments: list<Attachment>, replyToId: string|null, mentionIds: list<string>, pinned: bool, deleted: bool, editedAt: string|null, sentAt: string, readCount: int|null}
 * @phpstan-type SendInput array{clientMsgId: string, kind: string, body: string|null, fileIds: list<string>, replyToId: string|null, mentionIds: list<string>}
 * @phpstan-type CreateInput array{kind: string, title: array{ar: string, en: string|null}|null, memberIds: list<string>, contextRef: string|null}
 */
final readonly class ChatService
{
    public const array KINDS = ['DIRECT', 'GROUP', 'CLASS', 'SUBJECT', 'STAFF', 'PARENTS', 'ANNOUNCEMENT'];

    public const array MESSAGE_KINDS = ['TEXT', 'IMAGE', 'FILE', 'VOICE'];

    public const array REPORT_REASONS = ['HARASSMENT', 'INAPPROPRIATE', 'SPAM', 'SAFETY', 'OTHER'];

    private const string FOREVER = '9999-12-31 00:00:00.000000';

    private const array ADMINS = ['OWNER', 'ADMIN'];

    public function __construct(
        private TenantContext $context,
        private IdentityApi $identity,
        private PeopleApi $people,
        private CurriculumApi $curriculum,
        private AcademicApi $academic,
        private TenancyApi $tenancy,
        private FilesApi $files,
        private NotificationApi $notifications,
        private PolicyStore $policies,
        private ChatFanout $fanout,
        private PresenceRegistry $presence,
        private AuditTrail $audit,
    ) {}

    // ─────────────── conversations ───────────────

    /** @return array{items: list<array<string, mixed>>, nextCursor: string|null} */
    public function list(?string $cursor, ?int $limit): array
    {
        return TenantDB::transaction(function () use ($cursor, $limit): array {
            $size = max(1, min(200, $limit ?? 50));
            $offset = $cursor !== null && preg_match('/^-?\d+$/', $cursor) === 1 ? max(0, (int) $cursor) : 0;
            $ids = TenantDB::table('communication_conversation', 'c')
                ->join('communication_participant as p', static fn ($j) => $j->on('p.conversation_id', '=', 'c.id')->on('p.tenant_id', '=', 'c.tenant_id'))
                ->where('p.user_id', $this->me())->whereNull('p.left_at')->whereNull('c.deleted_at')
                ->orderByRaw('coalesce(c.last_message_at, c.created_at) desc')->orderByDesc('c.id')
                ->offset($offset)->limit($size + 1)->pluck('c.id')->map(static fn (mixed $v): string => (string) $v)->all();
            $page = array_values(array_map(fn (string $id): array => $this->view($id, $this->me()), array_slice($ids, 0, $size)));

            return ['items' => $page, 'nextCursor' => count($ids) > $size ? (string) ($offset + $size) : null];
        });
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        return TenantDB::transaction(function () use ($id): array {
            $this->requireMember($id);

            return $this->view($id, $this->me());
        });
    }

    /**
     * @param  CreateInput  $c
     * @return array<string, mixed>
     */
    public function create(array $c): array
    {
        return TenantDB::transaction(function () use ($c): array {
            $sender = $this->senderRole();
            $policy = $this->policies->current();
            $now = $this->localNow();

            return match ($c['kind']) {
                'DIRECT' => $this->direct($c, $sender, $policy, $now),
                'GROUP', 'STAFF' => $this->group($c, $sender, $policy, $now),
                'CLASS', 'PARENTS', 'SUBJECT' => $this->contextGroup($c, $sender),
                default => $this->announcement($c, $sender),
            };
        });
    }

    /** @param list<string> $userIds */
    public function addMembers(string $id, array $userIds): void
    {
        TenantDB::transaction(function () use ($id, $userIds): void {
            $conv = $this->conversation($id);
            $mine = $this->requireMember($id);
            if ($conv['kind'] === 'DIRECT') {
                throw new DomainProblem('direct-fixed', 'A direct conversation has exactly two people');
            }
            if (! in_array($mine['role'], self::ADMINS, true)) {
                throw new ForbiddenProblem('not-conversation-admin', "Only the group's admins add members");
            }
            $users = array_values(array_unique($userIds));
            $ids = $this->identity->chatIdentities($users);
            $sender = $this->senderRole();
            $policy = $this->policies->current();
            foreach ($users as $u) {
                $who = $ids[$u] ?? throw new NotFoundProblem('User', $u);
                if (in_array($conv['kind'], ['GROUP', 'STAFF'], true)) {
                    $d = PolicyEngine::group($policy, $sender, $who->roleKeys, $this->localNow());
                    if (! $d->allowed) {
                        throw new ForbiddenProblem((string) $d->reason, "The chat policy does not allow {$who->displayName} here", ['userId' => $u]);
                    }
                }
                $this->addParticipant($id, $u, 'MEMBER');
            }
            $this->audit->record('chat.conversation.members-add', 'Conversation', $id, null, ['userIds' => $userIds]);
            $this->fanout->conversation($this->context->tenantId(), $id);
        });
    }

    public function settings(string $id, ?bool $muted, ?CarbonImmutable $mutedUntil): void
    {
        TenantDB::transaction(function () use ($id, $muted, $mutedUntil): void {
            $this->requireMember($id);
            if ($muted === false) {
                $until = null;
            } elseif ($mutedUntil !== null) {
                $until = Instant::toDb($mutedUntil);
            } elseif ($muted === true) {
                $until = self::FOREVER;
            } else {
                return;
            }
            TenantDB::table('communication_participant')->where('conversation_id', $id)->where('user_id', $this->me())->update(['muted_until' => $until]);
        });
    }

    // ─────────────── messages ───────────────

    /** @return list<MessageView> */
    public function messages(string $id, ?int $beforeSeq, ?int $afterSeq, ?int $limit): array
    {
        return TenantDB::transaction(function () use ($id, $beforeSeq, $afterSeq, $limit): array {
            $this->requireMember($id);
            $size = max(1, min(200, $limit ?? 50));
            $q = $this->messageQuery()->where('m.conversation_id', $id);
            $rows = $afterSeq !== null
                ? $this->load($q->where('m.seq', '>', $afterSeq)->orderBy('m.seq')->limit($size))
                : array_reverse($this->load($q->where('m.seq', '<', $beforeSeq ?? PHP_INT_MAX)->orderByDesc('m.seq')->limit($size)));

            return $this->withReadCounts($id, $rows);
        });
    }

    /**
     * @param  SendInput  $s
     * @return MessageView
     */
    public function send(string $conversationId, array $s): array
    {
        return TenantDB::transaction(function () use ($conversationId, $s): array {
            $conv = $this->conversation($conversationId);
            $mine = $this->requireMember($conversationId);
            $clientMsgId = mb_substr(trim($s['clientMsgId']), 0, 64, 'UTF-8');
            if ($clientMsgId === '') {
                throw new DomainProblem('client-msg-id-required', 'clientMsgId is required');
            }
            // A resend after a lost acknowledgement returns the first message (offline clients retry).
            $first = $this->load($this->messageQuery()->where('m.conversation_id', $conversationId)->where('m.sender_id', $this->me())->where('m.client_msg_id', $clientMsgId));
            if ($first !== []) {
                return $first[0];
            }
            if ($mine['role'] === 'OBSERVER') {
                throw new ForbiddenProblem('observer-read-only', 'Supervisors read this conversation but do not write in it');
            }
            if ($conv['readOnly'] && ! in_array($mine['role'], self::ADMINS, true)) {
                throw new ForbiddenProblem('conversation-read-only', "Only the channel's admins post here");
            }
            $this->checkPolicy($conv);
            $kind = strtoupper($s['kind']);
            if (! in_array($kind, self::MESSAGE_KINDS, true)) {
                throw new DomainProblem('invalid-kind', 'Unknown message kind');
            }
            $policy = $this->policies->current();
            $body = $s['body'] === null ? null : trim($s['body']);
            $body = $body === '' ? null : $body;
            if (mb_strlen($body ?? '', 'UTF-8') > 4000) {
                throw new DomainProblem('message-too-long', 'At most 4000 characters');
            }
            if ($kind === 'TEXT' && $body === null) {
                throw new DomainProblem('message-empty', 'Write a message');
            }
            $attachments = $this->attach($kind, $s['fileIds']);
            $flagged = false;
            if ($body !== null && Profanity::find($body, $policy['profanityTerms']) !== []) {
                match ($policy['profanityAction']) {
                    'BLOCK' => throw new DomainProblem('message-blocked', 'The message contains words that are not allowed'),
                    'MASK' => $body = Profanity::mask($body, $policy['profanityTerms']),
                    default => $flagged = true,
                };
            }
            if ($s['replyToId'] !== null && ! TenantDB::table('communication_message')->where('id', $s['replyToId'])->where('conversation_id', $conversationId)->exists()) {
                throw new DomainProblem('invalid-reply', 'The reply must be to a message of this conversation');
            }
            $members = $this->activeMembers($conversationId);
            $mentions = array_values(array_filter(array_values(array_unique($s['mentionIds'])), fn (string $u): bool => isset($members[$u]) && $u !== $this->me()));
            $now = Instant::now();
            $at = Instant::toDb($now);
            // The row lock orders concurrent senders: each gets the next number.
            $seq = (int) TenantDB::table('communication_conversation')->where('id', $conversationId)->lockForUpdate()->value('next_seq') + 1;
            TenantDB::table('communication_conversation')->where('id', $conversationId)->update(['next_seq' => $seq, 'last_message_at' => $at, 'updated_at' => $at]);
            $id = (string) Str::uuid7();
            TenantDB::insert('communication_message', [
                'id' => $id, 'conversation_id' => $conversationId, 'seq' => $seq, 'client_msg_id' => $clientMsgId, 'sender_id' => $this->me(), 'kind' => $kind,
                'body' => $body, 'attachments' => self::encode($attachments), 'reply_to_id' => $s['replyToId'], 'mention_ids' => self::encode($mentions),
                'flagged' => $flagged, 'sent_at' => $at, 'search_words' => self::searchWords($body),
            ]);
            TenantDB::table('communication_participant')->where('conversation_id', $conversationId)->where('user_id', $this->me())->where('last_read_seq', '<', $seq)
                ->update(['last_read_seq' => $seq]);
            if ($flagged) {
                TenantDB::insert('communication_message_report', [
                    'id' => (string) Str::uuid7(), 'message_id' => $id, 'conversation_id' => $conversationId, 'reporter_id' => null, 'reason' => 'PROFANITY',
                    'note' => null, 'status' => 'OPEN', 'created_at' => $at,
                ]);
            }
            $this->fanout->message($this->context->tenantId(), $conversationId, $id);
            $this->pushOffline($conv, $members, $id, $body, $kind, $mentions, $now);

            return $this->message($id);
        });
    }

    public function read(string $conversationId, int $lastReadSeq): void
    {
        TenantDB::transaction(function () use ($conversationId, $lastReadSeq): void {
            $this->requireMember($conversationId);
            $next = (int) TenantDB::table('communication_conversation')->where('id', $conversationId)->value('next_seq');
            $updated = TenantDB::table('communication_participant')->where('conversation_id', $conversationId)->where('user_id', $this->me())
                ->where('last_read_seq', '<', $lastReadSeq)->update(['last_read_seq' => min($lastReadSeq, $next)]);
            if ($updated > 0) {
                $this->fanout->read($this->context->tenantId(), $conversationId, $this->me(), $lastReadSeq);
            }
        });
    }

    /** @return MessageView */
    public function edit(string $messageId, ?string $body, ?bool $pinned): array
    {
        return TenantDB::transaction(function () use ($messageId, $body, $pinned): array {
            $m = $this->load($this->messageQuery()->where('m.id', $messageId))[0] ?? throw new NotFoundProblem('Message', $messageId);
            $mine = $this->requireMember($m['conversationId']);
            if ($m['deleted']) {
                throw new ConflictProblem('message-deleted', 'The message was deleted');
            }
            if ($body !== null) {
                if ($m['senderId'] !== $this->me()) {
                    throw new ForbiddenProblem('not-sender', 'Only the sender edits a message');
                }
                $text = trim($body);
                if ($text === '') {
                    throw new DomainProblem('message-empty', 'Write a message');
                }
                if (mb_strlen($text, 'UTF-8') > 4000) {
                    throw new DomainProblem('message-too-long', 'At most 4000 characters');
                }
                $policy = $this->policies->current();
                $flag = false;
                if (Profanity::find($text, $policy['profanityTerms']) !== []) {
                    match ($policy['profanityAction']) {
                        'BLOCK' => throw new DomainProblem('message-blocked', 'The message contains words that are not allowed'),
                        'MASK' => $text = Profanity::mask($text, $policy['profanityTerms']),
                        default => $flag = true,
                    };
                }
                TenantDB::table('communication_message')->where('id', $messageId)->update([
                    'body' => $text, 'edited_at' => Instant::toDb(Instant::now()), 'search_words' => self::searchWords($text), ...($flag ? ['flagged' => true] : []),
                ]);
            }
            if ($pinned !== null) {
                $conv = $this->conversation($m['conversationId']);
                if ($conv['kind'] !== 'DIRECT' && ! in_array($mine['role'], self::ADMINS, true)) {
                    throw new ForbiddenProblem('not-conversation-admin', "Only the group's admins pin messages");
                }
                TenantDB::table('communication_message')->where('id', $messageId)->update(['pinned' => $pinned]);
            }
            $this->fanout->update($this->context->tenantId(), $m['conversationId'], $messageId);

            return $this->message($messageId);
        });
    }

    /** Deletes for everyone; the row stays (body included) for moderation and retention rules. */
    public function delete(string $messageId): void
    {
        TenantDB::transaction(function () use ($messageId): void {
            $m = $this->load($this->messageQuery()->where('m.id', $messageId))[0] ?? throw new NotFoundProblem('Message', $messageId);
            $mine = $this->requireMember($m['conversationId']);
            if ($m['senderId'] !== $this->me() && ! in_array($mine['role'], self::ADMINS, true)) {
                throw new ForbiddenProblem('not-sender', "Only the sender or the group's admins delete a message");
            }
            if ($m['deleted']) {
                return;
            }
            TenantDB::table('communication_message')->where('id', $messageId)->update(['deleted_at' => Instant::toDb(Instant::now()), 'pinned' => false]);
            $this->audit->record('chat.message.delete', 'Message', $messageId, null, ['conversationId' => $m['conversationId'], 'bySender' => $m['senderId'] === $this->me()]);
            $this->fanout->update($this->context->tenantId(), $m['conversationId'], $messageId);
        });
    }

    public function report(string $messageId, string $reason, ?string $note): void
    {
        TenantDB::transaction(function () use ($messageId, $reason, $note): void {
            if (! in_array($reason, self::REPORT_REASONS, true)) {
                throw new DomainProblem('invalid-reason', 'Unknown reason');
            }
            $m = $this->load($this->messageQuery()->where('m.id', $messageId))[0] ?? throw new NotFoundProblem('Message', $messageId);
            $this->requireMember($m['conversationId']);
            $id = (string) Str::uuid7();
            $note = $note === null ? null : mb_substr(trim($note), 0, 1000, 'UTF-8');
            TenantDB::insert('communication_message_report', [
                'id' => $id, 'message_id' => $messageId, 'conversation_id' => $m['conversationId'], 'reporter_id' => $this->me(), 'reason' => $reason, 'note' => $note,
                'status' => 'OPEN', 'created_at' => Instant::toDb(Instant::now()),
            ]);
            $this->audit->record('chat.message.report', 'MessageReport', $id, null, ['messageId' => $messageId, 'reason' => $reason]);
        });
    }

    public function block(string $userId): void
    {
        TenantDB::transaction(function () use ($userId): void {
            if ($userId === $this->me()) {
                throw new DomainProblem('cannot-block-self', 'You cannot block yourself');
            }
            if (! isset($this->identity->chatIdentities([$userId])[$userId])) {
                throw new NotFoundProblem('User', $userId);
            }
            TenantDB::insertOrIgnore('communication_block', ['user_id' => $this->me(), 'blocked_user_id' => $userId, 'created_at' => Instant::toDb(Instant::now())]);
            $this->audit->record('chat.user.block', 'User', $userId);
        });
    }

    public function unblock(string $userId): void
    {
        TenantDB::transaction(fn (): int => TenantDB::table('communication_block')->where('user_id', $this->me())->where('blocked_user_id', $userId)->delete());
    }

    /**
     * Messages of my conversations matching $q after Arabic normalization (tashkeel, alef forms, ى/ي, ة/ه), newest first.
     *
     * @return list<MessageView>
     */
    public function search(string $q, ?string $conversationId, ?int $limit): array
    {
        return TenantDB::transaction(function () use ($q, $conversationId, $limit): array {
            $text = trim($q);
            if (mb_strlen($text, 'UTF-8') < 2) {
                throw new DomainProblem('query-too-short', 'Type at least two letters');
            }
            if ($conversationId !== null) {
                $this->requireMember($conversationId);
            }
            $words = ArabicNormalizer::wordsQuery($text);
            if ($words === null) {
                return [];
            }
            $mine = TenantDB::table('communication_participant')->where('user_id', $this->me())->whereNull('left_at')->pluck('conversation_id')->all();
            // Every word whole, as plainto_tsquery over the `simple` tsvector: the FULLTEXT index narrows, the word-bounded
            // LIKE inside the caller's own conversations decides.
            $query = $this->messageQuery()->whereNull('m.deleted_at')
                ->whereIn('m.conversation_id', $mine === [] ? [''] : $mine)->latest('m.sent_at')->limit(max(1, min(200, $limit ?? 50)));
            if ($conversationId !== null) {
                $query->where('m.conversation_id', $conversationId);
            }
            FullText::narrow($query, 'm.search_words', array_map(static fn (string $w): string => substr($w, 1), explode(' ', $words)), false);
            foreach (explode(' ', $words) as $w) {
                $query->whereRaw("concat(' ', m.search_words, ' ') like ?", ['% '.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], substr($w, 1)).' %']);
            }

            return $this->load($query);
        });
    }

    /**
     * People the caller may write to directly, matching $q: for staff any account of the school; for students and parents
     * the teachers of their (children's) classes and the office of their branch. Each says whether the policy allows a
     * message now, or why not (outside the hours, quiet hours), so the app can explain before sending.
     *
     * @return list<array{userId: string, displayName: string, roleKeys: list<string>, allowedNow: bool, reason: string|null}>
     */
    public function contacts(?string $q): array
    {
        return TenantDB::transaction(function () use ($q): array {
            $sender = $this->senderRole();
            $text = trim($q ?? '');
            $scope = $this->context->require()->scope;
            $students = match ($scope->kind) {
                AccessScope::SELF => $scope->personId === null ? [] : [$scope->personId],
                AccessScope::CHILDREN => $scope->studentIds,
                default => null,
            };
            if ($students === null) {
                if (mb_strlen($text, 'UTF-8') < 2) {
                    return [];
                }
                $candidates = $this->identity->findUsers($text, 50);
            } else {
                $day = $this->today();
                $classes = array_values(array_unique(array_values($this->people->currentClasses($students))));
                $teachers = [];
                foreach ($this->curriculum->activeAssignments($day) as $a) {
                    if ($a->classSectionId !== null && in_array($a->classSectionId, $classes, true)) {
                        $teachers[$a->teacherId] = true;
                    }
                }
                $candidates = self::flatten($this->identity->usersOfPersons(array_map(strval(...), array_keys($teachers))));
                foreach (array_values(array_unique(array_values($this->people->studentBranches($students)))) as $branch) {
                    $candidates = [...$candidates, ...$this->identity->usersWithRoles(['owner', 'branch-manager', 'supervisor', 'registrar', 'accountant'], $branch)];
                }
            }
            $policy = $this->policies->current();
            $now = $this->localNow();
            $who = $this->identity->chatIdentities(array_values(array_diff(array_values(array_unique($candidates)), [$this->me()])));
            $needle = Profanity::normalize($text);
            $out = [];
            foreach ($who as $c) {
                if ($text !== '' && $students !== null && ! str_contains(Profanity::normalize($c->displayName), $needle)) {
                    continue;
                }
                $d = PolicyEngine::direct($policy, $sender, $c->roleKeys, $now);
                if (! $d->allowed && ! in_array($d->reason, ['chat-outside-hours', 'chat-quiet-hours'], true)) {
                    continue;
                }
                $out[] = ['userId' => $c->userId, 'displayName' => $c->displayName, 'roleKeys' => $c->roleKeys, 'allowedNow' => $d->allowed, 'reason' => $d->reason];
            }
            usort($out, static fn (array $a, array $b): int => strcmp($a['displayName'], $b['displayName']));

            return array_slice($out, 0, 100);
        });
    }

    // ─────────────── typing (no storage) and the realtime side ───────────────

    public function typing(string $conversationId): void
    {
        $mine = $this->participant($conversationId, $this->me()) ?? throw new NotFoundProblem('Conversation', $conversationId);
        if ($mine['role'] !== 'OBSERVER') {
            $this->fanout->typing($this->context->tenantId(), $conversationId, $this->me());
        }
    }

    /**
     * One message as members see it (realtime delivery).
     *
     * @return MessageView|null
     */
    public function messageForDelivery(string $messageId): ?array
    {
        return $this->load($this->messageQuery()->where('m.id', $messageId))[0] ?? null;
    }

    /** @return list<string> */
    public function members(string $conversationId): array
    {
        return array_map(strval(...), array_keys($this->activeMembers($conversationId)));
    }

    public function displayName(string $userId): ?string
    {
        return ($this->identity->chatIdentities([$userId])[$userId] ?? null)?->displayName;
    }

    /** A file attached to a message is readable by the conversation's members (R23.2); null when no message has it. */
    public function canReadFile(string $fileId): ?bool
    {
        $conversations = TenantDB::table('communication_message')->whereNull('deleted_at')
            ->whereRaw('json_contains(attachments, ?)', [json_encode([['fileId' => $fileId]], JSON_THROW_ON_ERROR)])
            ->distinct()->pluck('conversation_id')->map(static fn (mixed $v): string => (string) $v)->all();
        if ($conversations === []) {
            return null;
        }
        $user = $this->context->current()?->userId;
        if ($user === null) {
            return false;
        }
        foreach ($conversations as $c) {
            if ($this->participant($c, $user) !== null) {
                return true;
            }
        }

        return false;
    }

    // ─────────────── internals ───────────────

    private function me(): string
    {
        return $this->context->require()->requireUser();
    }

    /**
     * @param  CreateInput  $c
     * @param  Policy  $policy
     * @return array<string, mixed>
     */
    private function direct(array $c, string $sender, array $policy, int $now): array
    {
        $others = array_values(array_filter(array_values(array_unique($c['memberIds'])), fn (string $u): bool => $u !== $this->me()));
        if (count($others) !== 1) {
            throw new DomainProblem('one-member-required', 'A direct conversation is with exactly one other person');
        }
        $other = $others[0];
        $ids = $this->identity->chatIdentities([$this->me(), $other]);
        $them = $ids[$other] ?? throw new NotFoundProblem('User', $other);
        if ($this->blocked($this->me(), $other)) {
            throw new ForbiddenProblem('chat-blocked', 'One of you has blocked the other');
        }
        $decision = PolicyEngine::direct($policy, $sender, $them->roleKeys, $now);
        if (! $decision->allowed) {
            throw new ForbiddenProblem((string) $decision->reason, 'The chat policy does not allow this conversation now');
        }
        $pair = [$this->me(), $other];
        sort($pair);
        $key = implode(':', $pair);
        $existing = TenantDB::table('communication_conversation')->where('direct_key', $key)->whereNull('deleted_at')->value('id');
        if ($existing !== null) {
            return $this->view((string) $existing, $this->me());
        }
        $branch = $this->studentBranch(array_values(array_filter([$ids[$this->me()] ?? null, $them])));
        $id = $this->insertConversation('DIRECT', null, null, $branch, false, $decision->supervised, $key);
        $this->addParticipant($id, $this->me(), 'MEMBER');
        $this->addParticipant($id, $other, 'MEMBER');
        if ($decision->supervised) {
            $this->addObservers($id, $branch, $policy);
        }
        $this->audit->record('chat.conversation.create', 'Conversation', $id, null, ['kind' => 'DIRECT', 'supervised' => $decision->supervised]);
        $this->fanout->conversation($this->context->tenantId(), $id);

        return $this->view($id, $this->me());
    }

    /**
     * @param  CreateInput  $c
     * @param  Policy  $policy
     * @return array<string, mixed>
     */
    private function group(array $c, string $sender, array $policy, int $now): array
    {
        $title = $c['title'] !== null && trim($c['title']['ar']) !== '' ? $c['title'] : throw new DomainProblem('title-required', 'A group needs a name');
        $members = array_values(array_filter(array_values(array_unique($c['memberIds'])), fn (string $u): bool => $u !== $this->me()));
        if ($members === []) {
            throw new DomainProblem('members-required', 'Add at least one member');
        }
        if (count($members) > 500) {
            throw new DomainProblem('too-many-members', 'At most 500 members');
        }
        $ids = $this->identity->chatIdentities($members);
        foreach ($members as $m) {
            $who = $ids[$m] ?? throw new NotFoundProblem('User', $m);
            if ($c['kind'] === 'STAFF' && array_intersect($who->roleKeys, PolicyEngine::STAFF) === []) {
                throw new DomainProblem('staff-only', 'Staff groups are for staff');
            }
            $d = PolicyEngine::group($policy, $sender, $who->roleKeys, $now);
            if (! $d->allowed) {
                throw new ForbiddenProblem((string) $d->reason, "The chat policy does not allow {$who->displayName} in this group", ['userId' => $m]);
            }
        }
        if ($c['kind'] === 'STAFF' && ! in_array($sender, PolicyEngine::STAFF, true)) {
            throw new ForbiddenProblem('staff-only', 'Staff groups are for staff');
        }
        $id = $this->insertConversation($c['kind'], $title, null, null, false, false, null);
        $this->addParticipant($id, $this->me(), 'OWNER');
        foreach ($members as $m) {
            $this->addParticipant($id, $m, 'MEMBER');
        }
        $this->audit->record('chat.conversation.create', 'Conversation', $id, null, ['kind' => $c['kind'], 'members' => count($members) + 1]);
        $this->fanout->conversation($this->context->tenantId(), $id);

        return $this->view($id, $this->me());
    }

    /**
     * Class, parents' and subject groups: members come from the roster and the teachers, and are kept in step on reuse.
     *
     * @param  CreateInput  $c
     * @return array<string, mixed>
     */
    private function contextGroup(array $c, string $sender): array
    {
        if (! in_array($sender, PolicyEngine::STAFF, true)) {
            throw new ForbiddenProblem('staff-only', 'Class groups are created by staff');
        }
        $ref = $c['contextRef'] ?? throw new DomainProblem('context-required', 'Choose the class or teaching assignment');
        $today = $this->today();
        if ($c['kind'] === 'SUBJECT') {
            $a = $this->curriculum->assignment($ref) ?? throw new NotFoundProblem('TeachingAssignment', $ref);
            $classId = $a->classSectionId;
            $branch = $classId === null ? null : $this->academic->classInfo($classId)?->branchId;
            $students = $this->curriculum->roster($ref, $today);
            $teachers = [$a->teacherId];
        } else {
            $info = $this->academic->classInfo($ref) ?? throw new NotFoundProblem('Class', $ref);
            $classId = $ref;
            $branch = $info->branchId;
            $teachers = [];
            foreach ($this->curriculum->activeAssignments($today) as $a) {
                if ($a->classSectionId === $ref) {
                    $teachers[$a->teacherId] = true;
                }
            }
            $teachers = array_map(strval(...), array_keys($teachers));
            $students = $this->people->rosters([$ref], $today)[$ref] ?? [];
        }
        if (! $this->seesGroup($branch, $teachers)) {
            throw new NotFoundProblem('Class', $ref);
        }
        $teacherUsers = self::flatten($this->identity->usersOfPersons($teachers));
        $learnerUsers = $c['kind'] === 'PARENTS' ? self::flatten($this->people->guardianUsers($students)) : self::flatten($this->identity->usersOfPersons($students));
        $title = $c['title'] ?? ($classId === null ? null : Binding::show($this->academic->classInfo($classId)?->name));
        $existing = TenantDB::table('communication_conversation')->where('kind', $c['kind'])->where('context_ref', $ref)->whereNull('deleted_at')->value('id');
        $id = $existing === null ? $this->insertConversation($c['kind'], $title, $ref, $branch, false, false, null) : (string) $existing;
        $this->addParticipant($id, $this->me(), 'OWNER');
        foreach ($teacherUsers as $u) {
            $this->addParticipant($id, $u, 'ADMIN');
        }
        foreach (array_values(array_unique($learnerUsers)) as $u) {
            $this->addParticipant($id, $u, 'MEMBER');
        }
        if ($existing === null) {
            $this->audit->record('chat.conversation.create', 'Conversation', $id, null, ['kind' => $c['kind'], 'contextRef' => $ref]);
        }
        $this->fanout->conversation($this->context->tenantId(), $id);

        return $this->view($id, $this->me());
    }

    /**
     * @param  CreateInput  $c
     * @return array<string, mixed>
     */
    private function announcement(array $c, string $sender): array
    {
        if (! in_array($sender, PolicyEngine::STAFF, true)) {
            throw new ForbiddenProblem('staff-only', 'Announcements are sent by staff');
        }
        $title = $c['title'] !== null && trim($c['title']['ar']) !== '' ? $c['title'] : throw new DomainProblem('title-required', 'An announcement channel needs a name');
        $fromClass = [];
        $branch = null;
        if ($c['contextRef'] !== null) {
            $cls = $c['contextRef'];
            $info = $this->academic->classInfo($cls) ?? throw new NotFoundProblem('Class', $cls);
            if (! $this->seesGroup($info->branchId, [])) {
                throw new NotFoundProblem('Class', $cls);
            }
            $branch = $info->branchId;
            $students = $this->people->rosters([$cls], $this->today())[$cls] ?? [];
            $fromClass = [...self::flatten($this->identity->usersOfPersons($students)), ...self::flatten($this->people->guardianUsers($students))];
        }
        $members = array_values(array_filter(array_values(array_unique([...$c['memberIds'], ...$fromClass])), fn (string $u): bool => $u !== $this->me()));
        if ($members === []) {
            throw new DomainProblem('members-required', 'Add members or a class');
        }
        $id = $this->insertConversation('ANNOUNCEMENT', $title, $c['contextRef'], $branch, true, false, null);
        $this->addParticipant($id, $this->me(), 'OWNER');
        foreach ($members as $m) {
            $this->addParticipant($id, $m, 'MEMBER');
        }
        $this->audit->record('chat.conversation.create', 'Conversation', $id, null, ['kind' => 'ANNOUNCEMENT', 'members' => count($members) + 1]);
        $this->fanout->conversation($this->context->tenantId(), $id);

        return $this->view($id, $this->me());
    }

    /** @return Conv */
    private function conversation(string $id): array
    {
        $r = TenantDB::table('communication_conversation')->where('id', $id)->whereNull('deleted_at')->first(['id', 'kind', 'read_only', 'supervised', 'branch_id'])
            ?? throw new NotFoundProblem('Conversation', $id);

        return ['id' => (string) $r->id, 'kind' => (string) $r->kind, 'readOnly' => (bool) $r->read_only, 'supervised' => (bool) $r->supervised,
            'branchId' => $r->branch_id === null ? null : (string) $r->branch_id];
    }

    /** @return Member|null */
    private function participant(string $conversationId, string $userId): ?array
    {
        $r = TenantDB::table('communication_participant')->where('conversation_id', $conversationId)->where('user_id', $userId)->whereNull('left_at')
            ->first(['role', 'last_read_seq', 'muted_until']);

        return $r === null ? null : self::member($r);
    }

    /**
     * Non-members get 404, so conversation ids reveal nothing.
     *
     * @return Member
     */
    private function requireMember(string $conversationId): array
    {
        return $this->participant($conversationId, $this->me()) ?? throw new NotFoundProblem('Conversation', $conversationId);
    }

    /** @return array<string, Member> */
    private function activeMembers(string $conversationId): array
    {
        $out = [];
        foreach (TenantDB::table('communication_participant')->where('conversation_id', $conversationId)->whereNull('left_at')->get(['user_id', 'role', 'last_read_seq', 'muted_until']) as $r) {
            $out[(string) $r->user_id] = self::member($r);
        }

        return $out;
    }

    /** @return Member */
    private static function member(\stdClass $r): array
    {
        return ['role' => (string) $r->role, 'lastReadSeq' => (int) $r->last_read_seq, 'mutedUntil' => $r->muted_until === null ? null : Instant::fromDb((string) $r->muted_until)];
    }

    /** @param array{ar: string, en: string|null}|null $title */
    private function insertConversation(string $kind, ?array $title, ?string $ref, ?string $branch, bool $readOnly, bool $supervised, ?string $directKey): string
    {
        $id = (string) Str::uuid7();
        $now = Instant::toDb(Instant::now());
        TenantDB::insert('communication_conversation', [
            'id' => $id, 'kind' => $kind, 'title' => $title === null ? null : self::encode(Binding::store($title)), 'context_ref' => $ref, 'branch_id' => $branch,
            'read_only' => $readOnly, 'supervised' => $supervised, 'direct_key' => $directKey, 'created_at' => $now, 'created_by' => $this->me(),
            'updated_at' => $now, 'updated_by' => $this->me(),
        ]);

        return $id;
    }

    /** Adds or re-activates a member; an existing member keeps their read position and the higher role. */
    private function addParticipant(string $conversationId, string $userId, string $role): void
    {
        $current = TenantDB::table('communication_participant')->where('conversation_id', $conversationId)->where('user_id', $userId)->first(['role']);
        if ($current === null) {
            TenantDB::insert('communication_participant', ['conversation_id' => $conversationId, 'user_id' => $userId, 'role' => $role, 'joined_at' => Instant::toDb(Instant::now())]);

            return;
        }
        TenantDB::table('communication_participant')->where('conversation_id', $conversationId)->where('user_id', $userId)
            ->update(['left_at' => null, 'role' => in_array($current->role, self::ADMINS, true) ? $current->role : $role]);
    }

    /**
     * Supervisors of the student's branch (or of the whole school) watch the conversation read-only (R24.2).
     *
     * @param  Policy  $policy
     */
    private function addObservers(string $conversationId, ?string $branch, array $policy): void
    {
        $now = Instant::toDb(Instant::now());
        foreach ($this->identity->usersWithRoles($policy['supervisorRoles'], $branch) as $u) {
            TenantDB::insertOrIgnore('communication_participant', ['conversation_id' => $conversationId, 'user_id' => $u, 'role' => 'OBSERVER', 'joined_at' => $now]);
        }
    }

    /** @param list<ChatIdentity> $ids */
    private function studentBranch(array $ids): ?string
    {
        $students = [];
        foreach ($ids as $i) {
            if (($i->personType === PersonType::Student || $i->personType === PersonType::ExternalLearner) && $i->personId !== null) {
                $students[] = $i->personId;
            }
        }
        $branches = $students === [] ? [] : $this->people->studentBranches($students);

        return $branches === [] ? null : reset($branches);
    }

    private function blocked(string $a, string $b): bool
    {
        return TenantDB::table('communication_block')
            ->where(static fn ($w) => $w->where(static fn ($x) => $x->where('user_id', $a)->where('blocked_user_id', $b))
                ->orWhere(static fn ($x) => $x->where('user_id', $b)->where('blocked_user_id', $a)))
            ->exists();
    }

    /**
     * Rules apply at the time of sending: a direct chat follows the pair's rule (hours included), groups the quiet hours.
     *
     * @param  Conv  $conv
     */
    private function checkPolicy(array $conv): void
    {
        $policy = $this->policies->current();
        $sender = $this->senderRole();
        $now = $this->localNow();
        if ($conv['kind'] === 'DIRECT') {
            $other = null;
            foreach ($this->activeMembers($conv['id']) as $u => $p) {
                if ($p['role'] !== 'OBSERVER' && $u !== $this->me()) {
                    $other = (string) $u;
                    break;
                }
            }
            if ($other === null) {
                throw new ConflictProblem('conversation-closed', 'The other person has left');
            }
            if ($this->blocked($this->me(), $other)) {
                throw new ForbiddenProblem('chat-blocked', 'One of you has blocked the other');
            }
            $decision = PolicyEngine::direct($policy, $sender, ($this->identity->chatIdentities([$other])[$other] ?? null)->roleKeys ?? [], $now);
        } else {
            $decision = PolicyEngine::canPostNow($policy, $sender, $now);
        }
        if (! $decision->allowed) {
            throw new ForbiddenProblem((string) $decision->reason, 'The chat policy does not allow sending now');
        }
    }

    /**
     * @param  list<string>  $fileIds
     * @return list<Attachment>
     */
    private function attach(string $kind, array $fileIds): array
    {
        if ($kind !== 'TEXT' && $fileIds === []) {
            throw new DomainProblem('file-required', 'Attach the file');
        }
        if (count($fileIds) > 10) {
            throw new DomainProblem('too-many-files', 'At most 10 files');
        }
        $out = [];
        foreach (array_values(array_unique($fileIds)) as $id) {
            $f = $this->files->requireOwnReadyFile($id, FilePurpose::Chat);
            if ($kind === 'IMAGE' && ! str_starts_with($f->mime, 'image/')) {
                throw new DomainProblem('not-an-image', 'The file is not an image');
            }
            if ($kind === 'VOICE' && ! str_starts_with($f->mime, 'audio/')) {
                throw new DomainProblem('not-audio', 'The file is not a voice note');
            }
            $out[] = ['fileId' => $f->id, 'mime' => $f->mime, 'size' => $f->size, 'durationMs' => null, 'fileName' => $f->fileName];
        }

        return $out;
    }

    /**
     * @param  Conv  $conv
     * @param  array<string, Member>  $members
     * @param  list<string>  $mentions
     */
    private function pushOffline(array $conv, array $members, string $messageId, ?string $body, string $kind, array $mentions, DateTimeImmutable $now): void
    {
        $recipients = [];
        foreach ($members as $u => $p) {
            $u = (string) $u;
            if ($u !== $this->me() && $p['role'] !== 'OBSERVER' && ($p['mutedUntil'] === null || $p['mutedUntil'] < $now || in_array($u, $mentions, true))) {
                $recipients[] = $u;
            }
        }
        if ($recipients === []) {
            return;
        }
        $offline = array_values(array_diff($recipients, $this->presence->online($recipients)));
        if ($offline === []) {
            return;
        }
        $sender = $this->displayName($this->me()) ?? '';
        $preview = match ($kind) {
            'TEXT' => mb_substr($body ?? '', 0, 120, 'UTF-8'),
            'IMAGE' => '📷',
            'VOICE' => '🎤',
            default => '📎',
        };
        $this->notifications->notify(new NotificationRequest(
            $offline, 'chat.message', NotificationCategory::Chat, ['sender.name' => $sender, 'message.preview' => $preview],
            "chat:{$messageId}", "/chat/{$conv['id']}", payload: ['conversationId' => $conv['id']],
        ));
    }

    /** The role the sender acts in now (their active context), else their first role. */
    private function senderRole(): string
    {
        $ctx = $this->context->require();
        $key = $ctx->assignmentId === null ? null : $this->identity->roleKeyOf($ctx->assignmentId);
        $key ??= ($this->identity->chatIdentities([$this->me()])[$this->me()] ?? null)->roleKeys[0] ?? null;

        return $key ?? throw new ForbiddenProblem('chat-policy-denied', 'No role to chat in');
    }

    /** @param list<string> $teachers */
    private function seesGroup(?string $branch, array $teachers): bool
    {
        $s = $this->context->require()->scope;

        return match ($s->kind) {
            AccessScope::TENANT, AccessScope::PLATFORM => true,
            AccessScope::BRANCHES, AccessScope::DEPARTMENT => $branch !== null && in_array($branch, $s->branchIds, true),
            AccessScope::ASSIGNMENTS => $s->teacherId !== null && in_array($s->teacherId, $teachers, true),
            default => false,
        };
    }

    private function zone(): string
    {
        $tz = $this->tenancy->tenantInfo($this->context->tenantId())?->settings->timeZone;

        return is_string($tz) && in_array($tz, timezone_identifiers_list(), true) ? $tz : 'Africa/Cairo';
    }

    /** Seconds since midnight, school time. */
    private function localNow(): int
    {
        return (int) CarbonImmutable::now($this->zone())->secondsSinceMidnight();
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now($this->zone())->toDateString(), 'UTC');
    }

    /** @return array<string, mixed> */
    private function view(string $id, string $user): array
    {
        $r = TenantDB::table('communication_conversation', 'c')
            ->join('communication_participant as p', static fn ($j) => $j->on('p.conversation_id', '=', 'c.id')->on('p.tenant_id', '=', 'c.tenant_id'))
            ->where('p.user_id', $user)->where('c.id', $id)
            ->first(['c.id', 'c.kind', 'c.title', 'c.read_only', 'c.supervised', 'p.role', 'p.last_read_seq', 'p.muted_until'])
            ?? throw new NotFoundProblem('Conversation', $id);
        $lastRead = (int) $r->last_read_seq;
        $members = TenantDB::table('communication_participant')->where('conversation_id', $id)->whereNull('left_at')->where('role', '!=', 'OBSERVER')->count();
        $unread = TenantDB::table('communication_message')->where('conversation_id', $id)->where('seq', '>', $lastRead)->where('sender_id', '!=', $user)->whereNull('deleted_at')->count();
        $muted = $r->muted_until !== null && Instant::fromDb((string) $r->muted_until) > Instant::now();
        $last = $this->load($this->messageQuery()->where('m.conversation_id', $id)->orderByDesc('m.seq')->limit(1))[0] ?? null;
        $pinned = TenantDB::table('communication_message')->where('conversation_id', $id)->where('pinned', true)->whereNull('deleted_at')->orderBy('seq')
            ->pluck('id')->map(static fn (mixed $v): string => (string) $v)->all();
        $rows = TenantDB::table('communication_participant')->where('conversation_id', $id)->whereNull('left_at')->oldest('joined_at')->limit(60)
            ->get(['user_id', 'role', 'last_read_seq'])->values()->all();
        $rows = array_values($rows);
        $names = $this->identity->chatIdentities(array_map(static fn (object $m): string => (string) $m->user_id, $rows));
        $kind = (string) $r->kind;
        $title = $r->title === null ? null : Binding::show(self::decode((string) $r->title));
        if ($title === null && $kind === 'DIRECT') {
            foreach ($rows as $m) {
                if ((string) $m->user_id !== $user && $m->role !== 'OBSERVER' && isset($names[(string) $m->user_id])) {
                    $n = $names[(string) $m->user_id]->displayName;
                    $title = ['ar' => $n, 'en' => $n];
                    break;
                }
            }
        }

        return [
            'id' => (string) $r->id, 'kind' => $kind, 'title' => $title, 'readOnly' => (bool) $r->read_only, 'supervised' => (bool) $r->supervised,
            'memberCount' => $members, 'lastMessage' => $last, 'unreadCount' => $unread, 'muted' => $muted, 'myRole' => (string) $r->role,
            'pinnedMessageIds' => $pinned, 'lastReadSeq' => $lastRead,
            'members' => array_map(static fn (object $m): array => [
                'userId' => (string) $m->user_id, 'displayName' => ($names[(string) $m->user_id] ?? null)->displayName ?? '', 'role' => (string) $m->role,
                'lastReadSeq' => (int) $m->last_read_seq,
            ], $rows),
        ];
    }

    private function messageQuery(): Builder
    {
        return TenantDB::table('communication_message', 'm')->select([
            'm.id', 'm.conversation_id', 'm.seq', 'm.client_msg_id', 'm.sender_id', 'm.kind', 'm.body', 'm.attachments', 'm.reply_to_id', 'm.mention_ids',
            'm.pinned', 'm.deleted_at', 'm.edited_at', 'm.sent_at',
        ]);
    }

    /** @return MessageView */
    private function message(string $id): array
    {
        return $this->load($this->messageQuery()->where('m.id', $id))[0] ?? throw new NotFoundProblem('Message', $id);
    }

    /** @return list<MessageView> */
    private function load(Builder $query): array
    {
        $rows = array_values($query->get()->all());
        $names = $this->identity->chatIdentities(array_values(array_unique(array_map(static fn (object $r): string => (string) $r->sender_id, $rows))));

        return array_map(static function (object $r) use ($names): array {
            $deleted = $r->deleted_at !== null;
            /** @var list<Attachment> $attachments */
            $attachments = $deleted ? [] : array_map(static fn (array $a): array => [
                'fileId' => (string) $a['fileId'], 'mime' => $a['mime'] ?? null, 'size' => $a['size'] ?? null, 'durationMs' => $a['durationMs'] ?? null,
                'fileName' => $a['fileName'] ?? null,
            ], array_values(self::decode((string) $r->attachments)));
            $mentions = self::decode((string) $r->mention_ids);

            return [
                'id' => (string) $r->id, 'conversationId' => (string) $r->conversation_id, 'seq' => (int) $r->seq, 'clientMsgId' => (string) $r->client_msg_id,
                'senderId' => (string) $r->sender_id, 'senderName' => ($names[(string) $r->sender_id] ?? null)?->displayName, 'kind' => (string) $r->kind,
                'body' => $deleted || $r->body === null ? null : (string) $r->body, 'attachments' => $attachments,
                'replyToId' => $r->reply_to_id === null ? null : (string) $r->reply_to_id,
                'mentionIds' => array_map(strval(...), array_is_list($mentions) ? $mentions : []), 'pinned' => (bool) $r->pinned, 'deleted' => $deleted,
                'editedAt' => $r->edited_at === null ? null : Instant::toJson(Instant::fromDb((string) $r->edited_at)),
                'sentAt' => Instant::toJson(Instant::fromDb((string) $r->sent_at)), 'readCount' => null,
            ];
        }, $rows);
    }

    /**
     * Read counts per message for groups of at most 50 members (R23.2); larger groups show none.
     *
     * @param  list<MessageView>  $rows
     * @return list<MessageView>
     */
    private function withReadCounts(string $conversationId, array $rows): array
    {
        $reads = array_filter($this->activeMembers($conversationId), static fn (array $p): bool => $p['role'] !== 'OBSERVER');
        if (count($reads) > 50) {
            return $rows;
        }

        return array_map(static function (array $m) use ($reads): array {
            $n = 0;
            foreach ($reads as $u => $p) {
                if ((string) $u !== $m['senderId'] && $p['lastReadSeq'] >= $m['seq']) {
                    $n++;
                }
            }
            $m['readCount'] = $n;

            return $m;
        }, $rows);
    }

    /** The FULLTEXT column: `communication.normalize(body)` split into words, as PostgreSQL's `simple` tsvector. */
    private static function searchWords(?string $body): ?string
    {
        if ($body === null) {
            return null;
        }
        $words = preg_split('/[^\p{L}\p{N}]+/u', ArabicNormalizer::communication($body), -1, PREG_SPLIT_NO_EMPTY);

        return $words === false || $words === [] ? null : implode(' ', $words);
    }

    /**
     * @param  array<string, list<string>>  $byKey
     * @return list<string>
     */
    private static function flatten(array $byKey): array
    {
        $out = [];
        foreach ($byKey as $ids) {
            foreach ($ids as $id) {
                $out[] = $id;
            }
        }

        return $out;
    }

    private static function encode(mixed $v): string
    {
        return json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<array-key, mixed> */
    private static function decode(string $json): array
    {
        $v = json_decode($json, true, 64, JSON_THROW_ON_ERROR);

        return is_array($v) ? $v : [];
    }
}
