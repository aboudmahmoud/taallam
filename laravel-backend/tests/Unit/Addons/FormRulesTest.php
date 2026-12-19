<?php

declare(strict_types=1);

use App\Modules\Addons\Forms\FormRules;
use App\Platform\Http\Problems\DomainProblem;

$field = static fn (string $key, string $type, bool $required = false, int $options = 0): array => [
    'key' => $key, 'type' => $type, 'label' => ['ar' => $key, 'en' => null], 'required' => $required,
    'options' => array_fill(0, $options, ['ar' => 'x', 'en' => null]), 'weightKey' => null,
];

it('keeps the known answers in their stored shape', function () use ($field): void {
    $fields = [$field('t', 'TEXT'), $field('n', 'NUMBER'), $field('d', 'DATE'), $field('s', 'SINGLE', false, 3), $field('m', 'MULTI', false, 3), $field('r', 'RATING', true)];
    expect(FormRules::check($fields, ['t' => ' hi ', 'n' => 2, 'd' => '2026-02-28', 's' => 2, 'm' => [2, 0, 2], 'r' => 5.0, 'x' => 1]))
        ->toBe(['t' => 'hi', 'n' => 2.0, 'd' => '2026-02-28', 's' => 2, 'm' => [0, 2], 'r' => 5]);
});

it('refuses answers that do not fit the field', function (array $fields, array $answers, string $code): void {
    try {
        FormRules::check($fields, $answers);
        $this->fail('accepted');
    } catch (DomainProblem $e) {
        expect($e->problemCode())->toBe($code);
    }
})->with([
    'missing' => [[['key' => 'r', 'type' => 'RATING', 'label' => ['ar' => 'r'], 'required' => true, 'options' => [], 'weightKey' => null]], ['r' => ''], 'required'],
    'bad date' => [[['key' => 'd', 'type' => 'DATE', 'label' => ['ar' => 'd'], 'required' => false, 'options' => [], 'weightKey' => null]], ['d' => '2026-02-30'], 'invalid-answer'],
    'out of range' => [[['key' => 'r', 'type' => 'LIKERT', 'label' => ['ar' => 'r'], 'required' => false, 'options' => [], 'weightKey' => null]], ['r' => 0], 'invalid-answer'],
    'not a file' => [[['key' => 'f', 'type' => 'FILE', 'label' => ['ar' => 'f'], 'required' => false, 'options' => [], 'weightKey' => null]], ['f' => 'abc'], 'invalid-answer'],
]);

it('checks the fields of a new form', function () use ($field): void {
    expect(fn () => FormRules::checkFields([]))->toThrow(DomainProblem::class)
        ->and(fn () => FormRules::checkFields([$field('a', 'TEXT'), $field('a', 'TEXT')]))->toThrow(DomainProblem::class)
        ->and(fn () => FormRules::checkFields([$field('1a', 'TEXT')]))->toThrow(DomainProblem::class)
        ->and(fn () => FormRules::checkFields([$field('s', 'SINGLE', false, 1)]))->toThrow(DomainProblem::class);
    FormRules::checkFields([$field('s', 'SINGLE', false, 2), $field('n', 'NUMBER')]);
});
