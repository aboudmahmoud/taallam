<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Teachers;

use App\Modules\Analytics\AnalyticsCalendar;
use App\Modules\Analytics\Support\AnalyticsAccess;
use App\Modules\Analytics\Support\Metrics;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/** Classroom observations (R28.1, Kotlin `TeacherEvaluations.observe`): scores from 1 to 5 that feed the evaluation. */
final readonly class Observations
{
    public function __construct(private AnalyticsAccess $access, private AuditTrail $audit, private AnalyticsCalendar $calendar, private TenantContext $context) {}

    /** @param array<string, float> $scores */
    public function observe(string $teacherId, ?string $classSectionId, ?string $subjectId, CarbonImmutable $observedOn, ?string $formId, array $scores, ?string $notes, bool $shared): string
    {
        return TenantDB::transaction(function () use ($teacherId, $classSectionId, $subjectId, $observedOn, $formId, $scores, $notes, $shared): string {
            if ($scores === [] || count($scores) > 50) {
                throw new DomainProblem('invalid-scores', 'Give between 1 and 50 scores');
            }
            foreach ($scores as $v) {
                if ($v < 1.0 || $v > 5.0 || is_nan($v)) {
                    throw new DomainProblem('invalid-scores', 'Each score is between 1 and 5');
                }
            }
            if ($observedOn->toDateString() > $this->calendar->today()->toDateString()) {
                throw new DomainProblem('observed-in-future', 'The observation date is in the future');
            }
            $this->access->requireTeacher($teacherId);
            $id = (string) Str::uuid7();
            $notes = $notes === null ? null : mb_substr(trim($notes), 0, 4000);
            TenantDB::insert('analytics_observation', [
                'id' => $id, 'teacher_id' => $teacherId, 'observer_id' => $this->context->require()->requireUser(), 'class_section_id' => $classSectionId,
                'subject_id' => $subjectId, 'observed_on' => $observedOn->toDateString(), 'form_id' => $formId,
                'scores' => json_encode((object) $scores, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
                'mean_score' => Metrics::round2(array_sum($scores) / count($scores)), 'notes' => $notes, 'shared_with_teacher' => $shared,
                'created_at' => Instant::toDb($this->calendar->now()),
            ]);
            $this->audit->record('analytics.observation.create', 'ClassroomObservation', $id, null, ['teacherId' => $teacherId, 'observedOn' => $observedOn->toDateString()]);

            return $id;
        });
    }
}
