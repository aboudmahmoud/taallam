<?php

declare(strict_types=1);

namespace App\Modules\Grading\Cards;

use App\Modules\Academic\AcademicApi;
use App\Modules\Documents\Api\BuiltInPage;
use App\Modules\Documents\Api\DocumentKind;
use App\Modules\Documents\Api\DocumentTemplatesApi;
use App\Modules\Documents\Api\Html;
use App\Modules\Documents\Api\TrustedHtml;
use App\Modules\Documents\DocumentsApi;
use App\Modules\Files\Api\FilePurpose;
use App\Modules\Files\FilesApi;
use App\Modules\Grading\Models\GradedAssessment;
use App\Modules\Grading\Models\ReportCard;
use App\Modules\Grading\Results\ResultService;
use App\Modules\Grading\Support\GradingAccess;
use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Jobs\JobService;
use App\Platform\Jobs\JobView;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * Report cards and transcripts (R17.2, Kotlin `ReportCardService`). A report card is a PDF of one student's results for
 * a grading period, stored as a numbered revision; amending a published mark (R18.3) issues the next revision of every
 * report card that covers it, so the history of what was sent home is kept. Learners see a revision from its release time.
 *
 * @phpstan-type CardRequest array{gradingPeriodId: string, classIds: list<string>, studentIds: list<string>, locale: string, releaseAt: CarbonImmutable|null}
 * @phpstan-type ClassPrint array{pdf: string, cards: int, missing: list<string>}
 */
final readonly class ReportCardService
{
    /** No subject: office staff see a branch's cards whatever subjects they cover. */
    private const string NO_SUBJECT = '00000000-0000-0000-0000-000000000000';

    private const string CSS = <<<'CSS'
        body { font-size: 12pt; }
        .school { font-size: 13pt; font-weight: 600; margin-bottom: 4mm; }
        h1 { font-size: 18pt; margin: 0 0 3mm; }
        h3 { font-size: 13pt; margin: 6mm 0 2mm; }
        .who { margin: 0 0 6mm; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 0.3mm solid #555; padding: 2mm 3mm; text-align: start; }
        th { background: #eee; }
        tr { break-inside: avoid; }
        .rev { margin-top: 6mm; font-weight: 600; }
        .date { margin-top: 8mm; color: #555; }
        CSS;

    public function __construct(
        private ResultService $results,
        private GradingAccess $access,
        private AcademicApi $academic,
        private PeopleApi $people,
        private TenancyApi $tenancy,
        private DocumentsApi $documents,
        private DocumentTemplatesApi $templates,
        private FilesApi $files,
        private JobService $jobs,
        private AuditTrail $audit,
        private TenantContext $context,
    ) {}

    /** @param CardRequest $r */
    public function generate(array $r): JobView
    {
        $students = TenantDB::transaction(function () use ($r): array {
            $period = $this->academic->gradingPeriod($r['gradingPeriodId']) ?? throw new NotFoundProblem('GradingPeriod', $r['gradingPeriodId']);
            if (! in_array($r['locale'], ['ar', 'en'], true)) {
                throw new DomainProblem('invalid-locale', 'Report cards are in Arabic or English');
            }
            if ($r['classIds'] === [] && $r['studentIds'] === []) {
                throw new DomainProblem('students-required', 'Choose classes or students');
            }
            $infos = $this->academic->classes($r['classIds']);
            foreach ($r['classIds'] as $id) {
                $c = $infos[$id] ?? null;
                if ($c === null || ! $this->officeSeesBranch($c->branchId)) {
                    throw new NotFoundProblem('Class', $id);
                }
            }
            $day = $period->endsOn->lt($this->access->today()) ? $period->endsOn : $this->access->today();
            $fromClasses = array_merge([], ...array_values($this->people->rosters($r['classIds'], $day)));
            $branches = $this->people->studentBranches($r['studentIds']);
            foreach ($r['studentIds'] as $id) {
                if (! isset($branches[$id]) || ! $this->officeSeesBranch($branches[$id])) {
                    throw new NotFoundProblem('Student', $id);
                }
            }
            $this->audit->record('grading.report-cards.generate', 'GradingPeriod', $period->id, after: ['classes' => $r['classIds'], 'students' => count($r['studentIds'])]);

            return array_values(array_unique([...$fromClasses, ...$r['studentIds']]));
        });
        if ($students === []) {
            throw new DomainProblem('students-required', 'The chosen classes have no students');
        }

        return $this->jobs->start('grading.report-cards', new ReportCardWork($students, $r['gradingPeriodId'], $r['locale'], ($r['releaseAt'] ?? $this->access->now())->toIso8601ZuluString('microsecond')));
    }

    /**
     * Runs inside the job: one transaction per student.
     *
     * @param  list<string>  $students
     * @param  callable(int): void  $progress
     */
    public function issueAll(array $students, string $periodId, string $locale, CarbonImmutable $releaseAt, callable $progress): int
    {
        $done = 0;
        foreach ($students as $st) {
            TenantDB::transaction(fn (): ReportCard => $this->issue($st, $periodId, $locale, $releaseAt, null));
            $done++;
            $progress(intdiv($done * 100, count($students)));
        }

        return $done;
    }

    /** @return list<array<string, mixed>> */
    public function list(?string $studentId): array
    {
        return TenantDB::transaction(function () use ($studentId): array {
            $learners = $this->access->learnerStudents();
            $target = $studentId ?? ($learners !== null && count($learners) === 1 ? $learners[0] : throw new DomainProblem('student-required', 'Choose a student'));
            $this->checkStudent($target, $learners);
            $now = $this->access->now();

            return array_values(ReportCard::query()->where('student_id', $target)->orderBy('grading_period_id')->orderBy('revision')->get()
                ->filter(static fn (ReportCard $c): bool => $learners === null || ! $c->release_at->gt($now))
                ->map(static fn (ReportCard $c): array => [
                    'id' => $c->id, 'studentId' => $c->student_id, 'gradingPeriodId' => $c->grading_period_id, 'revision' => $c->revision, 'fileId' => $c->file_id,
                    'releasedAt' => Instant::toJson($c->release_at), 'reason' => $c->reason,
                ])->all());
        });
    }

    /**
     * The latest report card of every student of a class for a period, merged into one PDF in name order, so the office
     * prints a whole class in one job (Step 7.10). Students without a card yet are listed in the response header.
     *
     * @return ClassPrint
     */
    public function classPrint(string $periodId, string $classId): array
    {
        return TenantDB::transaction(function () use ($periodId, $classId): array {
            $period = $this->academic->gradingPeriod($periodId) ?? throw new NotFoundProblem('GradingPeriod', $periodId);
            $info = $this->academic->classes([$classId])[$classId] ?? throw new NotFoundProblem('Class', $classId);
            $teaches = in_array($classId, array_map(static fn (string $g): string => explode('|', $g)[0], $this->access->teacherGroups()), true);
            if ($this->access->learnerStudents() !== null || (! $this->officeSeesBranch($info->branchId) && ! $teaches)) {
                throw new NotFoundProblem('Class', $classId);
            }
            $day = $period->endsOn->lt($this->access->today()) ? $period->endsOn : $this->access->today();
            $roster = $this->people->rosters([$classId], $day)[$classId] ?? [];
            $names = [];
            foreach ($this->people->studentSummaries($roster) as $s) {
                $names[$s->id] = (string) ($s->fullName['ar'] ?? '');
            }
            $ordered = $roster;
            usort($ordered, static fn (string $x, string $y): int => strcmp($names[$x] ?? '', $names[$y] ?? ''));
            $latest = [];
            foreach (ReportCard::query()->whereIn('student_id', $ordered)->where('grading_period_id', $periodId)->orderBy('revision')->get() as $c) {
                $latest[$c->student_id] = $c;
            }
            $printable = [];
            foreach ($ordered as $st) {
                if (isset($latest[$st])) {
                    $printable[] = $latest[$st]->file_id;
                }
            }
            if ($printable === []) {
                throw new DomainProblem('no-report-cards', 'No report cards have been issued for this class and period');
            }
            $pdfs = array_map(fn (string $id): string => (string) stream_get_contents($this->files->open($id)), $printable);
            $merged = $this->documents->mergePdfs($pdfs);
            $this->audit->record('grading.report-cards.print', 'ClassSection', $classId, after: ['gradingPeriodId' => $periodId, 'cards' => count($printable)]);

            return ['pdf' => $merged, 'cards' => count($printable), 'missing' => array_values(array_filter($ordered, static fn (string $st): bool => ! isset($latest[$st])))];
        });
    }

    /** All published period results of a student as a PDF, newest year first. */
    public function transcript(string $studentId): string
    {
        return TenantDB::transaction(function () use ($studentId): string {
            $this->list($studentId); // same visibility rules
            $rows = array_values(array_filter($this->results->results($studentId, null, null, null, null, null, null),
                static fn (array $r): bool => in_array($r['periodKind'], ['YEAR', 'TERM'], true)));
            if ($rows === []) {
                throw new DomainProblem('no-results', 'There are no published results yet');
            }
            $student = $this->people->studentSummaries([$studentId])[0] ?? throw new NotFoundProblem('Student', $studentId);
            $periods = [];
            foreach (array_unique(array_filter(array_column($rows, 'periodRef'))) as $ref) {
                $periods[(string) $ref] = $this->academic->gradingPeriod((string) $ref);
            }
            $subjects = $this->academic->subjects(array_values(array_unique(array_column($rows, 'subjectId'))));
            $groups = [];
            foreach ($rows as $r) {
                $groups[(string) $r['periodRef']][] = $r;
            }
            uksort($groups, static fn (string $x, string $y): int => strcmp((string) $periods[$y]?->startsOn->toDateString(), (string) $periods[$x]?->startsOn->toDateString()));
            $body = self::header('السجل الأكاديمي', (string) ($student->fullName['ar'] ?? ''), $student->studentCode);
            $fieldPeriods = [];
            foreach ($groups as $ref => $list) {
                $p = $periods[$ref] ?? null;
                $named = array_map(static fn (array $r): array => [(string) ($subjects[$r['subjectId']]->name['ar'] ?? ''), $r], $list);
                $body .= '<h3>'.Html::esc((string) ($p?->name['ar'] ?? '')).'</h3>'.self::table($named, true);
                $fieldPeriods[] = ['period' => $p?->name['ar'] ?? null, 'results' => array_map(static fn (array $n): array => self::cells($n[0], $n[1], true), self::sorted($named))];
            }
            $fields = ['studentName' => (string) ($student->fullName['ar'] ?? ''), 'studentCode' => $student->studentCode, 'content' => new TrustedHtml($body), 'periods' => $fieldPeriods];

            return $this->documents->renderPdf($this->templates->page(DocumentKind::Transcript, 'السجل الأكاديمي - '.($student->fullName['ar'] ?? ''), 'ar',
                new BuiltInPage($body, self::CSS), [$fields]));
        });
    }

    /** Issues the next revision of every report card of the student whose period covers the amended assessment. */
    public function reissueAfterAmendment(string $assessmentId, string $studentId, ?string $appealId): void
    {
        $periodId = GradedAssessment::query()->whereKey($assessmentId)->value('grading_period_id');
        $inner = is_string($periodId) ? $this->academic->gradingPeriod($periodId) : null;
        if ($inner === null) {
            return;
        }
        $latest = [];
        foreach (ReportCard::query()->where('student_id', $studentId)->orderBy('grading_period_id')->orderBy('revision')->get() as $c) {
            $latest[$c->grading_period_id] = $c;
        }
        $now = $this->access->now();
        foreach ($latest as $card) {
            $outer = $this->academic->gradingPeriod($card->grading_period_id);
            if ($outer === null || $inner->startsOn->lt($outer->startsOn) || $inner->endsOn->gt($outer->endsOn)) {
                continue;
            }
            $this->issue($studentId, $card->grading_period_id, $card->locale, $card->release_at->gt($now) ? $card->release_at : $now, $appealId !== null ? 'appeal' : 'amendment');
        }
    }

    public function canRead(string $fileId): ?bool
    {
        $card = ReportCard::query()->where('file_id', $fileId)->first();
        if ($card === null) {
            return null;
        }
        $learners = $this->access->learnerStudents();
        if ($learners !== null) {
            return in_array($card->student_id, $learners, true) && ! $card->release_at->gt($this->access->now());
        }
        $branch = $this->people->studentBranches([$card->student_id])[$card->student_id] ?? null;

        return ($branch !== null && $this->officeSeesBranch($branch)) || $this->teachesStudent($card->student_id);
    }

    private function issue(string $studentId, string $periodId, string $locale, CarbonImmutable $releaseAt, ?string $reason): ReportCard
    {
        $period = $this->academic->gradingPeriod($periodId) ?? throw new NotFoundProblem('GradingPeriod', $periodId);
        $student = $this->people->studentSummaries([$studentId])[0] ?? throw new NotFoundProblem('Student', $studentId);
        $rows = $this->results->results($studentId, null, null, null, $periodId, null, null);
        $subjects = $this->academic->subjects(array_values(array_unique(array_column($rows, 'subjectId'))));
        $ar = $locale === 'ar';
        $previous = ReportCard::query()->where('student_id', $studentId)->where('grading_period_id', $periodId)->max('revision');
        $revision = (is_numeric($previous) ? (int) $previous : 0) + 1;
        $tenant = $this->tenancy->tenantInfo($this->context->tenantId())?->name;
        $studentName = self::pick($student->fullName, $ar);
        $periodName = self::pick($period->name, $ar);
        $body = '<div class="school">'.Html::esc($tenant === null ? null : ($ar ? ($tenant['ar'] ?? null) : ($tenant['en'] ?? $tenant['ar'] ?? null))).'</div>';
        $body .= self::header($ar ? "الشهادة — {$periodName}" : "Report card — {$periodName}", $studentName, $student->studentCode);
        $named = array_map(static fn (array $r): array => [self::pick($subjects[$r['subjectId']]->name ?? [], $ar), $r], $rows);
        $body .= $rows === [] ? '<p>'.($ar ? 'لا توجد نتائج منشورة لهذه الفترة.' : 'No published results for this period.').'</p>' : self::table($named, $ar);
        if ($revision > 1) {
            $body .= '<p class="rev">'.($ar ? "إصدار رقم {$revision} — يحل محل الإصدارات السابقة" : "Revision {$revision} — replaces earlier revisions").'</p>';
        }
        $body .= '<p class="date">'.$this->access->today()->toDateString().'</p>';
        $fields = [
            'studentName' => $studentName, 'studentCode' => $student->studentCode, 'period' => $periodName, 'revision' => $revision, 'revised' => $revision > 1,
            'results' => array_map(static fn (array $n): array => self::cells($n[0], $n[1], $ar), self::sorted($named)), 'content' => new TrustedHtml($body),
        ];
        $pdf = $this->documents->renderPdf($this->templates->page(DocumentKind::ReportCard, ($student->fullName['ar'] ?? '').' - '.($period->name['ar'] ?? ''), $locale,
            new BuiltInPage($body, self::CSS), [$fields]));
        $stored = $this->files->store("report-card-{$student->studentCode}-{$revision}.pdf", 'application/pdf', FilePurpose::Generated, $pdf);
        $card = new ReportCard([
            'student_id' => $studentId, 'grading_period_id' => $periodId, 'revision' => $revision, 'file_id' => $stored->id, 'locale' => $locale,
            'release_at' => $releaseAt, 'reason' => $reason,
        ]);
        $card->save();
        $this->audit->record('grading.report-card.issue', 'ReportCard', $card->id, after: ['studentId' => $studentId, 'gradingPeriodId' => $periodId, 'revision' => $revision, 'reason' => $reason]);

        return $card;
    }

    /** @param array<string, mixed> $text */
    private static function pick(array $text, bool $ar): string
    {
        $arText = is_string($text['ar'] ?? null) ? $text['ar'] : '';

        return $ar ? $arText : (is_string($text['en'] ?? null) ? $text['en'] : $arText);
    }

    private static function header(string $title, string $name, string $code): string
    {
        return '<h1>'.Html::esc($title).'</h1><p class="who"><b>'.Html::esc($name).'</b> <span dir="ltr">'.Html::esc($code).'</span></p>';
    }

    /**
     * @param  list<array{0: string, 1: array<string, mixed>}>  $rows
     * @return list<array{0: string, 1: array<string, mixed>}>
     */
    private static function sorted(array $rows): array
    {
        usort($rows, static fn (array $x, array $y): int => strcmp($x[0], $y[0]));

        return $rows;
    }

    /** @param list<array{0: string, 1: array<string, mixed>}> $rows */
    private static function table(array $rows, bool $ar): string
    {
        $heads = $ar ? ['المادة', 'النسبة', 'التقدير', 'الترتيب', 'متوسط الفصل', 'النتيجة'] : ['Subject', 'Percent', 'Grade', 'Rank', 'Class average', 'Result'];
        $out = '<table><thead><tr>'.implode('', array_map(static fn (string $h): string => "<th>{$h}</th>", $heads)).'</tr></thead><tbody>';
        foreach (self::sorted($rows) as [$name, $r]) {
            $c = array_map(Html::esc(...), self::cells($name, $r, $ar));
            $out .= "<tr><td>{$c['subject']}</td><td dir=\"ltr\">{$c['percent']}</td><td>{$c['grade']}</td><td dir=\"ltr\">{$c['rank']}</td><td dir=\"ltr\">{$c['classAverage']}</td><td>{$c['verdict']}</td></tr>";
        }

        return $out.'</tbody></table>';
    }

    /**
     * One subject's line as text: the same values in the built-in table and in an institution's template.
     *
     * @param  array<string, mixed>  $r
     * @return array<string, string>
     */
    private static function cells(string $subject, array $r, bool $ar): array
    {
        $two = static fn (mixed $v): string => $v === null ? '—' : (string) BigDecimal::of((string) $v)->toScale(2, RoundingMode::HalfUp);

        return [
            'subject' => $subject, 'percent' => $two($r['percent'] ?? null), 'grade' => is_string($r['letter'] ?? null) ? $r['letter'] : '—',
            'rank' => ($r['classRank'] ?? null) === null ? '—' : $r['classRank'].' / '.$r['classSize'], 'classAverage' => $two($r['classAverage'] ?? null),
            'verdict' => match (true) {
                ($r['status'] ?? null) === 'INCOMPLETE' => $ar ? 'غير مكتمل' : 'Incomplete',
                ($r['passed'] ?? null) === true => $ar ? 'ناجح' : 'Pass',
                ($r['passed'] ?? null) === false => $ar ? 'راسب' : 'Fail',
                default => '—',
            },
        ];
    }

    /** @param list<string>|null $learners */
    private function checkStudent(string $target, ?array $learners): void
    {
        if ($learners !== null) {
            if (! in_array($target, $learners, true)) {
                throw new NotFoundProblem('Student', $target);
            }

            return;
        }
        $branch = $this->people->studentBranches([$target])[$target] ?? null;
        if (($branch === null || ! $this->officeSeesBranch($branch)) && ! $this->teachesStudent($target)) {
            throw new NotFoundProblem('Student', $target);
        }
    }

    private function officeSeesBranch(string $branchId): bool
    {
        $s = $this->access->scope();

        return $this->access->officeSees($branchId, self::NO_SUBJECT) || ($s->kind === AccessScope::DEPARTMENT && in_array($branchId, $s->branchIds, true));
    }

    private function teachesStudent(string $studentId): bool
    {
        $groups = array_map(static fn (string $g): string => explode('|', $g)[0], $this->access->teacherGroups());
        if ($groups === []) {
            return false;
        }
        $cls = $this->people->currentClasses([$studentId])[$studentId] ?? null;

        return $cls !== null && in_array($cls, $groups, true);
    }
}
