<?php

declare(strict_types=1);

namespace App\Modules\Ai;

use Anthropic\Client;
use App\Modules\Ai\Api\AiModel;
use App\Modules\Ai\Internal\ClaudeModel;
use Illuminate\Support\ServiceProvider;

/**
 * The AI module (Kotlin `AiConfig`): Claude when `taallam.ai.api_key` is set (TAALLAM_AI_API_KEY), or with
 * `taallam.ai.use_environment` whatever credentials the SDK finds in the environment; otherwise no model, and every
 * request answers ai-not-configured. Tests bind a fake AiModel.
 */
final class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AiApi::class);
        $key = trim((string) config('taallam.ai.api_key', ''));
        $fromEnvironment = (bool) config('taallam.ai.use_environment', false);
        if ($key !== '' || $fromEnvironment) {
            $model = (string) config('taallam.ai.model', 'claude-opus-5-5');
            $this->app->singleton(AiModel::class, static fn (): AiModel => new ClaudeModel($key !== '' ? new Client(apiKey: $key, requestOptions: ['timeout' => 480.0]) : new Client(requestOptions: ['timeout' => 480.0]), $model));
        }
    }
}
