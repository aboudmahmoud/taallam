<?php

declare(strict_types=1);

namespace App\Platform\Http\Middleware;

use App\Platform\Http\Problems\MalformedBodyProblem;
use Closure;
use Illuminate\Http\Request;
use JsonException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Laravel silently reads an unparsable JSON body as empty input; Kotlin answers
 * 400 `malformed-body` (Jackson `HttpMessageNotReadableException`). This middleware
 * restores that: a JSON body (`application/json`, `application/merge-patch+json`, any
 * `+json`) must decode, and to an object or an array, never a bare scalar or `null`.
 */
final class RejectMalformedJson
{
    public function handle(Request $request, Closure $next): Response
    {
        if (self::isJson($request)) {
            $body = $request->getContent();
            if (trim($body) !== '') {
                try {
                    $decoded = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    throw new MalformedBodyProblem;
                }
                if (! is_array($decoded) && ! is_object($decoded)) {
                    throw new MalformedBodyProblem;
                }
            }
        }

        return $next($request);
    }

    private static function isJson(Request $request): bool
    {
        $type = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type', ''))[0]));

        return $type === 'application/json' || str_ends_with($type, '+json');
    }
}
