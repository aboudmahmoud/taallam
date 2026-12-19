<?php

declare(strict_types=1);

namespace App\Modules\Ai;

use App\Modules\Ai\Api\AiAnswer;
use App\Modules\Ai\Api\AiRequest;
use App\Modules\Ai\Internal\AiService;

/**
 * Text generation for other modules (Kotlin `AiApi`). Nothing is sent unless the server has a provider, the institution
 * accepted the data processing terms and the day's limit is not used up; phone numbers, e-mails and national IDs are
 * removed first.
 */
final readonly class AiApi
{
    public function __construct(private AiService $service) {}

    /** Throws ai-not-configured, ai-agreement-required or ai-daily-limit. */
    public function requireAvailable(): void
    {
        $this->service->requireAvailable();
    }

    /** Calls the model; takes up to some minutes, so call it from a job, in the tenant's context. */
    public function generate(AiRequest $request): AiAnswer
    {
        return $this->service->generate($request);
    }
}
