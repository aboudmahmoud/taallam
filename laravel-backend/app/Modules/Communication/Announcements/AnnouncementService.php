<?php

declare(strict_types=1);

namespace App\Modules\Communication\Announcements;

use App\Modules\Academic\AcademicApi;
use App\Modules\Communication\Chat\ChatService;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\Identity\IdentityApi;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationChannel;
use App\Modules\Notification\Api\NotificationPriority;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\NotificationApi;
use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\ForbiddenProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Jobs\JobService;
use App\Platform\Jobs\JobView;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Announcements (R25, Kotlin `AnnouncementService`): one message from the office to the people it chooses, by role,
 * branch, grade or class. It arrives as a notification in each reader's language and follows their channel choices;
 * asking for SMS also texts those without the app. A sender limited to some branches reaches only the people of those
 * branches.
 *
 * @phpstan-type Audience array{roles: list<string>, branchIds: list<string>, gradeNodeIds: list<string>, classIds: list<string>, userIds: list<string>}
 * @phpstan-type Text array{ar: string, en: string|null}
 * @phpstan-type Input array{title: Text, body: Text, audience: Audience, channels: list<string>, critical: bool, scheduledAt: CarbonImmutable|null, postToConversationId: string|null}
 */
final readonly class AnnouncementService
{
    public const array ROLES = ['owner', 'branch-manager', 'supervisor', 'teacher', 'student', 'parent', 'accountant', 'registrar', 'external-learner'];

    private const array CHANNELS = ['IN_APP', 'PUSH', 'SMS'];

    public function __construct(
        private TenantContext $context,
        private PeopleApi $people,
        private AcademicApi $academic,
        private CurriculumApi $curriculum,
        private IdentityApi $identity,
        private TenancyApi $tenancy,
        private NotificationApi $notifications,
        private ChatService $chat,
        private JobService $jobs,
        private AuditTrail $audit,
    ) {}

    /** @param Input $a */
    public function send(array $a): JobView
    {
        $id = TenantDB::transaction(fn (): string => $this->save($a, CarbonImmutable::now('UTC')));

        return $this->jobs->start('announcement', new AnnouncementWork($id, $a['scheduledAt']?->toIso8601ZuluString('microsecond')));
    }

    /** Sends a stored announcement once; the row lock keeps two workers from sending it twice. Returns the recipients. */
    public function deliver(string $id): int
    {
        return TenantDB::transaction(function () use ($id): int {
            $row = TenantDB::table('communication_announcement')->where('id', $id)->whereNull('sent_at')->lockForUpdate()->first();
            if ($row === null) {
                return 0;
            }
            $a = self::view($row);
            $byLocale = [];
            foreach ($this->identity->contacts($this->recipients($a['audience'])) as $c) {
                $byLocale[$c->locale === 'en' ? 'en' : 'ar'][] = $c->userId;
            }
            $sent = 0;
            foreach ($byLocale as $locale => $readers) {
                $pick = static fn (array $t): string => $locale === 'en' ? ($t['en'] ?? $t['ar']) : $t['ar'];
                $sent += $this->notifications->notify(new NotificationRequest(
                    $readers, 'announcement.sent', NotificationCategory::Announcement, ['title' => $pick($a['title']), 'body' => $pick($a['body'])], "announcement:{$id}",
                    'taallam://notifications', $a['critical'] ? NotificationPriority::Critical : NotificationPriority::Normal,
                    extraChannels: array_values(array_map(NotificationChannel::from(...), $a['channels'])),
                ));
            }
            TenantDB::table('communication_announcement')->where('id', $id)->update(['sent_at' => Instant::toDb(Instant::now()), 'recipients' => $sent]);

            return $sent;
        });
    }

    /**
     * What was sent and what is waiting, newest first; a branch's sender sees their own.
     *
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        return TenantDB::transaction(function (): array {
            $q = TenantDB::table('communication_announcement')->orderByRaw('coalesce(scheduled_at, created_at) desc')->orderByDesc('id')->limit(200);
            if ($this->branches() !== null) {
                $q->where('created_by', $this->me());
            }
            $rows = array_values($q->get()->all());
            $names = $this->identity->chatIdentities(array_values(array_unique(array_map(static fn (\stdClass $r): string => (string) $r->created_by, $rows))));

            return array_map(static fn (\stdClass $r): array => [...self::view($r), 'createdByName' => ($names[(string) $r->created_by] ?? null)?->displayName], $rows);
        });
    }

    /** @return list<string> ids of the announcements due now (call as the tenant's system) */
    public function due(): array
    {
        return array_values(TenantDB::table('communication_announcement')->whereNull('sent_at')->where('scheduled_at', '<=', Instant::toDb(Instant::now()))
            ->oldest('scheduled_at')->pluck('id')->map(static fn (mixed $v): string => (string) $v)->all());
    }

    /** @param Input $a */
    private function save(array $a, CarbonImmutable $now): string
    {
        $title = self::text($a['title'], 200);
        $body = self::text($a['body'], 4000);
        $missing = array_values(array_diff($a['channels'], self::CHANNELS));
        if ($missing !== []) {
            throw new DomainProblem('channel-not-available', 'Not available yet: '.implode(', ', $missing));
        }
        $unknown = array_values(array_diff($a['audience']['roles'], self::ROLES));
        if ($unknown !== []) {
            throw new DomainProblem('invalid-role', 'Unknown roles: '.implode(', ', $unknown));
        }
        if ($a['scheduledAt'] !== null && ($a['scheduledAt'] <= $now || $a['scheduledAt'] > $now->addSeconds(366 * 86_400))) {
            throw new DomainProblem('invalid-schedule', 'Choose a time within the next year');
        }
        $audience = $this->scoped($a['audience']);
        if ($a['scheduledAt'] === null && $this->recipients($audience) === []) {
            throw new DomainProblem('no-recipients', 'Nobody matches this audience');
        }
        $id = (string) Str::uuid7();
        if ($a['postToConversationId'] !== null) {
            $this->chat->send($a['postToConversationId'], [
                'clientMsgId' => "announcement-{$id}", 'kind' => 'TEXT', 'body' => $title['ar']."\n".$body['ar'], 'fileIds' => [], 'replyToId' => null, 'mentionIds' => [],
            ]);
        }
        TenantDB::insert('communication_announcement', [
            'id' => $id, 'title' => self::encode(Binding::store($title)), 'body' => self::encode(Binding::store($body)), 'audience' => self::encode($audience),
            'channels' => self::encode($a['channels']), 'critical' => $a['critical'], 'scheduled_at' => $a['scheduledAt'] === null ? null : Instant::toDb($a['scheduledAt']),
            'created_by' => $this->me(), 'created_at' => Instant::toDb($now),
        ]);
        $this->audit->record('notifications.announcement.create', 'Announcement', $id, null,
            ['title' => $title['ar'], 'audience' => $audience, 'scheduledAt' => $a['scheduledAt'] === null ? null : Instant::toJson($a['scheduledAt'])]);

        return $id;
    }

    /**
     * The branches the sender covers; null = all.
     *
     * @return list<string>|null
     */
    private function branches(): ?array
    {
        $s = $this->context->require()->scope;

        return match ($s->kind) {
            AccessScope::TENANT, AccessScope::PLATFORM => null,
            AccessScope::BRANCHES, AccessScope::DEPARTMENT => $s->branchIds,
            default => throw new ForbiddenProblem('not-allowed', 'Only the office sends announcements'),
        };
    }

    /**
     * The audience as it is kept: whatever is outside the sender's branches does not exist for them.
     *
     * @param  Audience  $a
     * @return Audience
     */
    private function scoped(array $a): array
    {
        $mine = $this->branches();
        $allowed = $mine ?? $this->tenancy->branchIds();
        foreach ($a['branchIds'] as $b) {
            if (! in_array($b, $allowed, true)) {
                throw new NotFoundProblem('Branch', $b);
            }
        }
        $classes = $this->academic->classes($a['classIds']);
        foreach ($a['classIds'] as $c) {
            if (! isset($classes[$c]) || ! in_array($classes[$c]->branchId, $allowed, true)) {
                throw new NotFoundProblem('Class', $c);
            }
        }
        foreach ($a['gradeNodeIds'] as $g) {
            $grade = $this->academic->gradeNode($g);
            if ($grade === null || ! in_array($grade->branchId, $allowed, true)) {
                throw new NotFoundProblem('Grade', $g);
            }
        }
        if ($a['userIds'] !== []) {
            $reachable = $mine === null ? array_map(strval(...), array_keys($this->identity->contacts($a['userIds'])))
                : $this->recipients(['roles' => [], 'branchIds' => $mine, 'gradeNodeIds' => [], 'classIds' => [], 'userIds' => []]);
            foreach ($a['userIds'] as $u) {
                if (! in_array($u, $reachable, true)) {
                    throw new NotFoundProblem('User', $u);
                }
            }
        }

        return $mine !== null && $a['branchIds'] === [] && $a['classIds'] === [] && $a['gradeNodeIds'] === [] && $a['userIds'] === [] ? [...$a, 'branchIds' => $mine] : $a;
    }

    /**
     * @param  Audience  $a
     * @return list<string>
     */
    private function recipients(array $a): array
    {
        $narrowed = $a['classIds'] !== [] || $a['gradeNodeIds'] !== [];
        if ($a['userIds'] !== [] && $a['roles'] === [] && $a['branchIds'] === [] && ! $narrowed) {
            return $a['userIds'];
        }
        $roles = $a['roles'] !== [] ? $a['roles'] : ($narrowed ? ['student', 'parent'] : self::ROLES);
        $found = array_fill_keys($a['userIds'], true);
        if (! $narrowed && $a['branchIds'] === []) {
            return self::keys($found + array_fill_keys($this->identity->usersHoldingRoles($roles), true));
        }
        $day = CarbonImmutable::parse(CarbonImmutable::now($this->zone())->toDateString(), 'UTC');
        $years = [];
        foreach ($this->tenancy->branchIds() as $branch) {
            $year = $this->academic->activeYear($branch);
            if ($year !== null) {
                $years[$year->id] = true;
            }
        }
        $all = [];
        foreach (array_keys($years) as $year) {
            foreach ($this->academic->classesOfYear((string) $year) as $c) {
                $all[] = $c;
            }
        }
        $classes = [];
        if ($narrowed) {
            $classes = array_fill_keys($a['classIds'], true);
            foreach ($all as $c) {
                if (in_array($c->gradeNodeId, $a['gradeNodeIds'], true)) {
                    $classes[$c->id] = true;
                }
            }
        } else {
            foreach ($all as $c) {
                if (in_array($c->branchId, $a['branchIds'], true)) {
                    $classes[$c->id] = true;
                }
            }
        }
        $classes = self::keys($classes);
        $students = [];
        foreach ($this->people->rosters($classes, $day) as $ids) {
            foreach ($ids as $s) {
                $students[$s] = true;
            }
        }
        $students = self::keys($students);
        if (in_array('student', $roles, true)) {
            foreach ($this->identity->usersOfPersons($students) as $users) {
                $found += array_fill_keys($users, true);
            }
        }
        if (in_array('parent', $roles, true)) {
            foreach ($this->people->guardianUsers($students) as $users) {
                $found += array_fill_keys($users, true);
            }
        }
        if (in_array('teacher', $roles, true)) {
            $teachers = [];
            foreach ($this->curriculum->activeAssignments($day) as $as) {
                if ($as->classSectionId !== null && in_array($as->classSectionId, $classes, true)) {
                    $teachers[$as->teacherId] = true;
                }
            }
            foreach ($this->people->staff(self::keys($teachers)) as $st) {
                if ($st->userId !== null) {
                    $found[$st->userId] = true;
                }
            }
        }
        $offices = array_values(array_diff($roles, ['student', 'parent', 'teacher']));
        if ($offices !== []) {
            $where = $a['branchIds'];
            if ($where === []) {
                $where = array_values(array_unique(array_map(static fn (object $c): string => $c->branchId, array_values($this->academic->classes($classes)))));
            }
            foreach ($where as $b) {
                $found += array_fill_keys($this->identity->usersWithRoles($offices, $b), true);
            }
        }

        return self::keys($found);
    }

    private function zone(): string
    {
        $tz = $this->tenancy->tenantInfo($this->context->tenantId())?->settings->timeZone;

        return is_string($tz) && in_array($tz, timezone_identifiers_list(), true) ? $tz : 'Africa/Cairo';
    }

    private function me(): string
    {
        return $this->context->require()->requireUser();
    }

    /**
     * @param  Text  $t
     * @return Text
     */
    private static function text(array $t, int $max): array
    {
        if (trim($t['ar']) === '') {
            throw new DomainProblem('text-required', 'Write the title and the text');
        }
        if (mb_strlen($t['ar'], 'UTF-8') > $max || mb_strlen($t['en'] ?? '', 'UTF-8') > $max) {
            throw new DomainProblem('text-too-long', 'The title has at most 200 characters and the text 4000');
        }
        $en = $t['en'] === null ? null : trim($t['en']);

        return ['ar' => trim($t['ar']), 'en' => $en === '' ? null : $en];
    }

    /** @return array<string, mixed> */
    private static function view(\stdClass $r): array
    {
        $title = Binding::show(self::decode((string) $r->title));
        $body = Binding::show(self::decode((string) $r->body));
        $audience = self::decode((string) $r->audience);
        $list = static fn (string $k): array => array_values(array_map(strval(...), (array) ($audience[$k] ?? [])));

        return [
            'title' => $title, 'body' => $body,
            'audience' => ['roles' => $list('roles'), 'branchIds' => $list('branchIds'), 'gradeNodeIds' => $list('gradeNodeIds'), 'classIds' => $list('classIds'), 'userIds' => $list('userIds')],
            'channels' => array_values(array_map(strval(...), self::decode((string) $r->channels))), 'critical' => (bool) $r->critical,
            'scheduledAt' => $r->scheduled_at === null ? null : Instant::toJson(Instant::fromDb((string) $r->scheduled_at)), 'postToConversationId' => null,
            'id' => (string) $r->id, 'sentAt' => $r->sent_at === null ? null : Instant::toJson(Instant::fromDb((string) $r->sent_at)),
            'recipients' => $r->recipients === null ? null : (int) $r->recipients, 'createdAt' => Instant::toJson(Instant::fromDb((string) $r->created_at)),
            'createdByName' => null,
        ];
    }

    /**
     * @param  array<array-key, bool>  $set
     * @return list<string>
     */
    private static function keys(array $set): array
    {
        return array_map(strval(...), array_keys($set));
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
