<?php

declare(strict_types=1);

namespace App\Modules\Nursery\Milestones;

use App\Modules\Nursery\Support\NurseryAccess;
use App\Modules\People\PeopleApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Illuminate\Support\Str;

/** R31.2 developmental milestones (Kotlin `MilestoneService`). Ratings are kept as history; the latest one counts. */
final readonly class MilestoneService
{
    public const array RATINGS = ['NOT_YET', 'EMERGING', 'ACHIEVED'];

    public function __construct(private NurseryAccess $access, private PeopleApi $people, private TenantContext $context, private AuditTrail $audit) {}

    /** @return list<array{skillArea: array<string, string|null>, milestones: list<array<string, mixed>>}> */
    public function progress(?string $studentId): array
    {
        $months = null;
        if ($studentId !== null) {
            $this->access->requireChild($studentId);
            $birth = $this->people->birthDates([$studentId])[$studentId] ?? null;
            $months = $birth === null ? null : (int) $birth->diffInMonths($this->access->today());
        }
        $latest = [];
        if ($studentId !== null) {
            foreach (TenantDB::table('nursery_milestone_rating')->where('student_id', $studentId)->oldest()->get(['milestone_id', 'rating', 'rated_on'])->all() as $r) {
                $latest[(string) $r->milestone_id] = $r; // the newest wins
            }
        }
        $areas = [];
        $rows = TenantDB::table('nursery_milestone', 'm')
            ->join('nursery_skill_area as a', static fn ($j) => $j->on('a.id', '=', 'm.skill_area_id')->on('a.tenant_id', '=', 'm.tenant_id'))
            ->orderBy('a.ordinal')->orderBy('m.age_from_months')->orderBy('m.ordinal')
            ->get(['a.id as area_id', 'a.name as area_name', 'm.id', 'm.description', 'm.age_from_months', 'm.age_to_months'])->all();
        foreach ($rows as $r) {
            $area = (string) $r->area_id;
            /** @var array<string, string|null> $name */
            $name = json_decode((string) $r->area_name, true);
            $areas[$area] ??= ['skillArea' => $name, 'milestones' => []];
            $from = (int) $r->age_from_months;
            $to = (int) $r->age_to_months;
            $rating = $latest[(string) $r->id] ?? null;
            $areas[$area]['milestones'][] = [
                'milestoneId' => (string) $r->id, 'description' => json_decode((string) $r->description, true), 'ageFromMonths' => $from, 'ageToMonths' => $to,
                'rating' => $rating?->rating, 'ratedOn' => $rating === null ? null : substr((string) $rating->rated_on, 0, 10),
                'due' => $months !== null && $months >= $from && $months <= $to,
            ];
        }

        return array_values($areas);
    }

    public function rate(string $studentId, string $milestoneId, string $rating, ?string $note): void
    {
        $this->access->requireChild($studentId);
        if (! in_array($rating, self::RATINGS, true)) {
            throw new DomainProblem('invalid-rating', "Unknown rating {$rating}");
        }
        if (! TenantDB::table('nursery_milestone')->where('id', $milestoneId)->exists()) {
            throw new NotFoundProblem('Milestone', $milestoneId);
        }
        TenantDB::transaction(function () use ($studentId, $milestoneId, $rating, $note): void {
            TenantDB::insert('nursery_milestone_rating', [
                'id' => (string) Str::uuid7(), 'student_id' => $studentId, 'milestone_id' => $milestoneId, 'rating' => $rating,
                'note' => $note === null ? null : mb_substr(trim($note), 0, 1000), 'rated_on' => $this->access->today()->toDateString(),
                'rated_by' => $this->context->require()->requireUser(), 'created_at' => Instant::toDb($this->access->now()),
            ]);
            $this->audit->record('nursery.milestone.rate', 'Student', $studentId, after: ['milestoneId' => $milestoneId, 'rating' => $rating]);
        });
    }
}
