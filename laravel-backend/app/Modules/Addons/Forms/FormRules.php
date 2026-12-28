<?php

declare(strict_types=1);

namespace App\Modules\Addons\Forms;

use App\Platform\Http\Problems\DomainProblem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Checks a form's fields and the answers to it (Kotlin `FormRules`); keeps known fields only.
 *
 * @phpstan-type Field array{key: string, type: string, label: array<string, string|null>, required: bool, options: list<array<string, string|null>>, weightKey: string|null}
 */
final class FormRules
{
    public const array TYPES = ['TEXT', 'TEXTAREA', 'NUMBER', 'DATE', 'SINGLE', 'MULTI', 'RATING', 'LIKERT', 'FILE'];

    /** @param  list<Field>  $fields */
    public static function checkFields(array $fields): void
    {
        if ($fields === [] || count($fields) > 100) {
            throw new DomainProblem('fields-required', 'A form has 1 to 100 fields');
        }
        $keys = array_column($fields, 'key');
        if (array_any($keys, static fn (string $k): bool => preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,39}$/', $k) !== 1) || count(array_unique($keys)) !== count($keys)) {
            throw new DomainProblem('invalid-field-key', 'Each field needs its own key');
        }
        foreach ($fields as $f) {
            if (! in_array($f['type'], self::TYPES, true)) {
                throw new DomainProblem('invalid-field-type', "Unknown field type {$f['type']}");
            }
            if (in_array($f['type'], ['SINGLE', 'MULTI'], true) && count($f['options']) < 2) {
                throw new DomainProblem('options-required', 'A choice needs at least two options', ['field' => $f['key']]);
            }
        }
    }

    /**
     * @param  list<Field>  $fields
     * @param  array<string, mixed>  $answers
     * @return array<string, mixed>
     */
    public static function check(array $fields, array $answers): array
    {
        $out = [];
        foreach ($fields as $f) {
            $v = $answers[$f['key']] ?? null;
            if ($v === '' || $v === []) {
                $v = null;
            }
            if ($v === null) {
                if ($f['required']) {
                    self::bad($f, 'required', 'Answer every required question');
                }

                continue;
            }
            $out[$f['key']] = match ($f['type']) {
                'TEXT' => self::text($f, $v, 500),
                'TEXTAREA' => self::text($f, $v, 5000),
                'NUMBER' => (is_int($v) || is_float($v)) && is_finite((float) $v) ? (float) $v : self::bad($f, 'invalid-answer', 'Enter a number'),
                'DATE' => self::date($v) ?? self::bad($f, 'invalid-answer', 'Enter a date'),
                // Choices are stored by position, so the answer survives a different language.
                'SINGLE' => self::index($v, count($f['options'])) ?? self::bad($f, 'invalid-answer', 'Choose one of the options'),
                'MULTI' => self::multi($f, $v),
                'RATING', 'LIKERT' => ($i = self::index($v, 6)) !== null && $i >= 1 ? $i : self::bad($f, 'invalid-answer', 'Choose 1 to 5'),
                default => is_string($v) && Str::isUuid($v) ? strtolower($v) : self::bad($f, 'invalid-answer', 'Attach a file'),
            };
        }

        return $out;
    }

    /**
     * @param  Field  $f
     * @return list<int>
     */
    private static function multi(array $f, mixed $v): array
    {
        if (! is_array($v) || ! array_is_list($v)) {
            self::bad($f, 'invalid-answer', 'Choose from the options');
        }
        $out = array_map(static fn (mixed $i): int => self::index($i, count($f['options'])) ?? self::bad($f, 'invalid-answer', 'Choose from the options'), $v);
        $out = array_values(array_unique($out));
        sort($out);

        return $out;
    }

    /** @param  Field  $f */
    private static function text(array $f, mixed $v, int $max): string
    {
        $t = is_string($v) ? trim($v) : null;

        return $t !== null && mb_strlen($t) <= $max ? $t : self::bad($f, 'invalid-answer', 'The answer is too long');
    }

    private static function date(mixed $v): ?string
    {
        if (! is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1) {
            return null;
        }
        try {
            $d = CarbonImmutable::createFromFormat('!Y-m-d', $v, 'UTC');
        } catch (Throwable) {
            return null;
        }

        return $d !== null && $d->format('Y-m-d') === $v ? $v : null;
    }

    private static function index(mixed $v, int $size): ?int
    {
        if (is_float($v) && $v === floor($v)) {
            $v = (int) $v;
        }

        return is_int($v) && $v >= 0 && $v < $size ? $v : null;
    }

    /** @param  Field  $f */
    private static function bad(array $f, string $code, string $message): never
    {
        throw new DomainProblem($code, $message, ['field' => $f['key']]);
    }
}
