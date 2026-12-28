<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Online;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Marks one response against the key of the attempt's variant (Kotlin `AutoGrader`). Keys use printed positions, so the
 * student's choices and the key share the numbering.
 * - single/multiple choice and true/false: full marks for exactly the right answer, otherwise zero;
 * - fill in the blanks and matching: marks shared equally between blanks or pairs;
 * - ordering: full marks only for the whole order;
 * - numeric: right within the tolerance;
 * - short answer: matched against the accepted answers when the author gave some, otherwise marked by a teacher;
 * - essay: marked by a teacher unless the response is empty.
 * An empty or malformed response scores zero. Returns the marks (scale 2), or null when a teacher has to mark it.
 */
final class AutoGrader
{
    /**
     * @param  array<string, mixed>  $key  an answer key entry: type, marks, correct, sequence, answer
     * @param  array<string, mixed>|null  $response
     */
    public static function grade(array $key, ?array $response): ?string
    {
        $full = BigDecimal::of(OnlineExamService::decimal($key['marks'] ?? 0));
        $zero = '0.00';
        if ($response === null || $response === []) {
            return $zero;
        }
        $answer = is_array($key['answer'] ?? null) ? $key['answer'] : [];
        $sequence = self::ints($key['sequence'] ?? []);
        $of = static fn (BigDecimal $m): string => (string) $m->toScale(2, RoundingMode::HalfUp);

        switch ($key['type'] ?? null) {
            case 'SINGLE_CHOICE':
            case 'MULTIPLE_CHOICE':
                if (! is_array($response['keys'] ?? null)) {
                    return $zero;
                }
                $chosen = [];
                foreach ($response['keys'] as $k) {
                    $n = self::intOf($k);
                    if ($n !== null) {
                        $chosen[$n] = true;
                    }
                }
                $chosen = array_keys($chosen);
                if ($key['type'] === 'SINGLE_CHOICE' && count($chosen) !== 1) {
                    return $zero;
                }
                $correct = array_values(array_unique(self::ints($key['correct'] ?? [])));
                sort($chosen);
                sort($correct);

                return $chosen === $correct ? $of($full) : $zero;
            case 'TRUE_FALSE':
                $v = $response['value'] ?? null;

                return is_bool($v) && $v === ($answer['value'] ?? null) ? $of($full) : $zero;
            case 'NUMERIC':
                $raw = $response['number'] ?? null;
                $n = is_int($raw) || is_float($raw) ? (float) $raw : (is_string($raw) && is_numeric(AnswerText::normalize($raw)) ? (float) AnswerText::normalize($raw) : null);
                $expected = self::number($answer['value'] ?? null);
                if ($n === null || $expected === null) {
                    return $zero;
                }

                return abs($n - $expected) <= (self::number($answer['tolerance'] ?? null) ?? 0.0) + 1e-9 ? $of($full) : $zero;
            case 'FILL_BLANK':
                $blanks = is_array($answer['blanks'] ?? null) ? array_values($answer['blanks']) : [];
                $given = $response['blanks'] ?? null;
                if ($blanks === [] || ! is_array($given)) {
                    return $zero;
                }
                $given = array_values($given);
                $right = 0;
                foreach ($blanks as $i => $alts) {
                    $g = $given[$i] ?? null;
                    if (AnswerText::matchesAny(is_string($g) ? $g : null, is_array($alts) ? $alts : [])) {
                        $right++;
                    }
                }

                return self::share($full, $right, count($blanks));
            case 'MATCHING':
                $pairs = $response['pairs'] ?? null;
                if ($sequence === [] || ! is_array($pairs)) {
                    return $zero;
                }
                $right = 0;
                foreach ($sequence as $left => $want) {
                    if (self::intOf($pairs[(string) $left] ?? null) === $want) {
                        $right++;
                    }
                }

                return self::share($full, $right, count($sequence));
            case 'ORDERING':
                $order = $response['order'] ?? null;
                if (! is_array($order)) {
                    return $zero;
                }

                return array_map(self::intOf(...), array_values($order)) === $sequence ? $of($full) : $zero;
            case 'SHORT_ANSWER':
                $text = is_string($response['text'] ?? null) ? trim($response['text']) : '';
                if ($text === '') {
                    return $zero;
                }
                $accepted = is_array($answer['accepted'] ?? null) ? $answer['accepted'] : [];
                if ($accepted === []) {
                    return null;
                }

                // A teacher can still award marks for an unlisted spelling through the essay-grade endpoint.
                return AnswerText::matchesAny($text, $accepted) ? $of($full) : $zero;
            default: // ESSAY
                $text = is_string($response['text'] ?? null) ? trim($response['text']) : '';
                $files = is_array($response['fileIds'] ?? null) ? $response['fileIds'] : [];

                return $text === '' && $files === [] ? $zero : null;
        }
    }

    private static function share(BigDecimal $full, int $right, int $of): string
    {
        return (string) ($right === $of ? $full->toScale(2, RoundingMode::HalfUp) : $full->multipliedBy($right)->dividedBy($of, 2, RoundingMode::HalfUp));
    }

    /** Kotlin `toString().toIntOrNull()` on a JSON value. */
    private static function intOf(mixed $v): ?int
    {
        return match (true) {
            is_int($v) => $v,
            is_string($v) && preg_match('/^[+-]?\d+$/', $v) === 1 => (int) $v,
            default => null,
        };
    }

    /** @return list<int> */
    private static function ints(mixed $v): array
    {
        return is_array($v) ? array_values(array_filter(array_map(self::intOf(...), $v), is_int(...))) : [];
    }

    private static function number(mixed $v): ?float
    {
        return is_int($v) || is_float($v) ? (float) $v : null;
    }
}
