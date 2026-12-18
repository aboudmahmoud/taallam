<?php

declare(strict_types=1);

namespace App\Platform\Http\Problems;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An RFC 9457 problem as the Kotlin `ProblemHandler` writes it:
 * `type`, `title` (reason phrase), `status`, `detail`, `instance` (request path),
 * then `code`, `requestId` and any extra members, in that order.
 *
 * A problem without a code is a framework error (unknown route, 405 …): `type` is
 * `about:blank` and there is no `code`, as with Spring's own error bodies.
 */
final readonly class Problem
{
    public const string CONTENT_TYPE = 'application/problem+json';

    public const string TYPE_BASE = 'https://taallam.app/problems/';

    /**
     * @param  array<string, mixed>  $properties
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public int $status,
        public ?string $code,
        public string $detail,
        public array $properties = [],
        public array $headers = [],
    ) {}

    public static function reasonPhrase(int $status): string
    {
        return Response::$statusTexts[$status] ?? 'Unknown Status';
    }

    /** @return array<string, mixed> */
    public function body(?string $instance, ?string $requestId): array
    {
        $body = [
            'type' => $this->code === null ? 'about:blank' : self::TYPE_BASE.$this->code,
            'title' => self::reasonPhrase($this->status),
            'status' => $this->status,
            'detail' => $this->detail,
        ];
        if ($instance !== null) {
            $body['instance'] = $instance;
        }
        if ($this->code !== null) {
            $body['code'] = $this->code;
        }
        if ($requestId !== null) {
            $body['requestId'] = $requestId;
        }

        // Extra members never overwrite the standard ones.
        return $body + $this->properties;
    }

    public function toResponse(Request $request, ?string $requestId): JsonResponse
    {
        $instance = $request->getBaseUrl().$request->getPathInfo();
        $headers = ['Content-Type' => self::CONTENT_TYPE] + $this->headers;
        if ($requestId !== null) {
            $headers['X-Request-Id'] = $requestId;
        }

        return new JsonResponse(
            $this->body($instance, $requestId),
            $this->status,
            $headers,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );
    }
}
