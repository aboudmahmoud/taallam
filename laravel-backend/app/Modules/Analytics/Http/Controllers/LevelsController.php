<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Http\Controllers;

use App\Modules\Analytics\Levels\LevelTables;
use App\Modules\Analytics\Support\AnalyticsExport;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The level tables, as JSON, a workbook or a printed page.
 *
 * @phpstan-import-type Table from LevelTables
 * @phpstan-import-type Row from LevelTables
 * @phpstan-import-type Cell from LevelTables
 */
final readonly class LevelsController
{
    private const array LEVELS = [
        'EXCELLENT' => ['ممتاز', 'Excellent'], 'VERY_GOOD' => ['جيد جدًا', 'Very good'], 'GOOD' => ['جيد', 'Good'], 'ACCEPTABLE' => ['مقبول', 'Acceptable'], 'WEAK' => ['ضعيف', 'Weak'],
    ];

    public function __construct(private LevelTables $tables, private AnalyticsExport $export, private TenantContext $context) {}

    public function studentSubjects(Request $request): Response
    {
        return $this->render($request, 'student-subject-levels', 'مستوى الطلاب في المواد', 'Student levels by subject', $this->tables->studentSubjects(
            self::id($request, 'classId'), self::id($request, 'studentId'), self::id($request, 'subjectId'), self::text($request, 'bucket'), ...self::range($request)));
    }

    public function studentAttendance(Request $request): Response
    {
        return $this->render($request, 'student-attendance-levels', 'مستوى حضور الطلاب', 'Student attendance levels', $this->tables->studentAttendance(
            self::id($request, 'classId'), self::id($request, 'studentId'), self::text($request, 'bucket'), ...self::range($request)));
    }

    public function teachers(Request $request): Response
    {
        return $this->render($request, 'teacher-levels', 'مستوى المدرسين', 'Teacher levels', $this->tables->teachers(self::id($request, 'branchId'), self::text($request, 'bucket'), ...self::range($request)));
    }

    /** @param Table $table */
    private function render(Request $request, string $file, string $ar, string $en, array $table): Response
    {
        $format = strtoupper(self::text($request, 'format') ?? 'JSON');
        if ($format === 'JSON') {
            return response()->json($table, 200, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        }
        if (! in_array($format, ['XLSX', 'PDF'], true)) {
            throw new DomainProblem('unsupported-format', "Format {$format} is not available here");
        }
        $english = str_starts_with($this->context->current()->locale ?? 'ar', 'en');
        $t = static fn (string $ar, string $en): string => $english ? $en : $ar;
        $level = static fn (?string $l): string => $l === null ? '—' : self::LEVELS[$l][$english ? 1 : 0];
        $headers = [$t('الاسم', 'Name')];
        foreach ($table['periods'] as $p) {
            $headers[] = $table['bucket'] === 'WEEK' ? substr($p['startsOn'], 8, 2).'/'.substr($p['startsOn'], 5, 2) : substr($p['startsOn'], 0, 7);
        }
        array_push($headers, $t('الإجمالي %', 'Overall %'), $t('المستوى', 'Level'));
        $rows = [];
        foreach ([...$table['rows'], $table['average']] as $i => $r) {
            $row = [$i === count($table['rows']) ? $t('المتوسط', 'Average') : ($english ? ($r['name']['en'] ?? $r['name']['ar'] ?? null) : ($r['name']['ar'] ?? null))];
            foreach ($r['cells'] as $c) {
                $row[] = $c['percent'];
            }
            array_push($row, $r['overall']['percent'], $level($r['overall']['level']));
            $rows[] = $row;
        }
        [$bytes, $type, $ext] = $format === 'XLSX'
            ? [$this->export->xlsx($t($ar, $en), $headers, $rows, $english), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xlsx']
            : [$this->export->pdf($t($ar, $en), $headers, $rows, $english), 'application/pdf', 'pdf'];

        return response($bytes, 200, ['Content-Type' => $type, 'Content-Disposition' => "attachment; filename=\"{$file}.{$ext}\"", 'Cache-Control' => 'no-store']);
    }

    /** @return array{0: CarbonImmutable|null, 1: CarbonImmutable|null} */
    private static function range(Request $request): array
    {
        return [Binding::optionalDate(self::text($request, 'from')), Binding::optionalDate(self::text($request, 'to'))];
    }

    private static function text(Request $request, string $name): ?string
    {
        $v = $request->query($name);

        return is_string($v) && $v !== '' ? $v : null;
    }

    private static function id(Request $request, string $name): ?string
    {
        $v = self::text($request, $name);

        return $v === null ? null : Binding::uuid($v);
    }
}
