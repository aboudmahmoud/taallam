<?php

declare(strict_types=1);

namespace App\Platform\Http\Pagination;

use App\Platform\Http\Problems\DomainProblem;
use JsonException;

/**
 * The opaque cursor of normal list endpoints (05 §6): base64url (no padding) of
 * `{"k":[…]}`, the sort-key values of the last item returned. Clients never look inside.
 *
 * Kotlin list cursors had per-module formats; a cursor that does not decode, or does not
 * match the list's sort keys, is 422 `invalid-cursor` and the client restarts the list.
 * Sync cursors (`s:{seq}`, `t:{seq}:{hash}`) are not this class: they keep their exact format.
 */
final class Cursor
{
    /** @param list<string|int|float|bool> $values */
    public static function encode(array $values): string
    {
        return rtrim(strtr(base64_encode(json_encode(['k' => $values], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
    }

    /** @return list<string|int|float|bool> */
    public static function decode(string $cursor, int $keys): array
    {
        if ($cursor === '' || strlen($cursor) > 2048 || preg_match('/^[A-Za-z0-9_-]+$/', $cursor) !== 1) {
            throw self::invalid();
        }
        $json = base64_decode(strtr($cursor, '-_', '+/'), true);
        if ($json === false) {
            throw self::invalid();
        }
        try {
            $data = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw self::invalid();
        }
        if (! is_array($data) || ! isset($data['k']) || ! is_array($data['k']) || ! array_is_list($data['k']) || count($data['k']) !== $keys) {
            throw self::invalid();
        }
        $values = [];
        foreach ($data['k'] as $value) {
            if (! is_string($value) && ! is_int($value) && ! is_float($value) && ! is_bool($value)) {
                throw self::invalid();
            }
            $values[] = $value;
        }

        return $values;
    }

    public static function invalid(): DomainProblem
    {
        return new DomainProblem('invalid-cursor', 'The cursor is not valid');
    }
}
