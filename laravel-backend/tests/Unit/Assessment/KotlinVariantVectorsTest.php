<?php

declare(strict_types=1);

use App\Modules\Assessment\Exams\SplitMix64;
use App\Modules\Assessment\Exams\Variants;
use App\Modules\Assessment\Online\OnlineExamService;

/*
| Variant parity with Kotlin: printed orders, answer keys and the variant each student sits, compared with vectors
| computed by fixtures/kotlin_variants.py, a line-by-line transcription of Kotlin's Variants.kt and Online.kt `variantFor`
| (signed 64-bit wrapping arithmetic). 24 exams with every question type, sections, fixed options, all six labels.
*/

$vectors = json_decode((string) file_get_contents(__DIR__.'/fixtures/kotlin-variant-vectors.json'), true, flags: JSON_THROW_ON_ERROR);

it('prints the same variants and keys as Kotlin', function (array $case): void {
    $variants = Variants::generate($case['seed'], $case['count'], $case['input'], $case['sq'], $case['so']);
    $actual = array_map(static fn (array $v): array => [
        'label' => $v['label'], 'seed' => $v['seed'],
        'questions' => array_map(static fn (array $q): array => ['id' => $q['examQuestionId'], 'number' => $q['number'], 'options' => $q['options'] ?? [], 'items' => $q['items'] ?? []], $v['questions']),
        'key' => array_map(static fn (array $k): array => ['number' => $k['number'], 'id' => $k['examQuestionId'], 'correct' => $k['correct'] ?? [], 'sequence' => $k['sequence'] ?? []], $v['key']),
    ], $variants);

    expect($actual)->toBe($case['expected']['variants']);
})->with(array_map(static fn (array $c): array => [$c], $vectors['cases']));

it('gives each student the same variant as Kotlin', function (array $case): void {
    $actual = array_map(static fn (string $u): int => (new SplitMix64(OnlineExamService::variantSeed($case['seed'], $u)))->nextInt($case['count']), $case['students']);

    expect($actual)->toBe($case['expected']['students']);
})->with(array_map(static fn (array $c): array => [$c], $vectors['cases']));
