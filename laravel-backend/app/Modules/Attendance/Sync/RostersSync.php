<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Sync;

use App\Modules\Academic\AcademicApi;
use App\Modules\Academic\Api\ClassInfo;
use App\Modules\Attendance\Records\AttendanceService;
use App\Modules\Curriculum\Api\AssignmentInfo;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\People\Api\StudentSummary;
use App\Modules\People\PeopleApi;
use App\Modules\Scheduling\Api\Lesson;
use App\Modules\Scheduling\SchedulingApi;
use App\Platform\Http\Binding;
use App\Platform\Sync\SyncCollection;
use App\Platform\Sync\SyncCursor;
use App\Platform\Sync\SyncPage;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;

/**
 * The teacher's class rosters for offline attendance, with today's lessons per class (Kotlin `RostersSync`). A snapshot
 * collection: when the content changed since the cursor, every roster is sent again (the device replaces its copy);
 * otherwise nothing.
 */
final readonly class RostersSync implements SyncCollection
{
    public function __construct(
        private AttendanceService $attendance,
        private CurriculumApi $curriculum,
        private AcademicApi $academic,
        private PeopleApi $people,
        private SchedulingApi $scheduling,
        private TenantContext $context,
    ) {}

    public function name(): string
    {
        return 'rosters';
    }

    public function permission(): string
    {
        return 'attendance:record:create';
    }

    public function pull(?string $since, int $limit): SyncPage
    {
        $scope = $this->context->require()->scope;
        if ($scope->kind !== AccessScope::ASSIGNMENTS || $scope->teacherId === null) {
            return new SyncPage([], [], $since ?? '', false);
        }
        $teacher = $scope->teacherId;
        $today = $this->attendance->today();
        $classIds = array_values(array_unique([
            ...array_filter(array_map(static fn (AssignmentInfo $a): ?string => $a->classSectionId, $this->curriculum->activeAssignments($today, $teacher))),
            ...$this->academic->homeroomClasses($teacher),
        ]));
        $classes = array_values($this->academic->classes($classIds));
        usort($classes, static fn (ClassInfo $a, ClassInfo $b): int => strcmp($a->code, $b->code));
        $rosters = $this->people->rosters($classIds, $today);
        $items = array_map(function (ClassInfo $c) use ($rosters, $today, $teacher): array {
            $students = $this->people->studentSummaries($rosters[$c->id] ?? []);
            usort($students, static fn (StudentSummary $a, StudentSummary $b): int => strcmp($a->fullName['ar'] ?? '', $b->fullName['ar'] ?? ''));
            $lessons = array_values(array_filter($this->scheduling->lessonsOfClass($c->id, $today), static fn (Lesson $l): bool => $l->teacherId === $teacher));

            return [
                'classSectionId' => $c->id, 'className' => Binding::show($c->name), 'onDate' => $today->toDateString(),
                'students' => array_map(static fn (StudentSummary $s): array => [
                    'id' => $s->id, 'studentCode' => $s->studentCode, 'fullName' => Binding::show($s->fullName), 'hasMedicalAlert' => $s->hasMedicalAlert,
                ], $students),
                'lessons' => array_map(static fn (Lesson $l): array => [
                    'periodNo' => $l->periodNo, 'startsAt' => $l->startsAt, 'endsAt' => $l->endsAt, 'subjectId' => $l->subjectId,
                ], $lessons),
            ];
        }, $classes);
        $hash = SyncCursor::b64(substr(hash('sha256', json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), true), 0, 12));

        return $hash === $since ? new SyncPage([], [], $hash, false) : new SyncPage($items, [], $hash, false);
    }
}
