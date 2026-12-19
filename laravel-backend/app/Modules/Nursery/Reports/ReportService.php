<?php

declare(strict_types=1);

namespace App\Modules\Nursery\Reports;

use App\Modules\Files\Api\FilePurpose;
use App\Modules\Files\FilesApi;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationPriority;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\NotificationApi;
use App\Modules\Nursery\Support\NurseryAccess;
use App\Modules\People\PeopleApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use stdClass;

/**
 * R31.1 daily reports and R31.2 incidents (Kotlin `ReportService`). Families see a report once it is sent; staff keep
 * working on it until then.
 *
 * @phpstan-type Entry array{id: string|null, kind: string, at: string, data: array<string, mixed>, photoFileId: string|null}
 * @phpstan-type ReportInput array{studentId: string, day: CarbonImmutable, mood: string|null, notes: string|null, entries: list<Entry>}
 * @phpstan-type IncidentInput array{studentId: string, kind: string, description: string, actionTaken: string|null, at: CarbonImmutable, notifyParentNow: bool}
 */
final readonly class ReportService
{
    public const array MOODS = ['HAPPY', 'CALM', 'TIRED', 'UPSET', 'SICK'];

    public const array KINDS = ['MEAL', 'NAP', 'TOILET', 'ACTIVITY', 'PHOTO', 'HEALTH', 'INCIDENT'];

    public const array INCIDENTS = ['INJURY', 'ILLNESS', 'BEHAVIOR', 'MEDICATION', 'OTHER'];

    public function __construct(
        private NurseryAccess $access,
        private FilesApi $files,
        private PeopleApi $people,
        private NotificationApi $notifications,
        private TenantContext $context,
        private AuditTrail $audit,
    ) {}

    /** @return list<array<string, mixed>> */
    public function list(?string $classId, ?string $studentId, ?CarbonImmutable $day): array
    {
        $on = $day ?? ($studentId === null ? $this->access->today() : null);
        if ($studentId !== null) {
            $this->access->requireChild($studentId);
            $students = [$studentId];
        } elseif ($classId !== null) {
            $students = $this->access->classChildren($classId, $on ?? $this->access->today());
        } else {
            throw new DomainProblem('filter-required', 'Choose a class or a child');
        }
        if ($students === []) {
            return [];
        }
        $rows = TenantDB::table('nursery_daily_report')->whereIn('student_id', $students)
            ->when($on !== null, static fn ($q) => $q->where('day', $on?->toDateString()))
            ->when($this->access->isFamily(), static fn ($q) => $q->where('status', 'SENT'))
            ->orderByDesc('day')->limit(400)->get()->all();

        return $this->complete(array_values($rows));
    }

    /**
     * Saves the child's report for a day: mood and notes replace, entries without an id are added. A sent report stays open
     * for additions the same day.
     *
     * @param  ReportInput  $b
     * @return array<string, mixed>
     */
    public function save(array $b): array
    {
        $this->access->requireChild($b['studentId']);
        if ($b['day']->greaterThan($this->access->today())) {
            throw new DomainProblem('future-day', 'A report cannot be for a future day');
        }
        if ($b['mood'] !== null && ! in_array($b['mood'], self::MOODS, true)) {
            throw new DomainProblem('invalid-mood', "Unknown mood {$b['mood']}");
        }
        $now = Instant::toDb($this->access->now());
        $user = $this->context->require()->requireUser();
        $notes = $b['notes'] === null ? null : mb_substr(trim($b['notes']), 0, 2000);
        $day = $b['day']->toDateString();

        return TenantDB::transaction(function () use ($b, $now, $user, $notes, $day): array {
            $added = TenantDB::insertOrIgnore('nursery_daily_report', [
                'id' => (string) Str::uuid7(), 'student_id' => $b['studentId'], 'day' => $day, 'mood' => $b['mood'], 'notes' => $notes, 'updated_at' => $now, 'updated_by' => $user,
            ]);
            if ($added === 0) {
                TenantDB::table('nursery_daily_report')->where('student_id', $b['studentId'])->where('day', $day)->update(array_filter([
                    'mood' => $b['mood'], 'notes' => $notes,
                ], static fn (?string $v): bool => $v !== null) + ['updated_at' => $now, 'updated_by' => $user]);
            }
            $report = TenantDB::table('nursery_daily_report')->where('student_id', $b['studentId'])->where('day', $day)->first();
            if ($report === null) {
                throw new DomainProblem('report-missing', 'The report could not be saved');
            }
            foreach ($b['entries'] as $e) {
                if ($e['id'] !== null) {
                    continue;
                }
                if (! in_array($e['kind'], self::KINDS, true)) {
                    throw new DomainProblem('invalid-entry', "Unknown entry {$e['kind']}");
                }
                if (preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $e['at']) !== 1) {
                    throw new DomainProblem('invalid-time', 'Use HH:mm');
                }
                $data = (string) json_encode((object) $e['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (mb_strlen($data) > 4000) {
                    throw new DomainProblem('entry-too-long', 'The entry is too long');
                }
                if ($e['kind'] === 'PHOTO' && $e['photoFileId'] === null) {
                    throw new DomainProblem('photo-required', 'Attach the photo');
                }
                if ($e['photoFileId'] !== null) {
                    $this->files->requireOwnReadyFile($e['photoFileId'], FilePurpose::NurseryPhoto);
                }
                TenantDB::insert('nursery_report_entry', [
                    'id' => (string) Str::uuid7(), 'report_id' => (string) $report->id, 'kind' => $e['kind'], 'at' => $e['at'].':00', 'data' => $data,
                    'photo_file_id' => $e['photoFileId'], 'created_at' => $now, 'created_by' => $user,
                ]);
            }

            return $this->complete([$report])[0];
        });
    }

    /** Sends the day's reports that are still drafts, for one class or for every child the caller may see. Returns how many. */
    public function send(CarbonImmutable $day, ?string $classId): int
    {
        return TenantDB::transaction(function () use ($day, $classId): int {
            $drafts = TenantDB::table('nursery_daily_report')->where('day', $day->toDateString())->where('status', 'DRAFT')->lockForUpdate()->get(['id', 'student_id'])->all();
            if ($classId !== null) {
                $children = $this->access->classChildren($classId, $day);
                $wanted = array_values(array_filter($drafts, static fn (stdClass $r): bool => in_array((string) $r->student_id, $children, true)));
            } else {
                $wanted = array_values(array_filter($drafts, fn (stdClass $r): bool => $this->access->sees((string) $r->student_id)));
            }
            if ($wanted === []) {
                return 0;
            }
            $students = array_map(static fn (stdClass $r): string => (string) $r->student_id, $wanted);
            $names = $this->access->names($students);
            $families = $this->people->guardianUsers($students);
            foreach ($wanted as $r) {
                $student = (string) $r->student_id;
                TenantDB::table('nursery_daily_report')->where('id', $r->id)->update(['status' => 'SENT', 'sent_at' => Instant::toDb($this->access->now())]);
                $this->notifications->notify(new NotificationRequest(
                    $families[$student] ?? [], 'nursery.daily-report', NotificationCategory::Nursery,
                    ['student.name' => (string) ($names[$student]['ar'] ?? ''), 'date' => $day->toDateString()], "nursery-report:{$r->id}",
                    deepLink: "/nursery/{$student}/{$day->toDateString()}", payload: ['studentId' => $student],
                ));
            }
            $this->audit->record('nursery.reports.send', 'DailyReport', null, after: ['day' => $day->toDateString(), 'classId' => $classId, 'count' => count($wanted)]);

            return count($wanted);
        });
    }

    /**
     * The notification says only that there is a note: what happened is read inside the app, not on a lock screen.
     *
     * @param  IncidentInput  $b
     * @return array<string, mixed>
     */
    public function incident(array $b): array
    {
        $this->access->requireChild($b['studentId']);
        if (! in_array($b['kind'], self::INCIDENTS, true)) {
            throw new DomainProblem('invalid-kind', "Unknown incident {$b['kind']}");
        }
        $description = trim($b['description']);
        if ($description === '' || mb_strlen($b['description']) > 2000) {
            throw new DomainProblem('description-required', 'Describe what happened in up to 2000 characters');
        }
        if ($b['at']->greaterThan($this->access->now()->addSeconds(300))) {
            throw new DomainProblem('future-time', 'The time is in the future');
        }
        $id = (string) Str::uuid7();
        TenantDB::transaction(function () use ($b, $id, $description): void {
            TenantDB::insert('nursery_incident', [
                'id' => $id, 'student_id' => $b['studentId'], 'kind' => $b['kind'], 'description' => $description,
                'action_taken' => $b['actionTaken'] === null ? null : mb_substr(trim($b['actionTaken']), 0, 2000), 'at' => Instant::toDb($b['at']),
                'family_notified' => $b['notifyParentNow'], 'created_at' => Instant::toDb($this->access->now()), 'created_by' => $this->context->require()->requireUser(),
            ]);
            if ($b['notifyParentNow']) {
                $name = (string) ($this->access->names([$b['studentId']])[$b['studentId']]['ar'] ?? '');
                $this->notifications->notify(new NotificationRequest(
                    $this->people->guardianUsers([$b['studentId']])[$b['studentId']] ?? [], 'nursery.incident', NotificationCategory::Nursery,
                    ['student.name' => $name, 'time' => $b['at']->setTimezone($this->access->zone())->format('H:i')], "nursery-incident:{$id}",
                    deepLink: "/nursery/{$b['studentId']}",
                    priority: in_array($b['kind'], ['INJURY', 'ILLNESS'], true) ? NotificationPriority::Critical : NotificationPriority::Normal,
                    payload: ['studentId' => $b['studentId']],
                ));
            }
            $this->audit->record('nursery.incident.create', 'Incident', $id, after: ['studentId' => $b['studentId'], 'kind' => $b['kind'], 'familyNotified' => $b['notifyParentNow']]);
        });

        return [
            'id' => $id, 'studentId' => $b['studentId'], 'kind' => $b['kind'], 'description' => $b['description'], 'actionTaken' => $b['actionTaken'],
            'at' => Instant::toJson($b['at']), 'notifyParentNow' => $b['notifyParentNow'],
        ];
    }

    /** @return list<array<string, mixed>> */
    public function incidents(string $studentId): array
    {
        $this->access->requireChild($studentId);

        return array_values(array_map(static fn (stdClass $r): array => [
            'id' => (string) $r->id, 'studentId' => (string) $r->student_id, 'kind' => (string) $r->kind, 'description' => (string) $r->description,
            'actionTaken' => $r->action_taken, 'at' => Instant::toJson(CarbonImmutable::parse((string) $r->at, 'UTC')), 'notifyParentNow' => (bool) $r->family_notified,
        ], TenantDB::table('nursery_incident')->where('student_id', $studentId)->when($this->access->isFamily(), static fn ($q) => $q->where('family_notified', true))
            ->orderByDesc('at')->limit(200)->get()->all()));
    }

    /** @return array{sendAt: string, autoSend: bool} */
    public function settings(): array
    {
        $row = TenantDB::table('nursery_setting')->first();

        return $row === null ? ['sendAt' => '15:00', 'autoSend' => true] : ['sendAt' => substr((string) $row->send_at, 0, 5), 'autoSend' => (bool) $row->auto_send];
    }

    /** @return array{sendAt: string, autoSend: bool} */
    public function saveSettings(string $sendAt, bool $autoSend): array
    {
        if (preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $sendAt) !== 1) {
            throw new DomainProblem('invalid-time', 'Use HH:mm');
        }
        TenantDB::upsert('nursery_setting', ['send_at' => $sendAt.':00', 'auto_send' => $autoSend], ['tenant_id'], ['send_at', 'auto_send']);
        $this->audit->record('nursery.settings.update', 'NurserySetting', null, after: ['sendAt' => $sendAt, 'autoSend' => $autoSend]);

        return $this->settings();
    }

    /** Whether the caller may read a photo used by a report or an authorization; null when no nursery record uses it. */
    public function canReadPhoto(string $fileId): ?bool
    {
        $uses = [];
        foreach (TenantDB::table('nursery_report_entry', 'e')->join('nursery_daily_report as r', static fn ($j) => $j->on('r.id', '=', 'e.report_id')->on('r.tenant_id', '=', 'e.tenant_id'))
            ->where('e.photo_file_id', $fileId)->get(['r.student_id', 'r.status'])->all() as $r) {
            $uses[] = [(string) $r->student_id, $r->status === 'SENT'];
        }
        foreach (TenantDB::table('nursery_pickup_authorization')->where('photo_file_id', $fileId)->pluck('student_id')->all() as $s) {
            $uses[] = [(string) $s, true];
        }
        if ($uses === []) {
            return null;
        }
        $family = $this->access->isFamily();

        return array_any($uses, fn (array $u): bool => ($u[1] || ! $family) && $this->access->sees($u[0]));
    }

    /**
     * @param  list<stdClass>  $rows
     * @return list<array<string, mixed>>
     */
    private function complete(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $names = $this->access->names(array_map(static fn (stdClass $r): string => (string) $r->student_id, $rows));
        $entries = [];
        foreach (TenantDB::table('nursery_report_entry')->whereIn('report_id', array_map(static fn (stdClass $r): string => (string) $r->id, $rows))
            ->orderBy('at')->oldest()->get()->all() as $e) {
            $entries[(string) $e->report_id][] = [
                'id' => (string) $e->id, 'kind' => (string) $e->kind, 'at' => substr((string) $e->at, 0, 5), 'data' => (object) (json_decode((string) $e->data, true) ?: []),
                'photoFileId' => $e->photo_file_id === null ? null : (string) $e->photo_file_id,
            ];
        }

        return array_map(static fn (stdClass $r): array => [
            'id' => (string) $r->id, 'studentId' => (string) $r->student_id, 'studentName' => $names[(string) $r->student_id] ?? null, 'day' => substr((string) $r->day, 0, 10),
            'mood' => $r->mood, 'notes' => $r->notes, 'status' => (string) $r->status, 'entries' => $entries[(string) $r->id] ?? [],
        ], $rows);
    }
}
