<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Sync;

use App\Modules\Academic\AcademicApi;
use App\Modules\Attendance\Http\Controllers\AttendanceController;
use App\Modules\Attendance\Records\AttendanceService;
use App\Modules\Curriculum\Api\AssignmentInfo;
use App\Modules\Curriculum\CurriculumApi;
use App\Platform\Sync\SyncCollection;
use App\Platform\Sync\SyncCursor;
use App\Platform\Sync\SyncPage;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;

/** Sessions of the caller's classes (teachers) changed since the cursor, last 14 days, for reviewing attendance offline (Kotlin `AttendanceSessionsSync`). */
final readonly class AttendanceSessionsSync implements SyncCollection
{
    public function __construct(private AttendanceService $attendance, private CurriculumApi $curriculum, private AcademicApi $academic, private TenantContext $context) {}

    public function name(): string
    {
        return 'attendance';
    }

    public function permission(): string
    {
        return 'attendance:record:create';
    }

    public function pull(?string $since, int $limit): SyncPage
    {
        $scope = $this->context->require()->scope;
        if ($scope->kind !== AccessScope::ASSIGNMENTS || $scope->teacherId === null) {
            return new SyncPage([], [], $since ?? SyncCursor::encode(0), false);
        }
        $today = $this->attendance->today();
        $classIds = array_values(array_unique([
            ...array_filter(array_map(static fn (AssignmentInfo $a): ?string => $a->classSectionId, $this->curriculum->activeAssignments($today, $scope->teacherId))),
            ...$this->academic->homeroomClasses($scope->teacherId),
        ]));
        $from = SyncCursor::decode($since);
        $rows = TenantDB::table('attendance_session')->where('change_seq', '>', $from)->whereNull('deleted_at')->orderBy('change_seq')->limit($limit + 1)
            ->get(['id', 'change_seq', 'class_section_id', 'on_date'])->all();
        $page = array_slice($rows, 0, $limit);
        $oldest = $today->subDays(14)->toDateString();
        $wanted = [];
        foreach ($page as $r) {
            if (in_array((string) $r->class_section_id, $classIds, true) && substr((string) $r->on_date, 0, 10) >= $oldest) {
                $wanted[(string) $r->id] = true;
            }
        }
        $items = [];
        if ($wanted !== []) {
            foreach ($this->attendance->list(null, $today->subDays(14), $today) as $s) {
                if (isset($wanted[$s['session']->id])) {
                    $items[] = AttendanceController::session($s['session'], $s['records']);
                }
            }
        }
        $last = $page === [] ? $from : (int) $page[count($page) - 1]->change_seq;

        return new SyncPage($items, [], SyncCursor::encode($last), count($rows) > $limit);
    }
}
