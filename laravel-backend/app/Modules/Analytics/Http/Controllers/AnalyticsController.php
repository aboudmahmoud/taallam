<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Http\Controllers;

use App\Modules\Analytics\Projections\AnalyticsRebuild;
use App\Modules\Analytics\Students\StudentAnalytics;
use App\Modules\Analytics\Subjects\SubjectAnalytics;
use App\Modules\Analytics\Support\AnalyticsExport;
use App\Modules\Analytics\Support\Period;
use App\Modules\Analytics\Support\Periods;
use App\Modules\Analytics\Teachers\TeacherEvaluations;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\MalformedBodyProblem;
use App\Platform\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** M27–M30 analytics endpoints (Kotlin `AnalyticsController`). */
final readonly class AnalyticsController
{
    private const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    private const string XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public function __construct(
        private AnalyticsRebuild $rebuild,
        private Periods $periods,
        private StudentAnalytics $students,
        private TeacherEvaluations $teachers,
        private SubjectAnalytics $subjects,
        private AnalyticsExport $export,
        private TenantContext $context,
    ) {}

    public function studentSubjects(Request $request, string $id): Response
    {
        $r = $this->students->subjects(Binding::uuid($id), $this->period($request));

        return $this->render($request, 'student-subjects', $r, fn (): array => [
            $this->t('مستوى الطالب في المواد', 'Student level by subject'),
            [$this->t('المادة', 'Subject'), $this->t('المستوى %', 'Level %'), $this->t('متوسط الفصل %', 'Class average %'), $this->t('الاتجاه', 'Direction')],
            array_map(fn (array $s): array => [$this->name($s['subjectName']), $s['percent'], $s['classAverage'], $s['direction']], $r['subjects']),
        ]);
    }

    public function mastery(Request $request, string $id): JsonResponse
    {
        return self::json($this->students->mastery(Binding::uuid($id), self::uuidParam($request, 'subjectId'), $this->period($request)));
    }

    public function engagement(Request $request, string $id): JsonResponse
    {
        return self::json($this->students->engagement(Binding::uuid($id), Binding::optionalDate(self::query($request, 'from')),
            Binding::optionalDate(self::query($request, 'to')), self::query($request, 'bucket')));
    }

    public function warnings(Request $request): JsonResponse
    {
        $open = self::query($request, 'open');
        if ($open !== null && ! in_array($open, ['true', 'false'], true)) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->students->warnings(self::uuidParam($request, 'classId'), self::uuidParam($request, 'studentId'), $open !== 'false'));
    }

    public function evaluation(Request $request, string $id): Response
    {
        $r = $this->teachers->evaluate(Binding::uuid($id), $this->period($request));
        $name = $r['teacherName'] === null ? '' : ' — '.$this->name($r['teacherName']);

        return $this->render($request, 'teacher-evaluation', $r, fn (): array => [
            $this->t('تقييم المعلم', 'Teacher evaluation').$name,
            [$this->t('المكوّن', 'Component'), $this->t('الدرجة', 'Score'), $this->t('القيمة', 'Value'), $this->t('الوحدة', 'Unit'), $this->t('الوزن', 'Weight')],
            [...array_map(static fn (array $c): array => [$c['key'], $c['score'], $c['raw'], $c['unit'], $r['weights'][$c['key']] ?? null], $r['components']),
                [$this->t('المجموع المرجّح', 'Composite'), $r['composite'], null, null, 100.0]],
        ]);
    }

    public function weights(): JsonResponse
    {
        return self::json($this->teachers->weights());
    }

    public function putWeights(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        $w = [];
        foreach (array_keys(TeacherEvaluations::DEFAULT_WEIGHTS) as $key) {
            $v = $b[$key] ?? null;
            if (! is_int($v) && ! is_float($v)) {
                throw new MalformedBodyProblem;
            }
            $w[$key] = (float) $v;
        }

        /** @var array{results: float, resultsTrend: float, coverage: float, punctuality: float, gradingTurnaround: float, surveys: float, observations: float} $w */
        return self::json($this->teachers->putWeights($w));
    }

    public function subject(Request $request): Response
    {
        $subject = self::uuidParam($request, 'subjectId') ?? throw new DomainProblem('subject-required', 'Choose the subject');
        $r = $this->subjects->subject($subject, self::uuidParam($request, 'classId'), self::uuidParam($request, 'teacherId'), $this->period($request));

        return $this->render($request, 'subject-analytics', $r, fn (): array => [
            $this->t('تحليل المادة', 'Subject analytics'),
            [$this->t('الفصل', 'Class'), $this->t('المعلم', 'Teacher'), $this->t('الطلاب', 'Students'), $this->t('المتوسط %', 'Average %'), $this->t('نسبة النجاح %', 'Pass rate %')],
            [...array_map(fn (array $c): array => [$c['classCode'], $c['teacherName'] === null ? null : $this->name($c['teacherName']), $c['students'], $c['average'], $c['passRate']], $r['byClass']),
                [$this->t('الإجمالي', 'Total'), null, $r['students'], $r['average'], $r['passRate']]],
        ]);
    }

    public function itemAnalysis(string $id): JsonResponse
    {
        return self::json($this->subjects->itemAnalysis(Binding::uuid($id)));
    }

    public function rebuild(): JsonResponse
    {
        $job = $this->rebuild->start();

        return response()->json($job, 202, [], self::JSON)->header('Location', "/api/v1/jobs/{$job->id}");
    }

    private function period(Request $request): Period
    {
        return $this->periods->resolve(self::query($request, 'periodKind'), self::uuidParam($request, 'periodRef'),
            Binding::optionalDate(self::query($request, 'from')), Binding::optionalDate(self::query($request, 'to')));
    }

    /**
     * JSON, or the view's table as XLSX or PDF.
     *
     * @param  Closure(): array{0: string, 1: list<string>, 2: array<array<mixed>>}  $sheet
     */
    private function render(Request $request, string $name, mixed $data, Closure $sheet): Response
    {
        $format = strtoupper(self::query($request, 'format') ?? 'JSON');
        if ($format === 'JSON') {
            return self::json($data);
        }
        if (! in_array($format, ['XLSX', 'PDF'], true)) {
            throw new DomainProblem('unsupported-format', 'Format '.self::query($request, 'format').' is not available here');
        }
        [$title, $headers, $cells] = $sheet();
        $rows = array_values(array_map(static fn (array $r): array => array_values(array_map(
            static fn (mixed $v): string|int|float|null => is_string($v) || is_int($v) || is_float($v) ? $v : (is_bool($v) ? ($v ? 'true' : 'false') : null), $r)), $cells));
        $english = $this->english();
        [$bytes, $type, $ext] = $format === 'XLSX'
            ? [$this->export->xlsx($title, $headers, $rows, $english), self::XLSX, 'xlsx']
            : [$this->export->pdf($title, $headers, $rows, $english), 'application/pdf', 'pdf'];

        return response($bytes, 200, ['Content-Type' => $type, 'Content-Disposition' => "attachment; filename=\"{$name}.{$ext}\"", 'Cache-Control' => 'no-store']);
    }

    private function english(): bool
    {
        return str_starts_with($this->context->current()->locale ?? 'ar', 'en');
    }

    private function t(string $ar, string $en): string
    {
        return $this->english() ? $en : $ar;
    }

    /** @param array<string, string|null>|null $name */
    private function name(?array $name): ?string
    {
        return $name === null ? null : ($this->english() ? ($name['en'] ?? $name['ar'] ?? null) : ($name['ar'] ?? null));
    }

    private static function query(Request $request, string $name): ?string
    {
        $v = $request->query($name);

        return is_string($v) ? $v : null;
    }

    private static function uuidParam(Request $request, string $name): ?string
    {
        $v = self::query($request, $name);

        return $v === null ? null : Binding::uuid($v);
    }

    private static function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], self::JSON);
    }
}
