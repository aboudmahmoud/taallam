<?php

declare(strict_types=1);

namespace App\Modules\People;

use App\Modules\People\Api\StudentSummary;
use App\Modules\People\Models\Enrollment;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Student;
use App\Modules\People\Models\StudentGuardian;
use App\Modules\People\Students\StudentService;
use Carbon\CarbonImmutable;

/**
 * Public interface of the people module (Kotlin `PeopleApi`) for curriculum, attendance,
 * grading, finance and imports. Callers apply their own data-scope rules first. The staff
 * methods arrive with the staff records (P04-T04).
 */
final readonly class PeopleApi
{
    public function __construct(private StudentService $students) {}

    /**
     * @param  list<string>  $ids
     * @return list<StudentSummary> in the order of `$ids`; unknown ids are skipped
     */
    public function studentSummaries(array $ids): array
    {
        return $this->students->summaries($ids);
    }

    /**
     * Student ids enrolled in each class on `$day` (enrolment history, so past dates return past rosters).
     *
     * @param  list<string>  $classIds
     * @return array<string, list<string>>
     */
    public function rosters(array $classIds, CarbonImmutable $day): array
    {
        if ($classIds === []) {
            return [];
        }
        $out = [];
        $rows = Enrollment::query()->whereIn('class_section_id', $classIds)->where('enrolled_on', '<=', $day->toDateString())
            ->where(static fn ($q) => $q->whereNull('left_on')->orWhere('left_on', '>=', $day->toDateString()))->get();
        foreach ($rows as $e) {
            $out[$e->class_section_id][] = $e->student_id;
        }

        return $out;
    }

    /**
     * @param  list<string>  $studentIds
     * @return array<string, string>
     */
    public function currentClasses(array $studentIds): array
    {
        return $this->students->currentClasses($studentIds);
    }

    public function studentIdByCode(string $code): ?string
    {
        return Student::query()->where('student_code', trim($code))->value('id');
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string> student id => branch id
     */
    public function studentBranches(array $ids): array
    {
        return $ids === [] ? [] : Student::query()->whereIn('id', $ids)->pluck('branch_id', 'id')->all();
    }

    /**
     * User accounts of the guardians allowed to view each student (can_view), for notifications.
     *
     * @param  list<string>  $studentIds
     * @return array<string, list<string>>
     */
    public function guardianUsers(array $studentIds): array
    {
        $links = $studentIds === [] ? collect() : StudentGuardian::query()->whereIn('student_id', $studentIds)->where('can_view', true)->get();
        $users = $links->isEmpty() ? [] : Guardian::query()->whereIn('id', $links->pluck('guardian_id')->all())->whereNotNull('user_id')->pluck('user_id', 'id')->all();
        $out = array_fill_keys($studentIds, []);
        foreach ($links as $l) {
            $u = $users[$l->guardian_id] ?? null;
            if ($u !== null && ! in_array($u, $out[$l->student_id], true)) {
                $out[$l->student_id][] = $u;
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $studentIds
     * @return array<string, string> student id => user id
     */
    public function studentUsers(array $studentIds): array
    {
        return $studentIds === [] ? [] : Student::query()->whereIn('id', $studentIds)->whereNotNull('user_id')->pluck('user_id', 'id')->all();
    }

    /**
     * Position of each student among the active siblings who share a guardian with them, eldest
     * first (1 = eldest), for sibling discounts. A student without siblings is 1.
     *
     * @param  list<string>  $studentIds
     * @return array<string, int>
     */
    public function siblingOrder(array $studentIds): array
    {
        $out = [];
        foreach (array_unique($studentIds) as $id) {
            $guardianIds = StudentGuardian::query()->where('student_id', $id)->pluck('guardian_id')->all();
            $family = array_unique([...($guardianIds === [] ? [] : StudentGuardian::query()->whereIn('guardian_id', $guardianIds)->pluck('student_id')->all()), $id]);
            $active = Student::query()->whereIn('id', $family)->get()
                ->filter(static fn (Student $s): bool => $s->id === $id || $s->status === 'ACTIVE')
                ->sort(static fn (Student $a, Student $b): int => [$a->birth_date->toDateString(), $a->created_at] <=> [$b->birth_date->toDateString(), $b->created_at])
                ->values();
            $out[$id] = (int) $active->search(static fn (Student $s): bool => $s->id === $id) + 1;
        }

        return $out;
    }

    /**
     * Guardians who may collect the child (can_pickup).
     *
     * @return list<array{guardianId: string, fullName: array<string, string>, relation: string, phone: string}>
     */
    public function pickupGuardians(string $studentId): array
    {
        $may = StudentGuardian::query()->where('student_id', $studentId)->where('can_pickup', true)->get()->keyBy('guardian_id');
        if ($may->isEmpty()) {
            return [];
        }

        return array_values(Guardian::query()->whereIn('id', $may->keys()->all())->get()->map(static fn (Guardian $g): array => [
            'guardianId' => $g->id, 'fullName' => $g->full_name, 'relation' => $may->get($g->id)->relation ?? 'OTHER', 'phone' => $g->phone_e164,
        ])->all());
    }

    /**
     * @param  list<string>  $studentIds
     * @return array<string, CarbonImmutable>
     */
    public function birthDates(array $studentIds): array
    {
        $out = [];
        if ($studentIds !== []) {
            foreach (Student::query()->whereIn('id', $studentIds)->get() as $s) {
                $out[$s->id] = $s->birth_date;
            }
        }

        return $out;
    }
}
