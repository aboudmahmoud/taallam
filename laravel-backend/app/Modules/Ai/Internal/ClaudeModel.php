<?php

declare(strict_types=1);

namespace App\Modules\Ai\Internal;

use Anthropic\Beta\Messages\BetaTextBlock;
use Anthropic\Client;
use Anthropic\Core\Exceptions\APIException;
use App\Modules\Ai\Api\AiAnswer;
use App\Modules\Ai\Api\AiModel;
use App\Modules\Ai\Api\AiRefused;
use App\Modules\Ai\Api\AiUnavailable;

/**
 * Claude through Anthropic's PHP SDK (Kotlin `ClaudeModel`), the answer constrained to the caller's JSON schema. A
 * declined request is retried server-side on the recommended fallback model (beta `server-side-fallback-2026-07-01`).
 */
final readonly class ClaudeModel implements AiModel
{
    public function __construct(private Client $client, private string $model) {}

    public function generate(string $instructions, string $prompt, array $schema): AiAnswer
    {
        try {
            $message = $this->client->beta->messages->create(
                maxTokens: 16000,
                messages: [['role' => 'user', 'content' => $prompt]],
                model: $this->model,
                fallbacks: 'default',
                outputConfig: ['effort' => 'high', 'format' => ['type' => 'json_schema', 'schema' => $schema]],
                system: $instructions,
                betas: ['server-side-fallback-2026-07-01'],
            );
        } catch (APIException $e) {
            throw new AiUnavailable('The AI service failed: '.$e->getMessage(), previous: $e);
        }
        if ($message->stopReason === 'refusal') {
            throw new AiRefused;
        }
        if ($message->stopReason === 'max_tokens') {
            throw new AiUnavailable('The answer was cut short');
        }
        $text = '';
        foreach ($message->content as $block) {
            if ($block instanceof BetaTextBlock) {
                $text .= $block->text;
            }
        }

        return new AiAnswer($text, $message->model, $message->usage->inputTokens, $message->usage->outputTokens);
    }
}
