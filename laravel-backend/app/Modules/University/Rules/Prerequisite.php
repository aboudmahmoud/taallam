<?php

declare(strict_types=1);

namespace App\Modules\University\Rules;

use App\Platform\Http\Problems\DomainProblem;
use Brick\Math\BigDecimal;
use Closure;

/**
 * A prerequisite (Kotlin `Prerequisite`): `{"course":"MATH101","minGrade":"C"}`, `{"all":[…]}` or `{"any":[…]}`, nested freely
 * (R32.1). Parsing refuses anything else, so a typo can never become a rule that nobody or everybody meets.
 */
final readonly class Prerequisite
{
    /** @param  list<Prerequisite>  $of */
    private function __construct(
        public string $kind,
        public ?string $code = null,
        public ?string $minGrade = null,
        public ?BigDecimal $minPoints = null,
        public array $of = [],
    ) {}

    public static function parse(mixed $node, UniversityRules $rules, int $depth = 0): self
    {
        $bad = static fn (string $why): DomainProblem => new DomainProblem('invalid-prerequisite', $why);
        if (! is_array($node) || ($node !== [] && array_is_list($node)) || $depth > 6) {
            throw $bad('A prerequisite is a course, all or any, at most six levels deep');
        }
        $keys = array_map(strval(...), array_keys($node));
        if (in_array('course', $keys, true) && array_diff($keys, ['course', 'minGrade']) === []) {
            $grade = $node['minGrade'] ?? null;
            if ($grade !== null && ! is_string($grade)) {
                throw $bad("Unknown grade {$grade}");
            }
            $points = $grade === null ? BigDecimal::zero() : ($rules->points($grade) ?? throw $bad("Unknown grade {$grade}"));
            $code = is_scalar($node['course']) ? mb_strtoupper(trim((string) $node['course'])) : '';
            if ($code === '') {
                throw $bad('Give a course code');
            }

            return new self('course', $code, $grade, $points);
        }
        if ($keys === ['all'] || $keys === ['any']) {
            $list = $node[$keys[0]];
            if (! is_array($list) || $list === [] || ! array_is_list($list)) {
                throw $bad('all and any need at least one entry');
            }

            return new self($keys[0], of: array_map(static fn (mixed $n): self => self::parse($n, $rules, $depth + 1), $list));
        }

        throw $bad('A prerequisite is a course, all or any');
    }

    /** @param  Closure(string): ?BigDecimal  $best */
    public function satisfied(Closure $best): bool
    {
        return match ($this->kind) {
            'course' => ($b = $best((string) $this->code)) !== null && $b->isPositive() && $b->isGreaterThanOrEqualTo($this->minPoints ?? BigDecimal::zero()),
            'all' => array_all($this->of, static fn (self $p): bool => $p->satisfied($best)),
            default => array_any($this->of, static fn (self $p): bool => $p->satisfied($best)),
        };
    }

    /**
     * Course codes the student still has to take or pass higher, for the refusal message.
     *
     * @param  Closure(string): ?BigDecimal  $best
     * @return list<string>
     */
    public function missing(Closure $best): array
    {
        return match ($this->kind) {
            'course' => $this->satisfied($best) ? [] : [$this->minGrade === null ? (string) $this->code : "{$this->code} ({$this->minGrade})"],
            'all' => array_values(array_unique(array_merge(...array_map(static fn (self $p): array => $p->missing($best), $this->of)))),
            default => $this->satisfied($best) ? [] : [implode(' / ', array_map(static fn (self $p): string => implode(' + ', $p->missing($best)), $this->of))],
        };
    }

    /** @return list<string> */
    public function courses(): array
    {
        return $this->kind === 'course' ? [(string) $this->code] : array_values(array_unique(array_merge(...array_map(static fn (self $p): array => $p->courses(), $this->of))));
    }
}
