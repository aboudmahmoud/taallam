<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Exams;

use InvalidArgumentException;

/**
 * Builds variants A, B, C… (Kotlin `Variants`, R12.3). Variant A keeps the author's order of questions and options; the
 * others shuffle questions within each section (sections keep their order) and the options of choice questions, except
 * fixed ones. Matching answers and ordering items are shuffled on every variant, A included, since printing them in the
 * answer order would give the answer away. Each variant's seed is derived from the exam seed and its label.
 *
 * Inputs are arrays shaped like Kotlin's `VariantInput`; outputs like `GeneratedVariant` (`questions` are
 * `VariantQuestion`s, `key` are `KeyEntry`s), with the JSON field names the stored columns use.
 *
 * @phpstan-type VariantInput array{examQuestionId: string, sectionId: string, type: string, marks: string, optionCount?: int, fixedOptions?: list<int>, correctOptions?: list<int>, itemCount?: int, answer?: array<string, mixed>|null}
 * @phpstan-type VariantQuestion array{examQuestionId: string, number: int, options: list<int>, items: list<int>}
 * @phpstan-type KeyEntry array{number: int, examQuestionId: string, type: string, marks: string, correct: list<int>, sequence: list<int>, answer: array<string, mixed>|null}
 * @phpstan-type GeneratedVariant array{label: string, seed: int, questions: list<VariantQuestion>, key: list<KeyEntry>}
 */
final class Variants
{
    public const array LABELS = ['A', 'B', 'C', 'D', 'E', 'F'];

    private const int LABEL_MIX = 0x2545F4914F6CDD1D;

    public static function seedOf(int $examSeed, string $label): int
    {
        $index = array_search($label, self::LABELS, true);
        $n = $index === false ? 0 : $index + 1;

        return (new SplitMix64($examSeed ^ SplitMix64::mul($n, self::LABEL_MIX)))->next();
    }

    /**
     * @param  list<VariantInput>  $input
     * @return list<GeneratedVariant>
     */
    public static function generate(int $examSeed, int $count, array $input, bool $shuffleQuestions, bool $shuffleOptions): array
    {
        if ($count < 1 || $count > count(self::LABELS)) {
            throw new InvalidArgumentException('1 to 6 variants');
        }

        return array_map(
            static fn (string $label): array => self::build($label, self::seedOf($examSeed, $label), $input, $shuffleQuestions, $shuffleOptions),
            array_slice(self::LABELS, 0, $count),
        );
    }

    /**
     * @param  list<VariantInput>  $input
     * @return GeneratedVariant
     */
    public static function build(string $label, int $seed, array $input, bool $shuffleQuestions, bool $shuffleOptions): array
    {
        $rng = new SplitMix64($seed);
        $original = $label === self::LABELS[0];
        $bySection = [];
        foreach ($input as $q) {
            $bySection[$q['sectionId']][] = $q;
        }
        $ordered = [];
        foreach ($bySection as $qs) {
            foreach (! $original && $shuffleQuestions ? $rng->shuffled($qs) : $qs as $q) {
                $ordered[] = $q;
            }
        }
        $questions = [];
        $key = [];
        foreach ($ordered as $i => $q) {
            $number = $i + 1;
            $entry = ['number' => $number, 'examQuestionId' => $q['examQuestionId'], 'type' => $q['type'], 'marks' => $q['marks'], 'correct' => [], 'sequence' => [], 'answer' => null];
            switch ($q['type']) {
                case 'SINGLE_CHOICE':
                case 'MULTIPLE_CHOICE':
                    $n = $q['optionCount'] ?? 0;
                    $perm = ! $original && $shuffleOptions ? self::shuffleExcept($rng, $n, $q['fixedOptions'] ?? []) : self::range($n);
                    $questions[] = ['examQuestionId' => $q['examQuestionId'], 'number' => $number, 'options' => $perm, 'items' => []];
                    $correct = $q['correctOptions'] ?? [];
                    $entry['correct'] = array_values(array_filter(array_keys($perm), static fn (int $p): bool => in_array($perm[$p], $correct, true)));
                    break;
                case 'MATCHING':
                    // Left items keep their order; the right column is printed in $perm order.
                    $perm = $rng->shuffled(self::range($q['itemCount'] ?? 0));
                    $questions[] = ['examQuestionId' => $q['examQuestionId'], 'number' => $number, 'options' => [], 'items' => $perm];
                    $entry['sequence'] = array_map(static fn (int $left): int => (int) array_search($left, $perm, true), self::range($q['itemCount'] ?? 0));
                    break;
                case 'ORDERING':
                    $perm = self::shuffleNotIdentity($rng, $q['itemCount'] ?? 0);
                    $questions[] = ['examQuestionId' => $q['examQuestionId'], 'number' => $number, 'options' => [], 'items' => $perm];
                    $entry['sequence'] = array_map(static fn (int $c): int => (int) array_search($c, $perm, true), self::range($q['itemCount'] ?? 0));
                    break;
                default:
                    $questions[] = ['examQuestionId' => $q['examQuestionId'], 'number' => $number, 'options' => [], 'items' => []];
                    $entry['answer'] = $q['answer'] ?? null;
            }
            $key[] = $entry;
        }

        return ['label' => $label, 'seed' => $seed, 'questions' => $questions, 'key' => $key];
    }

    /** @return list<int> */
    private static function range(int $n): array
    {
        return $n <= 0 ? [] : range(0, $n - 1);
    }

    /**
     * @param  list<int>  $fixed
     * @return list<int>
     */
    private static function shuffleExcept(SplitMix64 $rng, int $n, array $fixed): array
    {
        $movable = array_values(array_filter(self::range($n), static fn (int $i): bool => ! in_array($i, $fixed, true)));
        $shuffled = $rng->shuffled($movable);
        $k = 0;
        $out = [];
        foreach (self::range($n) as $i) {
            $out[] = in_array($i, $fixed, true) ? $i : $shuffled[$k++];
        }

        return $out;
    }

    /**
     * A shuffle that does not print the items already in the right order (when there are at least two).
     *
     * @return list<int>
     */
    private static function shuffleNotIdentity(SplitMix64 $rng, int $n): array
    {
        $identity = self::range($n);
        if ($n < 2) {
            return $identity;
        }
        for ($i = 0; $i < 8; $i++) {
            $s = $rng->shuffled($identity);
            if ($s !== $identity) {
                return $s;
            }
        }

        return [...array_slice($identity, 1), $identity[0]];
    }
}
