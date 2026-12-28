<?php

declare(strict_types=1);

use Anthropic\Client;
use App\Modules\Ai\Api\AiRefused;
use App\Modules\Ai\Api\AiUnavailable;
use App\Modules\Ai\Internal\ClaudeModel;
use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/*
| The Claude adapter through Anthropic's SDK with a captured transport: the request it would send and how it reads the
| answer. Nothing leaves the machine; the key is a dummy.
*/

/** @param array<string, mixed> $body */
function claudeWith(array $body, int $status = 200): array
{
    $transport = new class($body, $status) implements ClientInterface
    {
        /** @var list<RequestInterface> */
        public array $requests = [];

        /** @param array<string, mixed> $body */
        public function __construct(private readonly array $body, private readonly int $status) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->requests[] = $request;

            return new Response($this->status, ['Content-Type' => 'application/json', 'request-id' => 'req_test'], (string) json_encode($this->body));
        }
    };
    $client = new Client(apiKey: 'test-key-not-real', requestOptions: ['transporter' => $transport, 'maxRetries' => 0]);

    return [new ClaudeModel($client, 'claude-opus-5-5'), $transport];
}

/** @return array<string, mixed> */
function claudeMessage(string $stopReason, string $text): array
{
    return [
        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'stop_reason' => $stopReason, 'stop_sequence' => null,
        'content' => [['type' => 'text', 'text' => $text]], 'usage' => ['input_tokens' => 120, 'output_tokens' => 45],
    ];
}

it('asks Claude for JSON in the given schema and reads the answer', function (): void {
    [$model, $transport] = claudeWith(claudeMessage('end_turn', '{"questions":[]}'));
    $schema = ['type' => 'object', 'properties' => ['questions' => ['type' => 'array', 'items' => ['type' => 'string']]], 'required' => ['questions'], 'additionalProperties' => false];
    $answer = $model->generate('Write questions.', 'Lesson: الجمع', $schema);

    expect([$answer->json, $answer->model, $answer->inputTokens, $answer->outputTokens])->toBe(['{"questions":[]}', 'claude-opus-5-5', 120, 45])
        ->and($transport->requests)->toHaveCount(1);
    $request = $transport->requests[0];
    $sent = json_decode((string) $request->getBody(), true);
    expect((string) $request->getUri())->toEndWith('/v1/messages')
        ->and($request->getHeaderLine('anthropic-beta'))->toContain('server-side-fallback-2026-07-01')
        ->and($request->getHeaderLine('Authorization'))->toBe('Bearer test-key-not-real')
        ->and($sent)->toMatchArray([
            'model' => 'claude-opus-5-5', 'max_tokens' => 16000, 'system' => 'Write questions.', 'fallbacks' => 'default',
            'messages' => [['role' => 'user', 'content' => 'Lesson: الجمع']],
            'output_config' => ['effort' => 'high', 'format' => ['type' => 'json_schema', 'schema' => $schema]],
        ]);
});

it('turns a refusal, a cut answer and a failed call into the module errors', function (): void {
    expect(fn () => claudeWith(claudeMessage('refusal', ''))[0]->generate('i', 'p', ['type' => 'object']))->toThrow(AiRefused::class)
        ->and(fn () => claudeWith(claudeMessage('max_tokens', '{"questions":['))[0]->generate('i', 'p', ['type' => 'object']))->toThrow(AiUnavailable::class)
        ->and(fn () => claudeWith(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], 529)[0]->generate('i', 'p', ['type' => 'object']))->toThrow(AiUnavailable::class);
});
