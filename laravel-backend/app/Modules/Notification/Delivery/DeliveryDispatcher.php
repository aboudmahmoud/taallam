<?php

declare(strict_types=1);

namespace App\Modules\Notification\Delivery;

use App\Modules\Identity\IdentityApi;
use App\Modules\Notification\Api\PushGateway;
use App\Modules\Notification\Api\PushMessage;
use App\Modules\Notification\Api\SendResult;
use App\Modules\Notification\Api\SmsGateway;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Database\Dialect;
use App\Platform\Tenancy\SystemAccess;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use DateTimeImmutable;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\Log;
use ReflectionClass;
use Throwable;

/**
 * Sends queued push/SMS deliveries (Kotlin `DeliveryDispatcher`). Rows are claimed (SENDING) in a short transaction,
 * sent outside it, then finalized, so a slow provider never holds database locks. A claim older than five minutes
 * (crashed worker) is taken over.
 */
final readonly class DeliveryDispatcher
{
    public const int MAX_ATTEMPTS = 5;

    private const int BATCH = 100;

    public function __construct(
        private SystemAccess $system,
        private PushGateway $push,
        private SmsGateway $sms,
        private IdentityApi $identity,
        private TenancyApi $tenancy,
    ) {}

    /** Retries and deferred (quiet-hours) deliveries of every tenant. */
    public function sweep(DateTimeImmutable $now): int
    {
        $total = 0;
        foreach ($this->tenancy->activeTenantIds() as $tenant) {
            try {
                $total += $this->sendDue($tenant, $now);
            } catch (Throwable $e) {
                Log::error("Notification sweep failed for tenant {$tenant}: ".$e->getMessage());
            }
        }

        return $total;
    }

    /** Sends every delivery of `$tenantId` due at `$now`; returns how many were attempted. */
    public function sendDue(string $tenantId, DateTimeImmutable $now): int
    {
        return $this->system->asSystem($tenantId, 'notification dispatch', function () use ($now): int {
            $total = 0;
            while (true) {
                $batch = $this->claim($now);
                if ($batch === []) {
                    return $total;
                }
                foreach ($batch as $d) {
                    $this->finish($d, $this->send($d), $now);
                }
                $total += count($batch);
            }
        });
    }

    /** @return list<Claimed> */
    private function claim(DateTimeImmutable $now): array
    {
        return TenantDB::transaction(static function () use ($now): array {
            $stale = Instant::toDb($now->modify('-5 minutes'));
            $rows = TenantDB::table('notification_delivery', 'd')
                ->join('notification_notification as n', static fn ($j) => $j->on('n.id', '=', 'd.notification_id')->on('n.tenant_id', '=', 'd.tenant_id'))
                ->where(static fn ($q) => $q->where(static fn ($q) => $q->where('d.status', 'QUEUED')->where('d.not_before', '<=', Instant::toDb($now)))
                    ->orWhere(static fn ($q) => $q->where('d.status', 'SENDING')->where('d.updated_at', '<', $stale)))
                ->orderBy('d.not_before')->limit(self::BATCH)->lock(Dialect::forUpdateOfSkipLocked('d'))
                ->get(['d.id', 'd.channel', 'd.device_id', 'd.content', 'd.attempts', 'n.user_id', 'n.id as notification_id', 'n.title', 'n.body', 'n.event_key', 'n.deep_link', 'n.priority'])
                ->all();
            if ($rows !== []) {
                TenantDB::table('notification_delivery')->whereIn('id', array_map(static fn (object $r): string => (string) $r->id, $rows))
                    ->update(['status' => 'SENDING', 'attempts' => new Expression('attempts + 1'), 'updated_at' => Instant::toDb($now)]);
            }

            return array_values(array_map(static fn (object $r): Claimed => new Claimed(
                (string) $r->id, (string) $r->channel, $r->device_id === null ? null : (string) $r->device_id, $r->content === null ? null : (string) $r->content,
                (int) $r->attempts, (string) $r->user_id, (string) $r->notification_id, (string) $r->title, (string) $r->body, (string) $r->event_key,
                $r->deep_link === null ? null : (string) $r->deep_link, $r->priority === 'CRITICAL',
            ), $rows));
        });
    }

    private function send(Claimed $d): ?SendResult
    {
        try {
            if ($d->channel === 'PUSH') {
                $token = $d->deviceId === null ? null : TenantDB::table('notification_device')->where('id', $d->deviceId)->value('push_token');
                if (! is_string($token)) {
                    return null;
                }
                $data = ['eventKey' => $d->eventKey, 'notificationId' => $d->notificationId];
                if ($d->deepLink !== null) {
                    $data['deepLink'] = $d->deepLink;
                }

                return $this->push->send(new PushMessage($token, $d->title, $d->body, $data, $d->critical));
            }
            if ($d->channel === 'SMS') {
                $phone = ($this->identity->contacts([$d->userId])[$d->userId] ?? null)?->phone;

                return $phone === null ? null : $this->sms->send($phone, $d->content ?? $d->body);
            }

            return SendResult::invalidDestination("Channel {$d->channel} is not sent by this dispatcher");
        } catch (Throwable $e) {
            Log::warning("Sending {$d->channel} delivery {$d->id} failed: ".$e::class);

            return SendResult::failed((new ReflectionClass($e))->getShortName());
        }
    }

    private function finish(Claimed $d, ?SendResult $result, DateTimeImmutable $now): void
    {
        $ts = Instant::toDb(Instant::now());
        $row = TenantDB::table('notification_delivery')->where('id', $d->id);
        if (! $result instanceof SendResult) {
            // The device was removed or the user has no phone any more: nothing to send to.
            $row->update(['status' => 'SUPPRESSED', 'error' => 'no destination', 'updated_at' => $ts]);

            return;
        }
        match ($result->kind) {
            SendResult::SENT => $row->update(['status' => 'SENT', 'provider' => $result->provider, 'provider_msg_id' => $result->providerMessageId, 'error' => null, 'updated_at' => $ts]),
            SendResult::INVALID_DESTINATION => (static function () use ($row, $result, $ts, $d): void {
                $row->update(['status' => 'FAILED', 'error' => mb_substr((string) $result->reason, 0, 500), 'updated_at' => $ts]);
                if ($d->channel === 'PUSH' && $d->deviceId !== null) {
                    TenantDB::table('notification_device')->where('id', $d->deviceId)->delete();
                }
            })(),
            default => (static function () use ($row, $result, $ts, $d, $now): void {
                $attempts = $d->attempts + 1;
                if ($attempts >= self::MAX_ATTEMPTS) {
                    $row->update(['status' => 'FAILED', 'error' => mb_substr((string) $result->reason, 0, 500), 'updated_at' => $ts]);

                    return;
                }
                $retryAt = $now->modify('+'.(30 << ($attempts - 1)).' seconds'); // 30 s, 1 min, 2 min, 4 min
                $row->update(['status' => 'QUEUED', 'not_before' => Instant::toDb($retryAt), 'error' => mb_substr((string) $result->reason, 0, 500), 'updated_at' => $ts]);
            })(),
        };
    }
}
