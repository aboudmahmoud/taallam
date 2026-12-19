<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Questions;

use App\Platform\Jobs\JobOutcome;
use App\Platform\Jobs\JobProgress;
use App\Platform\Jobs\JobWork;

/**
 * The `AI_QUESTION_DRAFTS` job.
 *
 * @phpstan-import-type DraftBody from AiQuestionDrafts
 */
final readonly class AiDraftWork implements JobWork
{
    /** @param DraftBody $body */
    public function __construct(private array $body) {}

    public function run(JobProgress $progress): JobOutcome
    {
        return new JobOutcome(null, resolve(AiQuestionDrafts::class)->run($this->body, $progress->update(...)));
    }
}
