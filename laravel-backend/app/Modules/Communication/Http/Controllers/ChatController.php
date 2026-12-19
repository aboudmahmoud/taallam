<?php

declare(strict_types=1);

namespace App\Modules\Communication\Http\Controllers;

use App\Modules\Communication\Chat\ChatService;
use App\Modules\Communication\Chat\PolicyStore;
use App\Modules\Communication\Moderation\ModerationService;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use App\Platform\Versioning\Versioning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * M23–M24 REST endpoints (Kotlin `ChatController`). Sending also works here (same rules as STOMP), for clients that
 * cannot keep a socket open.
 */
final readonly class ChatController
{
    private const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(private ChatService $chat, private PolicyStore $policies, private ModerationService $moderation) {}

    public function list(Request $request): JsonResponse
    {
        return self::json($this->chat->list(self::queryString($request, 'cursor'), Binding::optionalInt(self::queryInt($request, 'limit'))));
    }

    public function create(Request $request): JsonResponse
    {
        $b = self::body($request);
        if (! array_key_exists('kind', $b)) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->chat->create([
            'kind' => Binding::enum($b['kind'], ChatService::KINDS), 'title' => self::title($b['title'] ?? null),
            'memberIds' => self::ids($b['memberIds'] ?? []), 'contextRef' => Binding::optionalUuid($b['contextRef'] ?? null),
        ]), 201);
    }

    public function get(string $id): JsonResponse
    {
        return self::json($this->chat->get(Binding::uuid($id)));
    }

    public function messages(Request $request, string $id): JsonResponse
    {
        return self::json($this->chat->messages(Binding::uuid($id), Binding::optionalInt(self::queryInt($request, 'beforeSeq')),
            Binding::optionalInt(self::queryInt($request, 'afterSeq')), Binding::optionalInt(self::queryInt($request, 'limit'))));
    }

    public function send(Request $request, string $id): JsonResponse
    {
        return self::json($this->chat->send(Binding::uuid($id), self::sendInput(self::body($request))), 201);
    }

    public function read(Request $request, string $id): Response
    {
        $b = self::body($request);
        if (! array_key_exists('lastReadSeq', $b)) {
            throw new MalformedBodyProblem;
        }
        $this->chat->read(Binding::uuid($id), Binding::int($b['lastReadSeq']));

        return response()->noContent();
    }

    public function settings(Request $request, string $id): Response
    {
        $b = self::body($request);
        $this->chat->settings(Binding::uuid($id), Binding::optionalBool($b['muted'] ?? null), Binding::optionalInstant($b['mutedUntil'] ?? null));

        return response()->noContent();
    }

    public function addMembers(Request $request, string $id): Response
    {
        $b = self::body($request);
        if (! array_key_exists('userIds', $b)) {
            throw new MalformedBodyProblem;
        }
        $this->chat->addMembers(Binding::uuid($id), self::ids($b['userIds']));

        return response()->noContent();
    }

    public function edit(Request $request, string $id): JsonResponse
    {
        $b = self::body($request);

        return self::json($this->chat->edit(Binding::uuid($id), Binding::optionalString($b['body'] ?? null), Binding::optionalBool($b['pinned'] ?? null)));
    }

    public function delete(string $id): Response
    {
        $this->chat->delete(Binding::uuid($id));

        return response()->noContent();
    }

    public function report(Request $request, string $id): Response
    {
        $b = self::body($request);
        $this->chat->report(Binding::uuid($id), Binding::string($b['reason'] ?? null), Binding::optionalString($b['note'] ?? null));

        return response()->noContent(201);
    }

    public function contacts(Request $request): JsonResponse
    {
        return self::json($this->chat->contacts(self::queryString($request, 'q')));
    }

    public function search(Request $request): JsonResponse
    {
        return self::json($this->chat->search(Binding::string(self::queryString($request, 'q')), Binding::optionalUuid(self::queryString($request, 'conversationId')),
            Binding::optionalInt(self::queryInt($request, 'limit'))));
    }

    public function block(Request $request): Response
    {
        $this->chat->block(Binding::uuid(self::body($request)['userId'] ?? null));

        return response()->noContent();
    }

    public function unblock(string $userId): Response
    {
        $this->chat->unblock(Binding::uuid($userId));

        return response()->noContent();
    }

    public function policy(): JsonResponse
    {
        $p = $this->policies->current();

        return self::json($p)->setEtag((string) $p['version']);
    }

    public function savePolicy(Request $request): JsonResponse
    {
        $p = $this->policies->save(PolicyStore::fromBody(self::body($request)), Versioning::expected($request));

        return self::json($p)->setEtag((string) $p['version']);
    }

    public function reports(Request $request): JsonResponse
    {
        return self::json($this->moderation->reports(self::queryString($request, 'status')));
    }

    public function decide(Request $request, string $id): JsonResponse
    {
        return self::json($this->moderation->decide(Binding::uuid($id), Binding::string(self::body($request)['status'] ?? null)));
    }

    public function export(Request $request): JsonResponse
    {
        $b = self::body($request);

        return self::json($this->moderation->export([
            'conversationIds' => self::ids($b['conversationIds'] ?? []), 'userId' => Binding::optionalUuid($b['userId'] ?? null),
            'from' => Binding::optionalInstant($b['from'] ?? null), 'to' => Binding::optionalInstant($b['to'] ?? null), 'reason' => Binding::string($b['reason'] ?? null),
        ]), 202);
    }

    /**
     * The MessageSend body (also the STOMP `chat.send` frame).
     *
     * @param  array<array-key, mixed>  $b
     * @return array{clientMsgId: string, kind: string, body: string|null, fileIds: list<string>, replyToId: string|null, mentionIds: list<string>}
     */
    public static function sendInput(array $b): array
    {
        if (! array_key_exists('clientMsgId', $b)) {
            throw new MalformedBodyProblem;
        }

        return [
            'clientMsgId' => Binding::string($b['clientMsgId']), 'kind' => Binding::optionalString($b['kind'] ?? null) ?? 'TEXT',
            'body' => Binding::optionalString($b['body'] ?? null), 'fileIds' => self::ids($b['fileIds'] ?? []),
            'replyToId' => Binding::optionalUuid($b['replyToId'] ?? null), 'mentionIds' => self::ids($b['mentionIds'] ?? []),
        ];
    }

    /** @return list<string> */
    public static function ids(mixed $v): array
    {
        return $v === null ? [] : array_map(Binding::uuid(...), Binding::list($v));
    }

    /**
     * A LocalizedText that may be blank (the service answers `title-required`).
     *
     * @return array{ar: string, en: string|null}|null
     */
    private static function title(mixed $v): ?array
    {
        if ($v === null) {
            return null;
        }
        $o = Binding::object($v);
        if (! array_key_exists('ar', $o)) {
            throw new MalformedBodyProblem;
        }

        return ['ar' => Binding::string($o['ar']), 'en' => Binding::optionalString($o['en'] ?? null)];
    }

    /** @return array<array-key, mixed> */
    private static function body(Request $request): array
    {
        return Binding::object($request->json()->all());
    }

    private static function queryString(Request $request, string $name): ?string
    {
        $v = $request->query($name);

        return is_string($v) ? $v : null;
    }

    private static function queryInt(Request $request, string $name): ?int
    {
        $v = $request->query($name);
        if ($v === null) {
            return null;
        }
        if (! is_string($v) || preg_match('/^-?\d+$/', $v) !== 1) {
            throw new MalformedBodyProblem;
        }

        return (int) $v;
    }

    private static function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], self::JSON);
    }
}
