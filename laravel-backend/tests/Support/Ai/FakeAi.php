<?php

declare(strict_types=1);

namespace Tests\Support\Ai;

use App\Modules\Ai\Api\AiAnswer;
use App\Modules\Ai\Api\AiModel;

/** An AI provider for tests: answers `$answer` and records every prompt that would have left the server. */
final class FakeAi implements AiModel
{
    /** @var list<string> */
    public array $sent = [];

    public string $answer = '{"questions":[]}';

    public static function install(): self
    {
        $fake = new self;
        app()->instance(AiModel::class, $fake);

        return $fake;
    }

    public function generate(string $instructions, string $prompt, array $schema): AiAnswer
    {
        $this->sent[] = $prompt;

        return new AiAnswer($this->answer, 'fake-model', 100, 200);
    }
}
