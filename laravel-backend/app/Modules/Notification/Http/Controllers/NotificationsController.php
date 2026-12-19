<?php

declare(strict_types=1);

namespace App\Modules\Notification\Http\Controllers;

use App\Modules\Notification\Api\NotificationChannel;
use App\Modules\Notification\Inbox\NotificationService;
use App\Modules\Notification\Templates\Template;
use App\Modules\Notification\Templates\TemplateStore;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Inbox, preferences, devices and templates (Kotlin `NotificationController`).
 *
 * @phpstan-import-type Preferences from NotificationService
 */
final readonly class NotificationsController
{
    public function __construct(private NotificationService $service, private TemplateStore $templates) {}

    /** @return array{items: list<array<string, mixed>>, nextCursor: string|null, unreadCount: int} */
    public function index(Request $request): array
    {
        return $this->service->list(
            Binding::optionalString($request->query('cursor')),
            Binding::optionalInt($request->query('limit')) ?? 50,
            self::queryBool($request->query('unreadOnly')),
        );
    }

    public function read(Request $request): Response
    {
        $b = Binding::object($request->json()->all());
        $ids = ($b['ids'] ?? null) === null ? null : array_map(Binding::uuid(...), Binding::list($b['ids']));
        $this->service->markRead($ids, Binding::optionalBool($b['all'] ?? null) ?? false);

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    public function preferences(): array
    {
        return self::preferencesOut($this->service->preferences());
    }

    /** @return array<string, mixed> */
    public function savePreferences(Request $request): array
    {
        $b = Binding::object($request->json()->all());
        $quiet = null;
        if (($b['quietHours'] ?? null) !== null) {
            $q = Binding::object($b['quietHours']);
            $quiet = ['from' => Binding::optionalString($q['from'] ?? null), 'to' => Binding::optionalString($q['to'] ?? null)];
        }
        $categories = [];
        foreach (($b['categories'] ?? null) === null ? [] : Binding::object($b['categories']) as $category => $channels) {
            $names = array_map(static fn (NotificationChannel $c): string => $c->value, NotificationChannel::cases());
            $categories[(string) $category] = array_map(static fn (mixed $c): string => Binding::enum($c, $names), Binding::list($channels));
        }

        return self::preferencesOut($this->service->savePreferences($quiet, $categories));
    }

    public function registerDevice(Request $request): Response
    {
        $b = Binding::object($request->json()->all());
        $this->service->registerDevice(
            Binding::string($b['deviceId'] ?? null), Binding::string($b['platform'] ?? null), Binding::string($b['pushToken'] ?? null),
            Binding::optionalString($b['appVersion'] ?? null), Binding::optionalString($b['locale'] ?? null),
        );

        return response()->noContent();
    }

    /** @return list<array<string, mixed>> */
    public function templates(): array
    {
        return array_map(static fn (Template $t): array => $t->toArray(), $this->templates->list());
    }

    /** @return array<string, mixed> */
    public function upsertTemplate(Request $request): array
    {
        $b = Binding::object($request->json()->all());
        Binding::optionalUuid($b['id'] ?? null);
        $channel = NotificationChannel::from(Binding::enum($b['channel'] ?? null, array_map(static fn (NotificationChannel $c): string => $c->value, NotificationChannel::cases())));

        return $this->templates->upsert(
            Binding::string($b['eventKey'] ?? null), $channel, Binding::string($b['locale'] ?? null), Binding::optionalString($b['subject'] ?? null), Binding::string($b['body'] ?? null),
        )->toArray();
    }

    private static function queryBool(mixed $value): bool
    {
        return match (is_string($value) ? strtolower($value) : $value) {
            null, 'false' => false,
            'true' => true,
            default => throw new MalformedBodyProblem,
        };
    }

    /**
     * Empty maps stay JSON objects.
     *
     * @param  Preferences  $p
     * @return array<string, mixed>
     */
    private static function preferencesOut(array $p): array
    {
        return ['quietHours' => $p['quietHours'], 'categories' => (object) $p['categories']];
    }
}
