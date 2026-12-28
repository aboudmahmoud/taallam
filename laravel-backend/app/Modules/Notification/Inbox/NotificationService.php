<?php

declare(strict_types=1);

namespace App\Modules\Notification\Inbox;

use App\Modules\Identity\IdentityApi;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationChannel;
use App\Modules\Notification\Api\NotificationPriority;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\Delivery\SendDueNotifications;
use App\Modules\Notification\Templates\TemplateRenderer;
use App\Modules\Notification\Templates\TemplateStore;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Str;
use LogicException;

/**
 * Inbox, preferences, devices and the fan-out of notifications to channels (Kotlin `NotificationService`, M25).
 *
 * @phpstan-type Preferences array{quietHours: array{from: string|null, to: string|null}|null, categories: array<string, list<string>>}
 */
final readonly class NotificationService
{
    public const array PLATFORMS = ['ANDROID', 'IOS', 'WEB', 'DESKTOP'];

    public function __construct(
        private TemplateStore $templates,
        private IdentityApi $identity,
        private TenancyApi $tenancy,
        private TenantContext $context,
    ) {}

    public function notify(NotificationRequest $request): int
    {
        $tenant = $this->context->tenantId();
        $now = Instant::now();
        $zone = $this->zone($tenant);
        $created = 0;
        TenantDB::transaction(function () use ($request, $tenant, $now, $zone, &$created): void {
            foreach ($this->identity->contacts(array_values(array_unique($request->userIds))) as $contact) {
                $locale = $contact->locale === 'en' ? 'en' : 'ar';
                $inApp = $this->templates->find($request->eventKey, NotificationChannel::InApp, $locale)
                    ?? throw new LogicException("No in-app template for {$request->eventKey}");
                $id = (string) Str::uuid7();
                $inserted = TenantDB::insertOrIgnore('notification_notification', [
                    'id' => $id, 'user_id' => $contact->userId, 'event_key' => $request->eventKey, 'category' => $request->category->value,
                    'title' => mb_substr(TemplateRenderer::render($inApp->subject ?? $request->eventKey, $request->variables), 0, 500),
                    'body' => TemplateRenderer::render($inApp->body, $request->variables), 'deep_link' => $request->deepLink, 'priority' => $request->priority->value,
                    'payload' => json_encode((object) $request->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'dedup_key' => $request->dedupKey, 'created_at' => Instant::toDb($now),
                ]);
                if ($inserted === 0) {
                    continue;
                }
                $created++;
                $prefs = $this->preferencesOf($contact->userId);
                $channels = array_map(NotificationChannel::from(...), $prefs['categories'][$request->category->value] ?? self::defaultChannels($request->category));
                $channels = [...$channels, ...$request->extraChannels];
                $notBefore = $request->priority === NotificationPriority::Critical ? $now : QuietHours::after($prefs['quietHours']['from'] ?? null, $prefs['quietHours']['to'] ?? null, $now, $zone);
                /** @var list<string> $devices */
                $devices = TenantDB::table('notification_device')->where('user_id', $contact->userId)->orderBy('id')->pluck('id')->all();
                if (in_array(NotificationChannel::Push, $channels, true)) {
                    foreach ($devices as $device) {
                        self::queue($id, NotificationChannel::Push, $device, null, $notBefore, $now);
                    }
                }
                // SMS costs money: it reaches parents who have not installed the app (no push device) yet.
                if (in_array(NotificationChannel::Sms, $channels, true) && $devices === [] && $contact->phone !== null) {
                    $sms = $this->templates->find($request->eventKey, NotificationChannel::Sms, $locale);
                    if ($sms !== null) {
                        self::queue($id, NotificationChannel::Sms, null, TemplateRenderer::render($sms->body, $request->variables), $notBefore, $now);
                    }
                }
            }
            if ($created > 0) {
                dispatch(new SendDueNotifications($tenant))->afterCommit();
            }
        });

        return $created;
    }

    /**
     * In-app is always kept (it is the inbox); push for everything; SMS also for attendance, whose alerts are time-critical.
     *
     * @return list<string>
     */
    public static function defaultChannels(NotificationCategory $category): array
    {
        return $category === NotificationCategory::Attendance ? ['IN_APP', 'PUSH', 'SMS'] : ['IN_APP', 'PUSH'];
    }

    private static function queue(string $notificationId, NotificationChannel $channel, ?string $deviceId, ?string $content, DateTimeImmutable $notBefore, DateTimeImmutable $now): void
    {
        TenantDB::insert('notification_delivery', [
            'id' => (string) Str::uuid7(), 'notification_id' => $notificationId, 'channel' => $channel->value, 'device_id' => $deviceId, 'content' => $content,
            'status' => 'QUEUED', 'not_before' => Instant::toDb($notBefore), 'created_at' => Instant::toDb($now), 'updated_at' => Instant::toDb($now),
        ]);
    }

    // ---- inbox

    /** @return array{items: list<array<string, mixed>>, nextCursor: string|null, unreadCount: int} */
    public function list(?string $cursor, int $limit, bool $unreadOnly): array
    {
        $user = $this->context->require()->requireUser();
        $after = $cursor === null ? null : self::decodeCursor($cursor);
        $size = max(1, min(100, $limit));
        $q = TenantDB::table('notification_notification')->where('user_id', $user);
        if ($unreadOnly) {
            $q->whereNull('read_at');
        }
        if ($after !== null) {
            $q->whereRaw('(created_at, id) < (?, ?)', [Instant::toDb($after[0]), $after[1]]);
        }
        $rows = $q->latest()->orderByDesc('id')->limit($size + 1)
            ->get(['id', 'event_key', 'category', 'title', 'body', 'deep_link', 'priority', 'created_at', 'read_at'])->all();
        $unread = TenantDB::table('notification_notification')->where('user_id', $user)->whereNull('read_at')->count();
        $page = array_slice($rows, 0, $size);
        $items = array_map(static fn (object $r): array => [
            'id' => (string) $r->id, 'eventKey' => (string) $r->event_key, 'category' => (string) $r->category, 'title' => (string) $r->title, 'body' => (string) $r->body,
            'deepLink' => $r->deep_link === null ? null : (string) $r->deep_link, 'priority' => (string) $r->priority,
            'createdAt' => Instant::toJson(Instant::fromDb((string) $r->created_at)), 'readAt' => $r->read_at === null ? null : Instant::toJson(Instant::fromDb((string) $r->read_at)),
        ], $page);
        $last = end($page);
        $next = count($rows) > $size && $last !== false ? self::encodeCursor(Instant::fromDb((string) $last->created_at), (string) $last->id) : null;

        return ['items' => $items, 'nextCursor' => $next, 'unreadCount' => $unread];
    }

    /** @param list<string>|null $ids */
    public function markRead(?array $ids, bool $all): void
    {
        $user = $this->context->require()->requireUser();
        $now = Instant::toDb(Instant::now());
        $q = TenantDB::table('notification_notification')->where('user_id', $user)->whereNull('read_at');
        if ($all) {
            $q->update(['read_at' => $now]);
        } elseif ($ids !== null && $ids !== []) {
            $q->whereIn('id', array_slice(array_values(array_unique($ids)), 0, 500))->update(['read_at' => $now]);
        }
    }

    // ---- preferences and devices

    /** @return Preferences */
    public function preferences(): array
    {
        return $this->preferencesOf($this->context->require()->requireUser());
    }

    /**
     * @param  array{from: string|null, to: string|null}|null  $quiet
     * @param  array<string, list<string>>  $categories
     * @return Preferences
     */
    public function savePreferences(?array $quiet, array $categories): array
    {
        $from = ($quiet['from'] ?? null) === null ? null : self::parseTime((string) $quiet['from']);
        $to = ($quiet['to'] ?? null) === null ? null : self::parseTime((string) $quiet['to']);
        if (($from === null) !== ($to === null)) {
            throw new DomainProblem('invalid-quiet-hours', 'Give both the start and the end of quiet hours');
        }
        $known = array_map(static fn (NotificationCategory $c): string => $c->value, NotificationCategory::cases());
        $unknown = array_values(array_diff(array_keys($categories), $known));
        if ($unknown !== []) {
            throw new DomainProblem('invalid-category', 'Unknown categories: '.implode(', ', $unknown));
        }
        $user = $this->context->require()->requireUser();
        $values = [
            'quiet_from' => $from, 'quiet_to' => $to,
            'categories' => json_encode((object) array_map(static fn (array $v): array => array_values(array_unique($v)), $categories), JSON_THROW_ON_ERROR),
            'updated_at' => Instant::toDb(Instant::now()),
        ];
        TenantDB::transaction(static function () use ($user, $values): void {
            $q = TenantDB::table('notification_preference')->where('user_id', $user);
            if ($q->clone()->lockForUpdate()->exists()) {
                $q->update($values);
            } else {
                TenantDB::insert('notification_preference', ['user_id' => $user, ...$values]);
            }
        });

        return $this->preferencesOf($user);
    }

    /** A push token belongs to one account: when a shared phone signs in as someone else, the old registration goes. */
    public function registerDevice(string $deviceId, string $platform, string $pushToken, ?string $appVersion, ?string $locale): void
    {
        if (! in_array($platform, self::PLATFORMS, true)) {
            throw new DomainProblem('invalid-platform', "Unknown platform {$platform}");
        }
        if (trim($pushToken) === '' || strlen($pushToken) > 4096 || trim($deviceId) === '' || mb_strlen($deviceId) > 200) {
            throw new DomainProblem('invalid-device', 'deviceId and pushToken are required');
        }
        $user = $this->context->require()->requireUser();
        $now = Instant::toDb(Instant::now());
        TenantDB::transaction(static function () use ($user, $deviceId, $platform, $pushToken, $appVersion, $locale, $now): void {
            $token = trim($pushToken);
            $others = TenantDB::table('notification_device')->where('push_token', $token)->where('user_id', '<>', $user)->pluck('id')->all();
            if ($others !== []) {
                TenantDB::table('notification_delivery')->whereIn('device_id', $others)->where('status', 'QUEUED')->delete();
                TenantDB::table('notification_device')->whereIn('id', $others)->delete();
            }
            $values = ['platform' => $platform, 'push_token' => $token, 'app_version' => $appVersion, 'locale' => $locale, 'last_seen_at' => $now];
            $q = TenantDB::table('notification_device')->where('user_id', $user)->where('device_key', trim($deviceId));
            if ($q->clone()->lockForUpdate()->exists()) {
                $q->update($values);
            } else {
                TenantDB::insert('notification_device', ['id' => (string) Str::uuid7(), 'user_id' => $user, 'device_key' => trim($deviceId), ...$values]);
            }
        });
    }

    /** @return Preferences */
    private function preferencesOf(string $user): array
    {
        $r = TenantDB::table('notification_preference')->where('user_id', $user)->first(['quiet_from', 'quiet_to', 'categories']);
        if ($r === null) {
            return ['quietHours' => null, 'categories' => []];
        }
        /** @var array<string, list<string>> $categories */
        $categories = json_decode((string) $r->categories, true, flags: JSON_THROW_ON_ERROR);

        return [
            'quietHours' => $r->quiet_from === null ? null : ['from' => self::showTime((string) $r->quiet_from), 'to' => $r->quiet_to === null ? null : self::showTime((string) $r->quiet_to)],
            'categories' => $categories,
        ];
    }

    private function zone(string $tenant): string
    {
        $zone = $this->tenancy->tenantInfo($tenant)?->settings->timeZone;

        return $zone !== null && in_array($zone, DateTimeZone::listIdentifiers(), true) ? $zone : 'Africa/Cairo';
    }

    /** Kotlin `LocalTime.parse`: HH:MM or HH:MM:SS. */
    private static function parseTime(string $s): string
    {
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', $s, $m) !== 1) {
            throw new DomainProblem('invalid-quiet-hours', 'Times look like 21:00');
        }

        return "{$m[1]}:{$m[2]}:".($m[3] ?? '00');
    }

    /** Kotlin `LocalTime.toString`: seconds only when not zero. */
    private static function showTime(string $time): string
    {
        return str_ends_with($time, ':00') && strlen($time) === 8 ? substr($time, 0, 5) : $time;
    }

    private static function encodeCursor(DateTimeImmutable $at, string $id): string
    {
        $seconds = (int) $at->format('U');
        $micros = (int) $at->format('u');
        $millis = $seconds * 1000 + intdiv($micros, 1000);

        return rtrim(strtr(base64_encode("{$millis}:".($micros * 1000).":{$id}"), '+/', '-_'), '=');
    }

    /** @return array{0: DateTimeImmutable, 1: string} */
    private static function decodeCursor(string $c): array
    {
        $raw = base64_decode(strtr($c, '-_', '+/'), true);
        $parts = $raw === false ? [] : explode(':', $raw);
        if (count($parts) !== 3 || preg_match('/^-?\d+$/', $parts[0]) !== 1 || preg_match('/^\d{1,9}$/', $parts[1]) !== 1
            || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $parts[2]) !== 1) {
            throw new DomainProblem('invalid-cursor', 'The cursor is not valid');
        }
        $seconds = intdiv((int) $parts[0], 1000);
        $micros = intdiv((int) $parts[1], 1000);
        $at = DateTimeImmutable::createFromFormat('U u', sprintf('%d %06d', $seconds, $micros), new DateTimeZone('UTC'));
        if ($at === false) {
            throw new DomainProblem('invalid-cursor', 'The cursor is not valid');
        }

        return [$at, strtolower($parts[2])];
    }
}
