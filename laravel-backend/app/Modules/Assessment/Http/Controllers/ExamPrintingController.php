<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Http\Controllers;

use App\Modules\Assessment\Printing\ExamPrinting;
use App\Platform\Http\Binding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Exam printing (Kotlin `AssessmentController`, M13).
 *
 * @phpstan-import-type PrintRequest from ExamPrinting
 */
final readonly class ExamPrintingController
{
    public function __construct(private ExamPrinting $printing) {}

    public function print(Request $request, string $id): JsonResponse
    {
        $job = $this->printing->start(strtolower(Binding::uuid($id)), self::request(Binding::object($request->json()->all())));

        return response()->json($job, 202)->header('Location', "/api/v1/jobs/{$job->id}");
    }

    public function seating(Request $request, string $id): JsonResponse
    {
        return response()->json(
            $this->printing->seating(strtolower(Binding::uuid($id)), self::request(Binding::object($request->json()->all()))),
            200, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );
    }

    /**
     * The Kotlin `PrintRequest` with its defaults.
     *
     * @param  array<string, mixed>  $b
     * @return PrintRequest
     */
    private static function request(array $b): array
    {
        $ids = static fn (mixed $v): array => array_map(static fn (mixed $x): string => strtolower(Binding::uuid($x)), Binding::list($v ?? []));
        $format = $b['format'] ?? null;

        return [
            'document' => Binding::enum($b['document'] ?? null, ExamPrinting::DOCUMENTS), 'format' => $format === null ? 'PDF' : Binding::enum($format, ExamPrinting::FORMATS),
            'variants' => array_map(Binding::string(...), Binding::list($b['variants'] ?? [])), 'classIds' => $ids($b['classIds'] ?? null), 'roomIds' => $ids($b['roomIds'] ?? null),
            'mixClasses' => Binding::optionalBool($b['mixClasses'] ?? null) ?? false, 'blankSheets' => Binding::optionalInt($b['blankSheets'] ?? null) ?? 0,
        ];
    }
}
