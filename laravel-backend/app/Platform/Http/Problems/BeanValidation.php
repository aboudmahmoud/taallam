<?php

declare(strict_types=1);

namespace App\Platform\Http\Problems;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator as ConcreteValidator;

/**
 * Turns Laravel validation failures into the Kotlin error shape (05 §5):
 * `errors: [{field, code, message}]` with Bean Validation codes and default
 * Hibernate Validator messages, field paths like `items[0].name`.
 *
 * Failures that Kotlin can never report as `validation-failed` are told apart:
 * a value of the wrong type (string for a number, unknown enum constant, bad UUID …)
 * fails in Jackson before validation runs, which is a 400 `malformed-body`.
 * {@see self::isMalformed()} says when that is the case.
 *
 * Limit: a missing non-nullable Kotlin property without default is also a Jackson
 * failure (400); Laravel cannot know the Kotlin nullability, so `required` is always
 * reported as `NotBlank` / `NotNull` / `NotEmpty` (422).
 */
final class BeanValidation
{
    /** Rules that check the JSON type: Jackson rejects these before validation. */
    private const array TYPE_RULES = [
        'String', 'Integer', 'Numeric', 'Decimal', 'Boolean', 'Array', 'List',
        'Uuid', 'Ulid', 'Date', 'DateFormat', 'Enum', 'In', 'Json',
    ];

    private const array REQUIRED_RULES = [
        'Required', 'RequiredIf', 'RequiredUnless', 'RequiredWith', 'RequiredWithAll',
        'RequiredWithout', 'RequiredWithoutAll', 'RequiredIfAccepted', 'RequiredIfDeclined',
        'RequiredArrayKeys', 'Present', 'Filled',
    ];

    private const string INT_MAX = '2147483647';

    public static function isMalformed(Validator $validator): bool
    {
        foreach ($validator->failed() as $rules) {
            foreach (array_keys($rules) as $rule) {
                if (in_array($rule, self::TYPE_RULES, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<array{field: string, code: string, message: string}> */
    public static function errors(Validator $validator): array
    {
        $errors = [];
        $messages = $validator->errors();
        $allRules = $validator instanceof ConcreteValidator ? $validator->getRules() : [];

        foreach ($validator->failed() as $attribute => $failed) {
            $attribute = (string) $attribute;
            $declared = self::ruleNames($allRules[$attribute] ?? []);
            $laravelMessages = $messages->get($attribute);
            $index = 0;
            foreach ($failed as $rule => $parameters) {
                $rule = (string) $rule;
                /** @var list<string> $parameters */
                $parameters = array_values(array_map(strval(...), (array) $parameters));
                $fallback = $laravelMessages[$index] ?? $laravelMessages[0] ?? 'is invalid';
                [$code, $message] = self::translate($rule, $parameters, $declared, is_string($fallback) ? $fallback : 'is invalid');
                $errors[] = ['field' => self::fieldPath($attribute), 'code' => $code, 'message' => $message];
                $index++;
            }
        }

        return $errors;
    }

    /** `items.0.name` → `items[0].name` */
    public static function fieldPath(string $attribute): string
    {
        $path = '';
        foreach (explode('.', $attribute) as $segment) {
            if (ctype_digit($segment)) {
                $path .= "[{$segment}]";
            } else {
                $path .= ($path === '' ? '' : '.').$segment;
            }
        }

        return $path;
    }

    /**
     * @param  list<string>  $parameters
     * @param  list<string>  $declared  lower-case names of every rule on the attribute
     * @return array{string, string}
     */
    private static function translate(string $rule, array $parameters, array $declared, string $fallback): array
    {
        $numeric = array_intersect($declared, ['numeric', 'integer', 'decimal']) !== [];
        $p0 = $parameters[0] ?? '';

        if (in_array($rule, self::REQUIRED_RULES, true)) {
            return match (true) {
                in_array('string', $declared, true) => ['NotBlank', 'must not be blank'],
                in_array('array', $declared, true), in_array('list', $declared, true) => ['NotEmpty', 'must not be empty'],
                default => ['NotNull', 'must not be null'],
            };
        }

        return match ($rule) {
            'Max' => $numeric ? ['Max', "must be less than or equal to {$p0}"] : self::size('0', $p0),
            'Min' => $numeric ? ['Min', "must be greater than or equal to {$p0}"] : self::size($p0, self::INT_MAX),
            'Between' => $numeric
                ? ['Min', "must be greater than or equal to {$p0}"]
                : self::size($p0, $parameters[1] ?? self::INT_MAX),
            'Size' => self::size($p0, $p0),
            'Regex' => ['Pattern', 'must match "'.self::regexBody($p0).'"'],
            'Email' => ['Email', 'must be a well-formed email address'],
            'Url' => ['URL', 'must be a valid URL'],
            'Gt' => $p0 === '0' ? ['Positive', 'must be greater than 0'] : ['DecimalMin', "must be greater than {$p0}"],
            'Gte' => $p0 === '0' ? ['PositiveOrZero', 'must be greater than or equal to 0'] : ['DecimalMin', "must be greater than or equal to {$p0}"],
            'Lt' => $p0 === '0' ? ['Negative', 'must be less than 0'] : ['DecimalMax', "must be less than {$p0}"],
            'Lte' => $p0 === '0' ? ['NegativeOrZero', 'must be less than or equal to 0'] : ['DecimalMax', "must be less than or equal to {$p0}"],
            'Before' => self::isNow($p0) ? ['Past', 'must be a past date'] : ['Before', $fallback],
            'BeforeOrEqual' => self::isNow($p0) ? ['PastOrPresent', 'must be a date in the past or in the present'] : ['BeforeOrEqual', $fallback],
            'After' => self::isNow($p0) ? ['Future', 'must be a future date'] : ['After', $fallback],
            'AfterOrEqual' => self::isNow($p0) ? ['FutureOrPresent', 'must be a date in the present or in the future'] : ['AfterOrEqual', $fallback],
            'Accepted' => ['AssertTrue', 'must be true'],
            'Declined' => ['AssertFalse', 'must be false'],
            default => [self::customCode($rule), $fallback],
        };
    }

    /** @return array{string, string} */
    private static function size(string $min, string $max): array
    {
        return ['Size', "size must be between {$min} and {$max}"];
    }

    private static function isNow(string $parameter): bool
    {
        return in_array(strtolower($parameter), ['today', 'now'], true);
    }

    /** `/^[a-z]+$/u` → `^[a-z]+$` */
    private static function regexBody(string $regex): string
    {
        if (strlen($regex) >= 2) {
            $delimiter = $regex[0];
            $end = strrpos($regex, $delimiter);
            if ($end !== false && $end > 0 && ! ctype_alnum($delimiter) && $delimiter !== '\\') {
                return substr($regex, 1, $end - 1);
            }
        }

        return $regex;
    }

    private static function customCode(string $rule): string
    {
        if (class_exists($rule) && is_subclass_of($rule, BeanConstraint::class)) {
            return $rule::beanCode();
        }

        return class_exists($rule) ? class_basename($rule) : $rule;
    }

    /**
     * @return list<string>
     */
    private static function ruleNames(mixed $rules): array
    {
        $names = [];
        foreach (is_array($rules) ? $rules : [$rules] as $rule) {
            if (is_string($rule)) {
                $names[] = Str::lower(Str::before($rule, ':'));
            }
        }

        return $names;
    }
}
