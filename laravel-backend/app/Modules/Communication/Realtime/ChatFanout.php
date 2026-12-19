<?php

declare(strict_types=1);

namespace App\Modules\Communication\Realtime;

use App\Platform\Realtime\RealtimePublisher;

/**
 * Chat events for the gateways (Kotlin `ChatFanout`), published after commit on {@see self::CHANNEL}. Payloads carry ids
 * only (`t` tenant, `c` conversation, `m` message, `u` user, `s` sequence); each gateway loads what its members see.
 */
final readonly class ChatFanout
{
    public const string CHANNEL = 'taallam_chat';

    public function __construct(private RealtimePublisher $publisher) {}

    public function message(string $tenantId, string $conversationId, string $messageId): void
    {
        $this->send($tenantId, 'message', $conversationId, ['m' => $messageId]);
    }

    public function update(string $tenantId, string $conversationId, string $messageId): void
    {
        $this->send($tenantId, 'update', $conversationId, ['m' => $messageId]);
    }

    public function read(string $tenantId, string $conversationId, string $userId, int $seq): void
    {
        $this->send($tenantId, 'read', $conversationId, ['u' => $userId, 's' => $seq]);
    }

    public function typing(string $tenantId, string $conversationId, string $userId): void
    {
        $this->send($tenantId, 'typing', $conversationId, ['u' => $userId]);
    }

    public function conversation(string $tenantId, string $conversationId): void
    {
        $this->send($tenantId, 'conversation', $conversationId, []);
    }

    /** @param array<string, mixed> $extra */
    private function send(string $tenantId, string $type, string $conversationId, array $extra): void
    {
        $this->publisher->publishAfterCommit(self::CHANNEL, ['t' => $tenantId, 'type' => $type, 'c' => $conversationId, ...$extra]);
    }
}
