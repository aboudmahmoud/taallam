<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Http\Controllers;

use App\Modules\Assessment\Questions\AiQuestionDrafts;
use App\Modules\Assessment\Questions\QuestionRules;
use App\Platform\Http\Binding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** AI question drafts (Kotlin `AiDraftController`). */
final readonly class AiDraftController
{
    public function __construct(private AiQuestionDrafts $drafts) {}

    public function generate(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        $job = $this->drafts->start([
            'lessonId' => strtolower(Binding::uuid($b['lessonId'] ?? null)),
            'objectiveIds' => array_map(static fn (mixed $x): string => strtolower(Binding::uuid($x)), Binding::list($b['objectiveIds'] ?? [])),
            'types' => array_map(static fn (mixed $x): string => Binding::enum($x, QuestionRules::TYPES), Binding::list($b['types'] ?? [])),
            'difficulty' => Binding::optionalInt($b['difficulty'] ?? null), 'count' => Binding::int($b['count'] ?? null),
            'language' => Binding::optionalString($b['language'] ?? null) ?? 'ar',
        ]);

        return response()->json($job, 202)->header('Location', "/api/v1/jobs/{$job->id}");
    }
}
