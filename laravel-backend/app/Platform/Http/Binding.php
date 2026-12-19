<?php

declare(strict_types=1);

namespace App\Platform\Http;

use App\Platform\Http\Problems\MalformedBodyProblem;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Jackson-style binding of request bodies to Kotlin data classes that carry no Bean Validation
 * annotations: a missing non-null property, a value of the wrong type or a constructor `require`
 * that fails are all 400 `malformed-body`, never 422.
 */
final class Binding
{
    /**
     * Kotlin `LocalizedText(ar, en?)` from JSON: `ar` is required and not blank.
     *
     * @return array{ar: string, en: string|null}
     */
    public static function text(mixed $value): array
    {
        if (! is_array($value) || ! is_string($value['ar'] ?? null) || trim($value['ar']) === '') {
            throw new MalformedBodyProblem;
        }
        $en = $value['en'] ?? null;
        if ($en !== null && ! is_string($en)) {
            throw new MalformedBodyProblem;
        }

        return ['ar' => $value['ar'], 'en' => $en];
    }

    /**
     * As {@see text()}, or null when absent.
     *
     * @return array{ar: string, en: string|null}|null
     */
    public static function optionalText(mixed $value): ?array
    {
        return $value === null ? null : self::text($value);
    }

    /**
     * The stored form (`LocalizedText.toMap()`): `en` only when present.
     *
     * @param  array{ar: string, en: string|null}  $text
     * @return array<string, string>
     */
    public static function store(array $text): array
    {
        return $text['en'] === null ? ['ar' => $text['ar']] : ['ar' => $text['ar'], 'en' => $text['en']];
    }

    /**
     * The JSON form of a stored text (Jackson writes `en: null`).
     *
     * @param  array<array-key, mixed>|null  $stored
     * @return array{ar: string, en: string|null}|null
     */
    public static function show(?array $stored): ?array
    {
        if ($stored === null) {
            return null;
        }
        $ar = $stored['ar'] ?? $stored['en'] ?? '';
        $en = $stored['en'] ?? null;

        return ['ar' => is_string($ar) ? $ar : '', 'en' => is_string($en) ? $en : null];
    }

    /** `LocalDate` from `yyyy-MM-dd` (strict). */
    public static function date(mixed $value): CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            throw new MalformedBodyProblem;
        }
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC');
        } catch (Throwable) {
            throw new MalformedBodyProblem;
        }
        if (! $date instanceof CarbonImmutable || $date->format('Y-m-d') !== $value) {
            throw new MalformedBodyProblem;
        }

        return $date;
    }

    public static function optionalDate(mixed $value): ?CarbonImmutable
    {
        return $value === null ? null : self::date($value);
    }

    /** An ISO-8601 instant with `Z` or an offset (Jackson `Instant`), in UTC. */
    public static function instant(mixed $value): CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,9})?)?(Z|[+-]\d{2}:\d{2})$/', $value) !== 1) {
            throw new MalformedBodyProblem;
        }
        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            throw new MalformedBodyProblem;
        }
    }

    public static function optionalInstant(mixed $value): ?CarbonImmutable
    {
        return $value === null ? null : self::instant($value);
    }

    /** A UUID, lower-cased. */
    public static function uuid(mixed $value): string
    {
        if (! is_string($value) || preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $value) !== 1) {
            throw new MalformedBodyProblem;
        }

        return strtolower($value);
    }

    public static function optionalUuid(mixed $value): ?string
    {
        return $value === null ? null : self::uuid($value);
    }

    public static function int(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d{1,10}$/', $value) === 1) {
            return (int) $value;
        }
        throw new MalformedBodyProblem;
    }

    public static function optionalInt(mixed $value): ?int
    {
        return $value === null ? null : self::int($value);
    }

    public static function string(mixed $value): string
    {
        if (! is_string($value)) {
            throw new MalformedBodyProblem;
        }

        return $value;
    }

    public static function optionalString(mixed $value): ?string
    {
        return $value === null ? null : self::string($value);
    }

    public static function bool(mixed $value): bool
    {
        if (! is_bool($value)) {
            throw new MalformedBodyProblem;
        }

        return $value;
    }

    public static function optionalBool(mixed $value): ?bool
    {
        return $value === null ? null : self::bool($value);
    }

    /**
     * An enum constant by name.
     *
     * @param  list<string>  $names
     */
    public static function enum(mixed $value, array $names): string
    {
        if (! is_string($value) || ! in_array($value, $names, true)) {
            throw new MalformedBodyProblem;
        }

        return $value;
    }

    /**
     * A JSON object.
     *
     * @return array<string, mixed>
     */
    public static function object(mixed $value): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new MalformedBodyProblem;
        }

        return $value;
    }

    /**
     * A JSON array.
     *
     * @return list<mixed>
     */
    public static function list(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new MalformedBodyProblem;
        }

        return $value;
    }
}
