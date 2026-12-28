<?php

declare(strict_types=1);

namespace App\Modules\Notification\Templates;

use App\Modules\Notification\Api\NotificationChannel;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Str;
use LogicException;

/** Built-in templates (resources/notification/default-templates.json) overlaid with the tenant's overrides (Kotlin `TemplateStore`). */
final class TemplateStore
{
    /** @var list<Template>|null */
    private static ?array $defaults = null;

    public function __construct(private readonly TenantContext $context) {}

    /** @return list<Template> */
    public static function defaults(): array
    {
        if (self::$defaults === null) {
            /** @var list<array{eventKey: string, channel: string, locale: string, subject?: string|null, body: string}> $raw */
            $raw = json_decode((string) file_get_contents(resource_path('notification/default-templates.json')), true, flags: JSON_THROW_ON_ERROR);
            self::$defaults = array_map(static fn (array $t): Template => new Template(null, $t['eventKey'], NotificationChannel::from($t['channel']), $t['locale'], $t['subject'] ?? null, $t['body']), $raw);
        }

        return self::$defaults;
    }

    /** @return list<Template> */
    public function list(): array
    {
        $overrides = [];
        foreach ($this->overrides() as $o) {
            $overrides[self::key($o)] = $o;
        }
        $defaultKeys = [];
        $merged = [];
        foreach (self::defaults() as $d) {
            $defaultKeys[self::key($d)] = true;
            $merged[] = $overrides[self::key($d)] ?? $d;
        }
        foreach ($overrides as $k => $o) {
            if (! isset($defaultKeys[$k])) {
                $merged[] = $o;
            }
        }
        usort($merged, static fn (Template $a, Template $b): int => [$a->eventKey, self::ordinal($a->channel), $a->locale] <=> [$b->eventKey, self::ordinal($b->channel), $b->locale]);

        return $merged;
    }

    /**
     * The template for `$channel` in `$locale`, falling back to Arabic (the default language), and for PUSH to the IN_APP
     * text. Null when the event has no template for the channel (the channel is then skipped).
     */
    public function find(string $eventKey, NotificationChannel $channel, string $locale): ?Template
    {
        $all = array_values(array_filter($this->list(), static fn (Template $t): bool => $t->eventKey === $eventKey));
        $pick = static fn (NotificationChannel $c): ?Template => array_find($all, static fn (Template $t): bool => $t->channel === $c && $t->locale === $locale)
            ?? array_find($all, static fn (Template $t): bool => $t->channel === $c && $t->locale === 'ar');

        return $pick($channel) ?? ($channel === NotificationChannel::Push ? $pick(NotificationChannel::InApp) : null);
    }

    public function upsert(string $eventKey, NotificationChannel $channel, string $locale, ?string $subject, string $body): Template
    {
        if (! in_array($locale, ['ar', 'en'], true)) {
            throw new DomainProblem('invalid-locale', 'Locale must be ar or en');
        }
        if (trim($body) === '') {
            throw new DomainProblem('invalid-template', 'The body is required');
        }
        TemplateRenderer::validate($body);
        if ($subject !== null) {
            TemplateRenderer::validate($subject);
        }
        $eventKey = trim($eventKey);
        $now = Instant::toDb(Instant::now());
        $user = $this->context->userIdOrNull();
        $subject = $subject === null || trim($subject) === '' ? null : $subject;
        TenantDB::transaction(static function () use ($eventKey, $channel, $locale, $subject, $body, $now, $user): void {
            $q = TenantDB::table('notification_template')->where('event_key', $eventKey)->where('channel', $channel->value)->where('locale', $locale);
            if ($q->clone()->exists()) {
                $q->update(['subject' => $subject, 'body' => $body, 'updated_at' => $now, 'updated_by' => $user, 'version' => new Expression('version + 1')]);
            } else {
                TenantDB::insert('notification_template', [
                    'id' => (string) Str::uuid7(), 'event_key' => $eventKey, 'channel' => $channel->value, 'locale' => $locale, 'subject' => $subject, 'body' => $body,
                    'created_at' => $now, 'created_by' => $user, 'updated_at' => $now, 'updated_by' => $user,
                ]);
            }
        });

        return array_find($this->overrides(), static fn (Template $t): bool => $t->eventKey === $eventKey && $t->channel === $channel && $t->locale === $locale)
            ?? throw new LogicException('The template was not stored');
    }

    /** @return list<Template> */
    private function overrides(): array
    {
        $out = [];
        foreach (TenantDB::table('notification_template')->get(['id', 'event_key', 'channel', 'locale', 'subject', 'body']) as $r) {
            $out[] = new Template((string) $r->id, (string) $r->event_key, NotificationChannel::from((string) $r->channel), (string) $r->locale,
                $r->subject === null ? null : (string) $r->subject, (string) $r->body, true);
        }

        return $out;
    }

    private static function key(Template $t): string
    {
        return $t->eventKey.'|'.$t->channel->value.'|'.$t->locale;
    }

    /** Kotlin sorts the channel enum by declaration order. */
    private static function ordinal(NotificationChannel $c): int
    {
        return (int) array_search($c, NotificationChannel::cases(), true);
    }
}
