<?php

declare(strict_types=1);

namespace App\Modules\Ai\Api;

/** The model behind the AI module (an adapter: Claude in production, a fake in tests). */
interface AiModel
{
    /**
     * @param  array<string, mixed>  $schema
     *
     * @throws AiUnavailable when the provider failed or could not be reached
     * @throws AiRefused when the model declined the request
     */
    public function generate(string $instructions, string $prompt, array $schema): AiAnswer;
}
