<?php

declare(strict_types=1);

use App\Modules\Assessment\Exams\SplitMix64;
use App\Modules\Assessment\Exams\Variants;
use Illuminate\Support\Str;

/*
| AT-6.1 (Kotlin VariantsPropertyTest): over 1,000 seeds, every variant's answer key matches its own permutation, and
| SplitMix64 gives the reference sequence (so variants rebuild bit for bit from their stored seeds).
*/

/**
 * A 20-question exam: 12 single choice (one with a fixed last option), 2 multiple choice, 2 matching, 2 ordering, 2 numeric.
 *
 * @return list<array<string, mixed>>
 */
function variantExam(int $seed): array
{
    $rng = new SplitMix64($seed ^ 0x5DEECE66D);
    $a = (string) Str::uuid7();
    $b = (string) Str::uuid7();
    $list = [];
    for ($i = 0; $i < 12; $i++) {
        $n = 3 + $rng->nextInt(4);
        $list[] = ['examQuestionId' => (string) Str::uuid7(), 'sectionId' => $a, 'type' => 'SINGLE_CHOICE', 'marks' => '1', 'optionCount' => $n,
            'fixedOptions' => $i === 0 ? [$n - 1] : [], 'correctOptions' => [$rng->nextInt($n)]];
    }
    for ($i = 0; $i < 2; $i++) {
        $list[] = ['examQuestionId' => (string) Str::uuid7(), 'sectionId' => $a, 'type' => 'MULTIPLE_CHOICE', 'marks' => '2', 'optionCount' => 5, 'correctOptions' => [0, 3]];
    }
    for ($i = 0; $i < 2; $i++) {
        $list[] = ['examQuestionId' => (string) Str::uuid7(), 'sectionId' => $b, 'type' => 'MATCHING', 'marks' => '4', 'itemCount' => 4];
    }
    for ($i = 0; $i < 2; $i++) {
        $list[] = ['examQuestionId' => (string) Str::uuid7(), 'sectionId' => $b, 'type' => 'ORDERING', 'marks' => '3', 'itemCount' => 5];
    }
    for ($i = 0; $i < 2; $i++) {
        $list[] = ['examQuestionId' => (string) Str::uuid7(), 'sectionId' => $b, 'type' => 'NUMERIC', 'marks' => '2', 'answer' => ['value' => 4]];
    }

    return $list;
}

it('gives the published SplitMix64 reference sequence', function (): void {
    $r = new SplitMix64(1234567);
    expect([$r->next(), $r->next(), $r->next()])->toBe([6457827717110365317, 3203168211198807973, -8629252141511181193]);
    expect(SplitMix64::mul(-1, -1))->toBe(1)
        ->and(SplitMix64::mul(PHP_INT_MAX, 2))->toBe(-2)
        ->and(SplitMix64::add(PHP_INT_MAX, 1))->toBe(PHP_INT_MIN)
        ->and(SplitMix64::ushr(-1, 1))->toBe(PHP_INT_MAX)
        ->and(SplitMix64::ushr(PHP_INT_MIN, 63))->toBe(1);
});

it('matches every variant key to its permutation for 1000 seeds', function (): void {
    for ($s = 0; $s < 1000; $s++) {
        $seed = new SplitMix64($s)->next();
        $input = variantExam($seed);
        $byId = [];
        foreach ($input as $q) {
            $byId[$q['examQuestionId']] = $q;
        }
        $variants = Variants::generate($seed, 3, $input, true, true);
        expect(array_column($variants, 'label'))->toBe(['A', 'B', 'C']);
        foreach ($variants as $v) {
            $ids = array_column($v['questions'], 'examQuestionId');
            expect($ids)->toEqualCanonicalizing(array_column($input, 'examQuestionId'))
                ->and(array_column($v['questions'], 'number'))->toBe(range(1, count($input)))
                ->and(array_map(static fn (string $id): string => $byId[$id]['sectionId'], $ids))->toBe(array_column($input, 'sectionId'));
            foreach ($v['questions'] as $i => $q) {
                $k = $v['key'][$i];
                $src = $byId[$q['examQuestionId']];
                expect($k['examQuestionId'])->toBe($q['examQuestionId'])->and($k['number'])->toBe($q['number']);
                switch ($src['type']) {
                    case 'SINGLE_CHOICE':
                    case 'MULTIPLE_CHOICE':
                        $sorted = $q['options'];
                        sort($sorted);
                        expect($sorted)->toBe(range(0, $src['optionCount'] - 1))
                            ->and(array_map(static fn (int $p): int => $q['options'][$p], $k['correct']))->toEqualCanonicalizing($src['correctOptions']);
                        foreach ($src['fixedOptions'] ?? [] as $f) {
                            expect($q['options'][$f])->toBe($f);
                        }
                        break;
                    case 'MATCHING':
                        foreach ($k['sequence'] as $left => $printed) {
                            expect($q['items'][$printed])->toBe($left);
                        }
                        break;
                    case 'ORDERING':
                        expect(array_map(static fn (int $p): int => $q['items'][$p], $k['sequence']))->toBe(range(0, $src['itemCount'] - 1))
                            ->and($q['items'])->not->toBe(range(0, $src['itemCount'] - 1));
                        break;
                    default:
                        expect($k['answer'])->toBe($src['answer']);
                }
            }
        }
        // Variant A keeps the author's question and option order; rebuilding from the stored seed gives the same variant.
        expect(array_column($variants[0]['questions'], 'examQuestionId'))->toBe(array_column($input, 'examQuestionId'));
        foreach ($variants[0]['questions'] as $q) {
            $sorted = $q['options'];
            sort($sorted);
            expect($q['options'])->toBe($sorted);
        }
        expect(Variants::build('B', $variants[1]['seed'], $input, true, true))->toBe($variants[1]);
    }
});

it('makes variants differ and can keep the author order', function (): void {
    $input = variantExam(42);
    $v = Variants::generate(42, 3, $input, true, true);
    expect(array_column($v[1]['questions'], 'examQuestionId'))->not->toBe(array_column($v[0]['questions'], 'examQuestionId'))
        ->and(array_column($v[2]['questions'], 'examQuestionId'))->not->toBe(array_column($v[1]['questions'], 'examQuestionId'));
    foreach (Variants::generate(42, 3, $input, false, false) as $f) {
        expect(array_column($f['questions'], 'examQuestionId'))->toBe(array_column($input, 'examQuestionId'));
    }
});

it('derives the same variant seeds and orders as recorded (regression vector)', function (): void {
    // Recorded from this port, whose PRNG matches the reference vectors above; to be compared with Kotlin before cut-over.
    expect(Variants::seedOf(42, 'A'))->toBe(8652583828347440663)->and(Variants::seedOf(42, 'B'))->toBe(-3649047144495075973);
    $rng = new SplitMix64(Variants::seedOf(42, 'B'));
    expect($rng->shuffled(range(0, 9)))->toBe([7, 1, 8, 5, 6, 4, 9, 2, 0, 3]);
});
