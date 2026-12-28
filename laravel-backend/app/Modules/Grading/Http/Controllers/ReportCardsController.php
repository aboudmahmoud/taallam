<?php

declare(strict_types=1);

namespace App\Modules\Grading\Http\Controllers;

use App\Modules\Grading\Cards\ReportCardService;
use App\Modules\Grading\Cards\ResultPapers;
use App\Platform\Http\Binding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Exam result papers, report cards and transcripts (M17, Kotlin `GradingController`). */
final readonly class ReportCardsController
{
    private const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(private ReportCardService $cards, private ResultPapers $papers) {}

    public function paper(Request $request, string $assessmentId, string $studentId): Response
    {
        $lang = $request->query('lang');

        return self::pdf($this->papers->examResult(self::id($assessmentId), self::id($studentId), is_string($lang) ? $lang : 'ar'), "result-{$assessmentId}.pdf");
    }

    public function generate(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        $job = $this->cards->generate([
            'gradingPeriodId' => self::id($b['gradingPeriodId'] ?? null), 'classIds' => self::ids($b['classIds'] ?? []), 'studentIds' => self::ids($b['studentIds'] ?? []),
            'locale' => Binding::optionalString($b['locale'] ?? null) ?? 'ar', 'releaseAt' => Binding::optionalInstant($b['releaseAt'] ?? null),
        ]);

        return response()->json($job, 202, [], self::JSON);
    }

    public function list(Request $request): JsonResponse
    {
        $student = $request->query('studentId');

        return response()->json($this->cards->list($student === null ? null : self::id($student)), 200, [], self::JSON);
    }

    public function print(Request $request): Response
    {
        $classId = self::id($request->query('classId'));
        $print = $this->cards->classPrint(self::id($request->query('gradingPeriodId')), $classId);

        return response($print['pdf'], 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => "inline; filename=\"report-cards-{$classId}.pdf\"",
            'X-Report-Cards' => (string) $print['cards'], 'X-Missing-Students' => implode(',', $print['missing']),
        ]);
    }

    public function transcript(string $studentId): Response
    {
        return self::pdf($this->cards->transcript(self::id($studentId)), 'transcript.pdf');
    }

    private static function pdf(string $bytes, string $name): Response
    {
        return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "attachment; filename=\"{$name}\""]);
    }

    /** @return list<string> */
    private static function ids(mixed $v): array
    {
        return array_map(self::id(...), Binding::list($v));
    }

    private static function id(mixed $v): string
    {
        return strtolower(Binding::uuid($v));
    }
}
