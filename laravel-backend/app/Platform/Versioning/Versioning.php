<?php

declare(strict_types=1);

namespace App\Platform\Versioning;

use App\Platform\Http\Problems\InvalidRequestProblem;
use App\Platform\Http\Problems\StaleVersionProblem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Optimistic concurrency with `If-Match` (Kotlin `Versioning`, 05 §7). The header carries
 * the version the client last read: `"3"`, `W/"3"` or `3`. It is optional, as in Kotlin
 * (`required = false`): absent, blank or `*` means "no check". Responses carry `ETag: "N"`.
 */
final class Versioning
{
    public const string HEADER = 'If-Match';

    /** Request attribute set by the `if-match` middleware. */
    public const string ATTRIBUTE = 'expectedVersion';

    /** Null when there is nothing to check; a malformed value is 400 `invalid-request`. */
    public static function parse(?string $ifMatch): ?int
    {
        if ($ifMatch === null || trim($ifMatch) === '' || trim($ifMatch) === '*') {
            return null;
        }
        $value = trim($ifMatch);
        if (str_starts_with($value, 'W/')) {
            $value = substr($value, 2);
        }
        $value = trim($value, '"');
        if (preg_match('/^[+-]?\d{1,19}$/', $value) !== 1 || ! is_int(filter_var($value, FILTER_VALIDATE_INT))) {
            throw new InvalidRequestProblem('If-Match must carry a version number');
        }

        return (int) $value;
    }

    /** The parsed `If-Match` of the request (also when the middleware did not run). */
    public static function expected(Request $request): ?int
    {
        if ($request->attributes->has(self::ATTRIBUTE)) {
            $version = $request->attributes->get(self::ATTRIBUTE);

            return is_int($version) ? $version : null;
        }

        return self::parse($request->headers->get(self::HEADER));
    }

    /** 412 `stale-version` when the client read another version than the stored one. */
    public static function check(int $current, ?int $expected): void
    {
        if ($expected !== null && $expected !== $current) {
            throw new StaleVersionProblem;
        }
    }

    public static function checkModel(Model $model, ?int $expected, string $column = 'version'): void
    {
        $current = $model->getAttribute($column);
        self::check(is_numeric($current) ? (int) $current : 0, $expected);
    }

    /**
     * Compare-and-set update for query-builder code: `where version = expected`, version + 1.
     * Throws 412 when no row matched (changed or removed meanwhile). Returns the new version.
     *
     * @param  array<string, mixed>  $values
     */
    public static function update(Builder $query, int $expected, array $values, string $column = 'version'): int
    {
        $affected = $query->where($column, $expected)->update([...$values, $column => $expected + 1]);
        if ($affected !== 1) {
            throw new StaleVersionProblem;
        }

        return $expected + 1;
    }

    public static function etag(int $version): string
    {
        return '"'.$version.'"';
    }

    /**
     * @template T of Response
     *
     * @param  T  $response
     * @return T
     */
    public static function withEtag(Response $response, int $version): Response
    {
        $response->headers->set('ETag', self::etag($version));

        return $response;
    }
}
