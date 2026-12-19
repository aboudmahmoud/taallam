<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Http\Controllers;

use App\Modules\Assessment\Questions\WordQuestionImport;
use App\Platform\Http\Binding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Word import of questions and its template (Kotlin `AssessmentController`, R11.4); Excel goes through /imports. */
final readonly class QuestionImportController
{
    public function __construct(private WordQuestionImport $word) {}

    public function importWord(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        $report = $this->word->run(
            strtolower(Binding::uuid($b['fileId'] ?? null)), strtolower(Binding::uuid($b['subjectId'] ?? null)),
            ($g = Binding::optionalUuid($b['gradeNodeId'] ?? null)) === null ? null : strtolower($g), Binding::optionalBool($b['commit'] ?? null) ?? false,
        );

        return response()->json($report, 200, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    public function wordTemplate(): Response
    {
        return response(WordQuestionImport::template(), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => 'attachment; filename="taallam-questions-template.docx"',
        ]);
    }
}
