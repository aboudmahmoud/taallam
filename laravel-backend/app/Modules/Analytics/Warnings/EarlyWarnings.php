<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Warnings;

use App\Modules\Academic\AcademicApi;
use App\Modules\Analytics\AnalyticsCalendar;
use App\Modules\Analytics\Support\Metrics;
use App\Modules\Identity\IdentityApi;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\NotificationApi;
use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Tenancy\SystemAccess;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Early-warning rules (R27.1, Kotlin `EarlyWarnings`), evaluated for a student whenever their facts change and daily
 * for everyone. A rule raises one open alert per student and subject, escalates its severity, and resolves it when the
 * condition clears. The daily run is allow-listed in `tenancy.system_callers`.
 *
 * @phpstan-type Finding array{rule: string, subjectId: string|null, severity: string, message: array{ar: string, en: string}, evidence: array<string, mixed>}
 */
final readonly class EarlyWarnings
{
    private const array RANK = ['CRITICAL' => 3, 'WARNING' => 2, 'INFO' => 1];

    public function __construct(
        private AnalyticsCalendar $calendar,
        private PeopleApi $people,
        private AcademicApi $academic,
        private IdentityApi $identity,
        private NotificationApi $notifications,
        private TenancyApi $tenancy,
        private SystemAccess $system,
    ) {}

    /** Every active tenant; returns the tenants evaluated. */
    public function daily(): int
    {
        $n = 0;
        foreach ($this->tenancy->activeTenantIds() as $tenant) {
            try {
                $this->system->asSystem($tenant, 'early warnings', $this->evaluateAll(...));
                $n++;
            } catch (Throwable $e) {
                Log::error("Early warnings of tenant {$tenant} were not evaluated: ".$e->getMessage());
            }
        }

        return $n;
    }

    /** In a tenant context. */
    public function evaluateAll(): void
    {
        $students = TenantDB::table('analytics_mark_fact')->select('student_id')
            ->union(TenantDB::table('analytics_attendance_fact')->select('student_id'))
            ->union(TenantDB::table('analytics_homework_fact')->select('student_id'))
            ->union(TenantDB::table('analytics_early_warning')->whereNull('resolved_at')->select('student_id'))
            ->pluck('student_id')->map(static fn (mixed $v): string => (string) $v)->all();
        foreach (array_chunk($students, 200) as $chunk) {
            TenantDB::transaction(fn () => $this->evaluate($chunk));
        }
    }

    /** @param list<string> $students */
    public function evaluate(array $students): void
    {
        $today = $this->calendar->today();
        foreach (array_values(array_unique($students)) as $s) {
            $findings = [];
            foreach ($this->findings($s, $today) as $f) {
                $findings[$f['rule'].'|'.$f['subjectId']] = $f;
            }
            $open = TenantDB::table('analytics_early_warning')->where('student_id', $s)->whereNull('resolved_at')->get(['id', 'rule_key', 'subject_id', 'severity'])->all();
            $openKeys = [];
            foreach ($open as $o) {
                $key = $o->rule_key.'|'.$o->subject_id;
                $openKeys[$key] = true;
                $f = $findings[$key] ?? null;
                if ($f === null) {
                    TenantDB::table('analytics_early_warning')->where('id', $o->id)->update(['resolved_at' => Instant::toDb($this->calendar->now())]);

                    continue;
                }
                TenantDB::table('analytics_early_warning')->where('id', $o->id)->update([
                    'severity' => $f['severity'], 'message' => json_encode($f['message'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'evidence' => json_encode((object) $f['evidence'], JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
                ]);
                if (self::RANK[$f['severity']] > (self::RANK[(string) $o->severity] ?? 1)) {
                    $this->alert($s, $f);
                }
            }
            foreach ($findings as $key => $f) {
                if (isset($openKeys[$key])) {
                    continue;
                }
                TenantDB::insert('analytics_early_warning', [
                    'id' => (string) Str::uuid7(), 'student_id' => $s, 'rule_key' => $f['rule'], 'subject_id' => $f['subjectId'], 'severity' => $f['severity'],
                    'message' => json_encode($f['message'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'evidence' => json_encode((object) $f['evidence'], JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
                    'raised_at' => Instant::toDb($this->calendar->now()),
                ]);
                $this->alert($s, $f);
            }
        }
    }

    /**
     * The rules, from the read models alone.
     *
     * @return list<Finding>
     */
    public function findings(string $student, CarbonImmutable $today): array
    {
        $out = [];
        // Attendance in the last 30 days, excused sessions left out; at least 10 sessions.
        $att = TenantDB::table('analytics_attendance_fact')->where('student_id', $student)->whereBetween('on_date', [$today->subDays(29)->toDateString(), $today->toDateString()])
            ->selectRaw("coalesce(sum(status <> 'EXCUSED'), 0) as n, coalesce(sum(status in ('PRESENT', 'LATE', 'EARLY_LEAVE')), 0) as attended")->first();
        $sessions = (int) ($att->n ?? 0);
        if ($sessions >= 10) {
            $attended = (int) ($att->attended ?? 0);
            $rate = Metrics::round2(100.0 * $attended / $sessions);
            if ($rate < 85.0) {
                $out[] = ['rule' => 'attendance-below-85pct', 'subjectId' => null, 'severity' => $rate < 75.0 ? 'CRITICAL' : 'WARNING',
                    'message' => ['ar' => 'نسبة الحضور '.self::num($rate).'% في آخر 30 يومًا', 'en' => 'Attendance '.self::num($rate).'% in the last 30 days'],
                    'evidence' => ['rate' => $rate, 'sessions' => $sessions, 'attended' => $attended]];
            }
        }
        // Subject level this academic year below the pass mark, with at least two assessments.
        $bySubject = TenantDB::table('analytics_mark_fact')->where('student_id', $student)->where('counted', true)
            ->whereBetween('effective_on', [$today->subDays(330)->toDateString(), $today->toDateString()])->groupBy('subject_id')
            ->selectRaw('subject_id, sum(earned) as earned, sum(possible) as possible, count(*) as n')->get()->all();
        foreach ($bySubject as $r) {
            $pct = Metrics::percent([[(string) $r->earned, (string) $r->possible]]);
            if ($pct !== null && $pct < Metrics::PASS_PERCENT && (int) $r->n >= 2) {
                $out[] = ['rule' => 'failing-subject', 'subjectId' => (string) $r->subject_id, 'severity' => 'WARNING',
                    'message' => ['ar' => 'المستوى '.self::num($pct).'% أقل من درجة النجاح', 'en' => 'Level '.self::num($pct).'% is below the pass mark'],
                    'evidence' => ['percent' => $pct, 'assessments' => (int) $r->n]];
            }
        }
        // A drop of 15 points or more: the last 45 days against the 90 days before.
        $recent = $this->levels($student, $today->subDays(44), $today);
        $before = $this->levels($student, $today->subDays(134), $today->subDays(45));
        foreach ($recent as $subject => $now) {
            $then = $before[$subject] ?? null;
            if ($then !== null && $then - $now >= 15.0) {
                $out[] = ['rule' => 'grade-drop-15pct', 'subjectId' => (string) $subject, 'severity' => 'WARNING',
                    'message' => ['ar' => 'انخفض المستوى من '.self::num($then).'% إلى '.self::num($now).'%', 'en' => 'Level fell from '.self::num($then).'% to '.self::num($now).'%'],
                    'evidence' => ['from' => $then, 'to' => $now]];
            }
        }
        // Homework due in the last 30 days and not handed in.
        $missed = TenantDB::table('analytics_homework_fact')->where('student_id', $student)->whereNull('submitted_at')->whereBetween('due_at', [
            Instant::toDb(CarbonImmutable::parse($today->subDays(29)->toDateString(), $this->calendar->zone())->utc()), Instant::toDb($this->calendar->now()),
        ])->count();
        if ($missed >= 3) {
            $out[] = ['rule' => 'homework-missed-3', 'subjectId' => null, 'severity' => $missed >= 5 ? 'WARNING' : 'INFO',
                'message' => ['ar' => "لم يسلّم {$missed} واجبات في آخر 30 يومًا", 'en' => "{$missed} homework not handed in during the last 30 days"], 'evidence' => ['missed' => $missed]];
        }

        return $out;
    }

    /** As Kotlin prints a Double: 80.0, 66.67. */
    private static function num(float $v): string
    {
        $s = (string) $v;

        return str_contains($s, '.') || str_contains($s, 'E') ? $s : $s.'.0';
    }

    /** @return array<string, float> */
    private function levels(string $student, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $out = [];
        foreach (TenantDB::table('analytics_mark_fact')->where('student_id', $student)->where('counted', true)->whereBetween('effective_on', [$from->toDateString(), $to->toDateString()])
            ->groupBy('subject_id')->selectRaw('subject_id, sum(earned) as earned, sum(possible) as possible')->get()->all() as $r) {
            $p = Metrics::percent([[(string) $r->earned, (string) $r->possible]]);
            if ($p !== null) {
                $out[(string) $r->subject_id] = $p;
            }
        }

        return $out;
    }

    /**
     * Tells the homeroom teacher and the branch's supervisors; never the family (staff decide how to follow up).
     *
     * @param  Finding  $f
     */
    private function alert(string $student, array $f): void
    {
        $classId = $this->people->currentClasses([$student])[$student] ?? null;
        $cls = $classId === null ? null : $this->academic->classInfo($classId);
        $homeroom = $cls?->homeroomTeacherId === null ? null : ($this->people->staff([$cls->homeroomTeacherId])[$cls->homeroomTeacherId]->userId ?? null);
        $branch = $cls->branchId ?? ($this->people->studentBranches([$student])[$student] ?? null);
        $users = array_values(array_unique(array_filter([...$this->identity->usersWithRoles(['supervisor', 'branch-manager'], $branch === null ? null : (string) $branch), $homeroom], is_string(...))));
        if ($users === []) {
            return;
        }
        $name = $this->people->studentSummaries([$student])[0]->fullName['ar'] ?? '';
        $category = match ($f['rule']) {
            'attendance-below-85pct' => NotificationCategory::Attendance,
            'homework-missed-3' => NotificationCategory::Homework,
            default => NotificationCategory::Grades,
        };
        $this->notifications->notify(new NotificationRequest(
            $users, 'analytics.early-warning', $category, ['student.name' => $name, 'warning' => $f['message']['ar']],
            "early-warning:{$student}:{$f['rule']}:".($f['subjectId'] ?? 'null').":{$f['severity']}", "/analytics/students/{$student}",
            payload: ['studentId' => $student, 'rule' => $f['rule']],
        ));
    }
}
