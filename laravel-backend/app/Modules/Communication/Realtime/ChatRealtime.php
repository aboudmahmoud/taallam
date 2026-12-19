<?php

declare(strict_types=1);

namespace App\Modules\Communication\Realtime;

use App\Modules\Communication\Chat\ChatService;
use App\Modules\Communication\Http\Controllers\ChatController;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\AccessDeniedProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\ProblemException;
use App\Platform\Realtime\Gateway\GatewayRefusal;
use App\Platform\Realtime\Gateway\GatewaySession;
use App\Platform\Realtime\Gateway\Outbound;
use App\Platform\Realtime\Gateway\RealtimeApplication;
use App\Platform\Security\Authz;
use App\Platform\Tenancy\Contracts\FeatureFlags;
use App\Platform\Tenancy\SystemAccess;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The STOMP side of chat (Kotlin `ChatStompController`, `ChatListener`, `StompAuthInterceptor` checks): the same rules
 * and results as the REST endpoints. Clients send to `/app/chat.send`, `/app/chat.read` and `/app/chat.typing`, and hear
 * on their own queues: `/user/queue/chat` (messages, edits, receipts, typing, conversation changes), `/user/queue/acks`
 * and `/user/queue/errors`.
 *
 * Allow-listed in `tenancy.system_callers`: bus events and presence heart-beats arrive outside any session.
 */
final readonly class ChatRealtime implements RealtimeApplication
{
    private const int JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(
        private ChatService $chat,
        private PresenceRegistry $presence,
        private FeatureFlags $features,
        private SystemAccess $system,
    ) {}

    public function queues(): array
    {
        return ['/user/queue/chat', '/user/queue/acks', '/user/queue/errors'];
    }

    public function channels(): array
    {
        return [ChatFanout::CHANNEL];
    }

    public function admit(): void
    {
        if (! $this->features->isEnabled('chat')) {
            throw new GatewayRefusal('feature-disabled');
        }
        if (! Authz::has('chat:conversation:view')) {
            throw new GatewayRefusal('forbidden');
        }
    }

    public function receive(string $destination, string $body): ?Outbound
    {
        if (! in_array($destination, ['/app/chat.send', '/app/chat.read', '/app/chat.typing'], true)) {
            return null;
        }
        $b = self::body($body);
        switch ($destination) {
            case '/app/chat.send':
                Authz::require('chat:message:send');
                $conversation = self::conversation($b);
                $s = ChatController::sendInput($b);
                $m = $this->chat->send($conversation, $s);

                return self::ack($s['clientMsgId'], $conversation, $m['id'], $m['seq']);
            case '/app/chat.read':
                $this->chat->read(self::conversation($b), Binding::int($b['lastReadSeq'] ?? null));

                return null;
            case '/app/chat.typing':
                Authz::require('chat:message:send');
                $this->chat->typing(Binding::uuid($b['conversationId'] ?? null));

                return null;
            default:
                return null;
        }
    }

    public function failed(Throwable $e, string $destination, string $body): Outbound
    {
        try {
            $b = self::body($body);
        } catch (Throwable) {
            $b = [];
        }
        $clientMsgId = is_string($b['clientMsgId'] ?? null) ? $b['clientMsgId'] : '';
        $conversation = is_string($b['conversationId'] ?? null) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $b['conversationId']) === 1
            ? strtolower($b['conversationId']) : '00000000-0000-0000-0000-000000000000';
        $code = match (true) {
            $e instanceof AccessDeniedProblem => 'forbidden',
            $e instanceof ProblemException => $e->problemCode(),
            default => 'internal-error',
        };
        if ($code === 'internal-error') {
            Log::error('Chat frame failed: '.$e->getMessage(), ['exception' => $e]);
        }

        return new Outbound('/user/queue/errors', json_encode([
            'clientMsgId' => $clientMsgId, 'conversationId' => $conversation, 'id' => null, 'seq' => null, 'code' => $code, 'message' => $e->getMessage(),
        ], self::JSON));
    }

    public function deliver(string $channel, array $payload, Closure $connected): array
    {
        $tenant = (string) ($payload['t'] ?? '');
        $conversation = (string) ($payload['c'] ?? '');
        $type = (string) ($payload['type'] ?? '');
        $user = isset($payload['u']) ? (string) $payload['u'] : null;

        return $this->system->asSystem($tenant, 'chat delivery', function () use ($conversation, $type, $user, $payload, $connected): array {
            $members = array_values(array_filter($this->chat->members($conversation), static fn (string $m): bool => $connected($m)));
            if ($members === []) {
                return [];
            }
            $event = ['type' => $type, 'conversationId' => $conversation, 'message' => null, 'userId' => null, 'displayName' => null, 'seq' => null];
            switch ($type) {
                case 'message':
                case 'update':
                    $m = $this->chat->messageForDelivery((string) ($payload['m'] ?? ''));
                    if ($m === null) {
                        return [];
                    }
                    $event['message'] = $m;
                    break;
                case 'read':
                    $event = [...$event, 'userId' => $user, 'seq' => (int) ($payload['s'] ?? 0)];
                    break;
                case 'typing':
                    $event = [...$event, 'userId' => $user, 'displayName' => $user === null ? null : $this->chat->displayName($user)];
                    break;
                default:
                    $event['type'] = 'conversation';
            }
            $json = json_encode($event, self::JSON);
            $out = [];
            foreach ($members as $m) {
                if ($type !== 'typing' || $m !== $user) {
                    $out[] = new Outbound('/user/queue/chat', $json, $m);
                }
            }

            return $out;
        });
    }

    public function connected(GatewaySession $session): void
    {
        $this->presence->connected($session->id, $session->userId);
    }

    public function disconnected(GatewaySession $session): void
    {
        $this->presence->disconnected($session->id);
    }

    public function heartbeat(array $sessions): void
    {
        $byTenant = [];
        foreach ($sessions as $s) {
            $byTenant[$s->tenantId][] = $s->id;
        }
        foreach ($byTenant as $tenant => $ids) {
            try {
                $this->system->asSystem((string) $tenant, 'chat presence', fn () => $this->presence->refresh($ids));
            } catch (Throwable $e) {
                Log::warning("Presence heartbeat failed for tenant {$tenant}: ".$e->getMessage());
            }
        }
    }

    /** @return array<string, mixed> */
    private static function body(string $body): array
    {
        try {
            return Binding::object(json_decode($body, true, 32, JSON_THROW_ON_ERROR));
        } catch (\JsonException) {
            throw new DomainProblem('malformed-body', 'The frame is not JSON');
        }
    }

    /** @param array<string, mixed> $b */
    private static function conversation(array $b): string
    {
        return Binding::optionalUuid($b['conversationId'] ?? null) ?? throw new DomainProblem('conversation-required', 'Name the conversation');
    }

    private static function ack(string $clientMsgId, string $conversation, string $id, int $seq): Outbound
    {
        return new Outbound('/user/queue/acks', json_encode(['clientMsgId' => $clientMsgId, 'conversationId' => $conversation, 'id' => $id, 'seq' => $seq, 'code' => null, 'message' => null], self::JSON));
    }
}
