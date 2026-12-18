<?php

declare(strict_types=1);

namespace App\Platform\Http\Pagination;

use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * `cursor` and `limit` of a list request (05 §6). As in Kotlin, `limit` defaults to 50
 * and is clamped into 1–200 (`coerceIn(1, 200)`); a non-integer `limit` is a 400, as
 * Spring's type conversion failure.
 */
final readonly class PageRequest
{
    public const int DEFAULT_LIMIT = 50;

    public const int MAX_LIMIT = 200;

    public function __construct(public ?string $cursor = null, public int $limit = self::DEFAULT_LIMIT) {}

    public static function fromRequest(Request $request, int $default = self::DEFAULT_LIMIT): self
    {
        $cursor = $request->query('cursor');
        $limit = $request->query('limit');

        if ($limit === null || $limit === '') {
            $size = $default;
        } elseif (is_string($limit) && preg_match('/^[+-]?\d{1,10}$/', $limit) === 1) {
            $size = (int) $limit;
        } else {
            $shown = is_string($limit) ? $limit : 'array';
            throw new BadRequestHttpException("Failed to convert 'limit' with value: '{$shown}'");
        }

        return new self(
            is_string($cursor) && $cursor !== '' ? $cursor : null,
            max(1, min(self::MAX_LIMIT, $size)),
        );
    }
}
