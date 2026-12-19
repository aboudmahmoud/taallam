<?php

declare(strict_types=1);

namespace App\Modules\Grading\Cards;

use App\Modules\Academic\AcademicApi;
use App\Modules\Documents\Api\Html;
use App\Modules\Documents\DocumentsApi;
use App\Modules\Grading\Models\GradedAssessment;
use App\Modules\Grading\Models\Mark;
use App\Modules\Grading\Results\ResultService;
use App\Modules\People\PeopleApi;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\TenantDB;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** One student's result for one exam as a printable page (R17.1, Kotlin `ResultPapers`). */
final readonly class ResultPapers
{
    public function __construct(private ResultService $results, private PeopleApi $people, private AcademicApi $academic, private DocumentsApi $documents) {}

    public function examResult(string $assessmentId, string $studentId, string $lang): string
    {
        return TenantDB::transaction(function () use ($assessmentId, $studentId, $lang): string {
            $r = $this->results->results($studentId, null, null, 'EXAM', $assessmentId, null, null)[0] ?? throw new NotFoundProblem('Result', $assessmentId);
            $a = GradedAssessment::query()->findOrFail($assessmentId);
            $m = Mark::query()->where('assessment_id', $assessmentId)->where('student_id', $studentId)->first();
            $s = $this->people->studentSummaries([$studentId])[0];
            $subject = $this->academic->subject($a->subject_id);
            $ar = $lang !== 'en';
            $plain = static fn (string $v): string => (string) BigDecimal::of($v)->strippedOfTrailingZeros()->toScale(max(0, BigDecimal::of($v)->strippedOfTrailingZeros()->getScale()));
            $value = match ($m?->special) {
                'ABS' => $ar ? 'غائب' : 'Absent',
                'EXC' => $ar ? 'معذور' : 'Excused',
                'CHEAT' => $ar ? 'غش' : 'Cheating',
                default => ($m?->value === null ? '—' : $plain($m->value)).' / '.$plain($a->max_marks),
            };
            $two = static fn (mixed $v): ?string => $v === null ? null : (string) BigDecimal::of((string) $v)->toScale(2, RoundingMode::HalfUp);
            $title = Binding::show($a->title) ?? ['ar' => '', 'en' => null];
            $pick = static fn (array $t): string => (string) ($ar ? ($t['ar'] ?? '') : ($t['en'] ?? $t['ar'] ?? ''));
            $rows = [
                [$ar ? 'الطالب' : 'Student', $pick($s->fullName)." ({$s->studentCode})"],
                [$ar ? 'المادة' : 'Subject', $subject === null ? '' : $pick($subject->name)],
                [$ar ? 'الدرجة' : 'Mark', $value],
                [$ar ? 'النسبة' : 'Percent', ($p = $two($r['percent'])) === null ? '—' : $p.'%'],
                [$ar ? 'الترتيب' : 'Rank', $r['classRank'] === null ? '—' : $r['classRank'].' / '.$r['classSize']],
                [$ar ? 'متوسط الفصل' : 'Class average', ($c = $two($r['classAverage'])) === null ? '—' : $c.'%'],
            ];
            $body = '<h1>'.Html::esc($pick($title)).'</h1><table>';
            foreach ($rows as [$k, $v]) {
                $body .= '<tr><th>'.Html::esc($k).'</th><td>'.Html::esc($v).'</td></tr>';
            }
            $body .= '</table>';
            if ($m?->comment !== null) {
                $body .= '<p>'.Html::esc($m->comment).'</p>';
            }
            $css = 'h1{font-size:18pt} table{border-collapse:collapse;width:100%} th,td{border:0.3mm solid #555;padding:2mm 3mm;text-align:start} th{background:#eee;width:35%}';

            return $this->documents->renderPdf($this->documents->page($title['ar'], $ar ? 'ar' : 'en', $body, $css, pageNumbers: false));
        });
    }
}
