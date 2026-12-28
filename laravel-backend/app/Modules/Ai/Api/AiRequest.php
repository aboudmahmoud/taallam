<?php

declare(strict_types=1);

namespace App\Modules\Ai\Api;

/**
 * A request for text in a fixed JSON shape (Kotlin `AiRequest`). `prompt` must hold teaching material only, never anything
 * about a person (C6). `schema` is the JSON Schema of the answer: every object lists all its properties as required and
 * has additionalProperties false.
 */
final readonly class AiRequest
{
    /** @param array<string, mixed> $schema */
    public function __construct(public string $purpose, public string $instructions, public string $prompt, public array $schema) {}
}
