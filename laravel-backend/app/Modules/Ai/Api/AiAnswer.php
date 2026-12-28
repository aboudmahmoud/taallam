<?php

declare(strict_types=1);

namespace App\Modules\Ai\Api;

/** The model's answer: `json` follows the request's schema. */
final readonly class AiAnswer
{
    public function __construct(public string $json, public string $model, public int $inputTokens, public int $outputTokens) {}
}
