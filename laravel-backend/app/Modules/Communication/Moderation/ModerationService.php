<?php

declare(strict_types=1);

namespace App\Modules\Communication\Moderation;

use App\Modules\Documents\Api\Html;
use App\Modules\Documents\DocumentsApi;
use App\Modules\Files\Api\FilePurpose;
use App\Modules\Files\FilesApi;
use App\Modules\Identity\IdentityApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Jobs\JobOutcome;
use App\Platform\Jobs\JobService;
use App\Platform\Jobs\JobView;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use Throwable;

/**
 * Chat moderation (R24.2–R24.3, Kotlin `ModerationService`): reports, their decisions, and exports for investigation.
 * Moderators see reports of the conversations of their branch (the whole school for school-wide roles). An export is a
 * job that writes the selected conversations, deleted messages included, as JSON and (when the PDF renderer is
 * available) as PDF; only the person who asked can download it, and every export is audited with its reason.
 *
 * @phpstan-type ExportRequest array{conversationIds: list<string>, userId: string|null, from: CarbonImmutable|null, to: CarbonImmutable|null, reason: string}
 */
final readonly class ModerationService
{
    public const array DECISIONS = ['ACTIONED', 'DISMISSED'];

    public function __construct(
        private TenantContext $context,
        private IdentityApi $identity,
        private FilesApi $files,
        private DocumentsApi $documents,
        private JobService $jobs,
        private AuditTrail $audit,
    ) {}

    /** @return list<array<string, mixed>> */
    public function reports(?string $status): array
    {
        return TenantDB::transaction(fn (): array => $this->load($status, null));
    }

    /**
     * ACTIONED hides the message from members (a tombstone); DISMISSED closes the report.
     *
     * @return array<string, mixed>
     */
    public function decide(string $id, string $status): array
    {
        return TenantDB::transaction(function () use ($id, $status): array {
            if (! in_array($status, self::DECISIONS, true)) {
                throw new DomainProblem('invalid-status', 'Choose ACTIONED or DISMISSED');
            }
            $report = $this->load(null, $id)[0] ?? throw new NotFoundProblem('MessageReport', $id);
            if ($report['status'] !== 'OPEN') {
                throw new DomainProblem('report-closed', 'This report was already decided');
            }
            $now = Instant::toDb(Instant::now());
            TenantDB::table('communication_message_report')->where('id', $id)->update(['status' => $status, 'resolved_by' => $this->context->require()->userId, 'resolved_at' => $now]);
            if ($status === 'ACTIONED') {
                TenantDB::table('communication_message')->where('id', $report['messageId'])->whereNull('deleted_at')->update(['deleted_at' => $now]);
                TenantDB::table('communication_message')->where('id', $report['messageId'])->update(['pinned' => false]);
            }
            $this->audit->record('chat.report.decide', 'MessageReport', $id, ['status' => 'OPEN'], ['status' => $status, 'messageId' => $report['messageId']]);

            return $this->load(null, $id)[0];
        });
    }

    /** @param ExportRequest $r */
    public function export(array $r): JobView
    {
        $reason = trim($r['reason']);
        if (mb_strlen($reason, 'UTF-8') < 10) {
            throw new DomainProblem('reason-too-short', 'Explain the reason (at least 10 characters)');
        }
        if ($r['conversationIds'] === [] && $r['userId'] === null) {
            throw new DomainProblem('criteria-required', 'Choose conversations or a user');
        }
        $exportId = (string) Str::uuid7();
        $requester = $this->context->require()->requireUser();
        $visible = TenantDB::transaction(function () use ($r, $exportId, $requester, $reason): array {
            $ids = $r['conversationIds'] !== [] ? array_values(array_unique($r['conversationIds']))
                : TenantDB::table('communication_participant')->where('user_id', $r['userId'])->pluck('conversation_id')->map(static fn (mixed $v): string => (string) $v)->all();
            $visible = $ids === [] ? [] : $this->scoped(TenantDB::table('communication_conversation', 'c')->whereIn('c.id', $ids))
                ->pluck('c.id')->map(static fn (mixed $v): string => (string) $v)->all();
            if ($r['conversationIds'] !== [] && count($visible) !== count($ids)) {
                throw new NotFoundProblem('Conversation', array_values(array_diff($ids, $visible))[0]);
            }
            TenantDB::insert('communication_export', [
                'id' => $exportId, 'requested_by' => $requester, 'reason' => $reason, 'status' => 'RUNNING', 'created_at' => Instant::toDb(Instant::now()),
                'criteria' => json_encode([
                    'conversationIds' => $visible, 'userId' => $r['userId'], 'from' => $r['from'] === null ? null : Instant::toJson($r['from']),
                    'to' => $r['to'] === null ? null : Instant::toJson($r['to']),
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            ]);
            $this->audit->record('chat.export', 'ChatExport', $exportId, null, ['reason' => $reason, 'conversations' => count($visible), 'userId' => $r['userId']]);

            return array_values($visible);
        });

        return $this->jobs->start('chat.export', new ChatExportWork($exportId, $visible, $r['from']?->toIso8601ZuluString('microsecond'), $r['to']?->toIso8601ZuluString('microsecond'), $reason));
    }

    /**
     * The export job's body (runs as the requester).
     *
     * @param  list<string>  $conversations
     */
    public function runExport(string $exportId, array $conversations, ?CarbonImmutable $from, ?CarbonImmutable $to, string $reason, callable $progress): JobOutcome
    {
        try {
            $doc = TenantDB::transaction(fn (): array => $this->collect($conversations, $from, $to));
            $progress(50);
            $stamp = CarbonImmutable::now('UTC')->format('Ymd-Hi');
            $json = $this->files->store("chat-export-{$stamp}.json", 'application/json', FilePurpose::Generated,
                json_encode([...$doc, 'reason' => $reason], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $pdf = $this->documents->available() ? $this->files->store("chat-export-{$stamp}.pdf", 'application/pdf', FilePurpose::Generated, $this->documents->renderPdf($this->pdf($doc, $reason))) : null;
            TenantDB::transaction(fn (): int => TenantDB::table('communication_export')->where('id', $exportId)->update(['json_file_id' => $json->id, 'pdf_file_id' => $pdf?->id, 'status' => 'DONE']));

            return new JobOutcome($pdf->id ?? $json->id, ['exportId' => $exportId, 'jsonFileId' => $json->id, 'pdfFileId' => $pdf?->id, 'conversations' => count($conversations)]);
        } catch (Throwable $e) {
            TenantDB::transaction(fn (): int => TenantDB::table('communication_export')->where('id', $exportId)->update(['status' => 'FAILED']));
            throw $e;
        }
    }

    /** An export file is readable only by the person who asked for it; null when it is not an export. */
    public function canRead(string $fileId): ?bool
    {
        $owner = TenantDB::table('communication_export')->where(static fn ($w) => $w->where('json_file_id', $fileId)->orWhere('pdf_file_id', $fileId))->value('requested_by');

        return $owner === null ? null : (string) $owner === $this->context->current()?->userId;
    }

    /** @return list<array<string, mixed>> */
    private function load(?string $status, ?string $id): array
    {
        $q = $this->scoped(TenantDB::table('communication_message_report', 'r')
            ->join('communication_conversation as c', static fn ($j) => $j->on('c.id', '=', 'r.conversation_id')->on('c.tenant_id', '=', 'r.tenant_id'))
            ->leftJoin('communication_message as m', static fn ($j) => $j->on('m.id', '=', 'r.message_id')->on('m.tenant_id', '=', 'r.tenant_id')))
            ->select(['r.id', 'r.message_id', 'r.conversation_id', 'r.reporter_id', 'r.reason', 'r.note', 'r.status', 'r.created_at',
                'm.seq', 'm.client_msg_id', 'm.sender_id', 'm.kind', 'm.body', 'm.sent_at', 'm.deleted_at', 'm.edited_at'])
            ->latest('r.created_at')->limit(500);
        if ($status !== null) {
            $q->where('r.status', $status);
        }
        if ($id !== null) {
            $q->where('r.id', $id);
        }
        $rows = array_values($q->get()->all());
        $people = [];
        foreach ($rows as $r) {
            foreach ([$r->sender_id, $r->reporter_id] as $u) {
                if ($u !== null) {
                    $people[] = (string) $u;
                }
            }
        }
        $names = $this->identity->chatIdentities(array_values(array_unique($people)));

        return array_map(static function (object $r) use ($names): array {
            $message = $r->sent_at === null ? null : [
                'id' => (string) $r->message_id, 'conversationId' => (string) $r->conversation_id, 'seq' => (int) $r->seq, 'clientMsgId' => (string) $r->client_msg_id,
                'senderId' => (string) $r->sender_id, 'senderName' => ($names[(string) $r->sender_id] ?? null)?->displayName, 'kind' => (string) $r->kind,
                'body' => $r->body === null ? null : (string) $r->body, 'attachments' => [], 'replyToId' => null, 'mentionIds' => [], 'pinned' => false,
                'deleted' => $r->deleted_at !== null, 'editedAt' => $r->edited_at === null ? null : Instant::toJson(Instant::fromDb((string) $r->edited_at)),
                'sentAt' => Instant::toJson(Instant::fromDb((string) $r->sent_at)), 'readCount' => null,
            ];

            return [
                'id' => (string) $r->id, 'messageId' => (string) $r->message_id, 'conversationId' => (string) $r->conversation_id,
                'reporterId' => $r->reporter_id === null ? null : (string) $r->reporter_id, 'reason' => (string) $r->reason, 'note' => $r->note === null ? null : (string) $r->note,
                'status' => (string) $r->status, 'createdAt' => Instant::toJson(Instant::fromDb((string) $r->created_at)), 'message' => $message,
                'reporterName' => $r->reporter_id === null ? null : ($names[(string) $r->reporter_id] ?? null)?->displayName,
            ];
        }, $rows);
    }

    /**
     * @param  list<string>  $conversations
     * @return array{exportedAt: string, users: array<string, string>, conversations: list<array<string, mixed>>}
     */
    private function collect(array $conversations, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $out = [];
        $users = [];
        foreach ($conversations as $c) {
            $head = TenantDB::table('communication_conversation')->where('id', $c)->first(['id', 'kind', 'title', 'supervised', 'created_at']);
            $members = TenantDB::table('communication_participant')->where('conversation_id', $c)->get(['user_id', 'role', 'joined_at', 'left_at'])->all();
            $messages = TenantDB::table('communication_message')->where('conversation_id', $c)
                ->where('sent_at', '>=', Instant::toDb($from ?? CarbonImmutable::createFromTimestampUTC(0)))
                ->where('sent_at', '<=', Instant::toDb($to ?? CarbonImmutable::parse('9999-12-31T00:00:00Z')))
                ->orderBy('seq')->get(['id', 'seq', 'sender_id', 'kind', 'body', 'attachments', 'sent_at', 'edited_at', 'deleted_at', 'flagged'])->all();
            foreach ($members as $m) {
                $users[] = (string) $m->user_id;
            }
            foreach ($messages as $m) {
                $users[] = (string) $m->sender_id;
            }
            $out[] = [
                'conversation' => $head === null ? null : ['id' => (string) $head->id, 'kind' => (string) $head->kind,
                    'title' => $head->title === null ? null : Binding::show((array) json_decode((string) $head->title, true)), 'supervised' => (bool) $head->supervised,
                    'created_at' => Instant::toJson(Instant::fromDb((string) $head->created_at))],
                'members' => array_map(static fn (object $m): array => ['user_id' => (string) $m->user_id, 'role' => (string) $m->role,
                    'joined_at' => Instant::toJson(Instant::fromDb((string) $m->joined_at)), 'left_at' => $m->left_at === null ? null : Instant::toJson(Instant::fromDb((string) $m->left_at))], $members),
                'messages' => array_map(static fn (object $m): array => ['id' => (string) $m->id, 'seq' => (int) $m->seq, 'sender_id' => (string) $m->sender_id,
                    'kind' => (string) $m->kind, 'body' => $m->body === null ? null : (string) $m->body, 'attachments' => json_decode((string) $m->attachments, true),
                    'sent_at' => Instant::toJson(Instant::fromDb((string) $m->sent_at)), 'edited_at' => $m->edited_at === null ? null : Instant::toJson(Instant::fromDb((string) $m->edited_at)),
                    'deleted_at' => $m->deleted_at === null ? null : Instant::toJson(Instant::fromDb((string) $m->deleted_at)), 'flagged' => (bool) $m->flagged], $messages),
            ];
        }
        $names = [];
        foreach ($this->identity->chatIdentities(array_values(array_unique($users))) as $id => $i) {
            $names[$id] = $i->displayName;
        }

        return ['exportedAt' => Instant::toJson(Instant::now()), 'users' => $names, 'conversations' => $out];
    }

    /** @param array{exportedAt: string, users: array<string, string>, conversations: list<array<string, mixed>>} $doc */
    private function pdf(array $doc, string $reason): string
    {
        $body = '<h1>تصدير محادثات للتحقيق</h1><p>'.Html::esc($reason).'</p>';
        foreach ($doc['conversations'] as $c) {
            /** @var array{id: string, kind: string}|null $head */
            $head = $c['conversation'];
            $body .= '<h2>'.Html::esc($head['kind'] ?? '').' — '.Html::esc($head['id'] ?? '').'</h2><table><tbody>';
            /** @var list<array{seq: int, sent_at: string, sender_id: string, body: string|null, kind: string, deleted_at: string|null}> $messages */
            $messages = $c['messages'];
            foreach ($messages as $m) {
                $body .= '<tr><td dir="ltr">'.$m['seq'].'</td><td dir="ltr">'.Html::esc($m['sent_at']).'</td><td>'.Html::esc($doc['users'][$m['sender_id']] ?? $m['sender_id'])
                    .'</td><td>'.Html::esc($m['body'] ?? '['.$m['kind'].']');
                if ($m['deleted_at'] !== null) {
                    $body .= ' <b>(محذوفة)</b>';
                }
                $body .= '</td></tr>';
            }
            $body .= '</tbody></table>';
        }

        return $this->documents->page('Chat export', 'ar', $body, 'table{width:100%;border-collapse:collapse}td{border:0.2mm solid #999;padding:1.5mm;vertical-align:top}');
    }

    /** Moderators see conversations of their branches; school-wide roles see all (a condition on `c`). */
    private function scoped(Builder $q): Builder
    {
        $s = $this->context->require()->scope;

        return match ($s->kind) {
            AccessScope::TENANT, AccessScope::PLATFORM => $q,
            AccessScope::BRANCHES, AccessScope::DEPARTMENT => $s->branchIds === [] ? $q->whereRaw('1 = 0') : $q->whereIn('c.branch_id', $s->branchIds),
            default => $q->whereRaw('1 = 0'),
        };
    }
}
