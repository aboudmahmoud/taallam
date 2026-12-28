<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Support;

use App\Modules\Academic\AcademicApi;
use App\Modules\Analytics\AnalyticsCalendar;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use Carbon\CarbonImmutable;

/** Resolves the contract's PeriodFilter (Kotlin `Periods`). */
final readonly class Periods
{
    public function __construct(private AcademicApi $academic, private AnalyticsCalendar $calendar) {}

    /**
     * EXAM: `$ref` is an assessment id. MONTH, TERM, YEAR: `$ref` is a grading period id (or the term or academic year
     * itself) and its dates apply. RANGE (and no kind): `$from`..`$to`, by default the last 365 days.
     */
    public function resolve(?string $kind, ?string $ref, ?CarbonImmutable $from, ?CarbonImmutable $to): Period
    {
        $k = strtoupper($kind ?? 'RANGE');
        switch ($k) {
            case 'EXAM':
                return new Period($k, $ref ?? throw new DomainProblem('period-ref-required', 'Choose the assessment'),
                    CarbonImmutable::parse('1900-01-01'), CarbonImmutable::parse('9999-12-31'));
            case 'MONTH':
            case 'TERM':
            case 'YEAR':
                $id = $ref ?? throw new DomainProblem('period-ref-required', 'Choose the grading period');
                // A grading period of any kind; a term or an academic year may be given directly as well.
                $p = $this->academic->gradingPeriod($id) ?? ($k === 'TERM' ? $this->academic->term($id) : null) ?? ($k === 'YEAR' ? $this->academic->year($id) : null)
                    ?? throw new NotFoundProblem('GradingPeriod', $id);

                return new Period($k, null, $p->startsOn->startOfDay(), $p->endsOn->startOfDay());
            case 'RANGE':
                $end = ($to ?? $this->calendar->today())->startOfDay();
                $start = ($from ?? $end->subDays(364))->startOfDay();
                if ($start > $end) {
                    throw new DomainProblem('invalid-range', 'The start date is after the end date');
                }

                return new Period($k, null, $start, $end);
            default:
                throw new DomainProblem('invalid-period-kind', "Unknown period kind {$kind}");
        }
    }
}
