<?php

declare(strict_types=1);

namespace App\Modules\University\Rules;

use App\Modules\University\Support\Dec;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\MalformedBodyProblem;
use Brick\Math\BigDecimal;

/** A university's own rules (Kotlin `UniversityRules`); the defaults are the common credit-hour regulations in Egypt. */
final readonly class UniversityRules
{
    public const array REPEAT_POLICIES = ['LATEST', 'BEST', 'ALL'];

    private const array DEFAULT_LETTERS = [
        'A+' => '4.0', 'A' => '3.7', 'A-' => '3.4', 'B+' => '3.2', 'B' => '3.0', 'B-' => '2.8', 'C+' => '2.6', 'C' => '2.4', 'C-' => '2.2', 'D+' => '2.0', 'D' => '1.5', 'D-' => '1.0', 'F' => '0.0',
    ];

    /**
     * @param  list<array{letter: string, points: BigDecimal}>  $letters  from best to worst; zero points means failed
     * @param  int  $suspendAfterTerms  suspended after this many terms in a row below good standing
     */
    public function __construct(
        public array $letters,
        public BigDecimal $maxCredits,
        public BigDecimal $probationMaxCredits,
        public BigDecimal $goodStandingGpa,
        public int $suspendAfterTerms,
        public BigDecimal $deansListGpa,
        public BigDecimal $deansListMinCredits,
        public string $repeatPolicy,
    ) {}

    public static function defaults(): self
    {
        return self::fromArray([]);
    }

    /**
     * Missing fields take their defaults, as Kotlin's data class does.
     *
     * @param  array<string, mixed>  $a
     */
    public static function fromArray(array $a): self
    {
        $letters = [];
        if (isset($a['letters'])) {
            if (! is_array($a['letters']) || ! array_is_list($a['letters'])) {
                throw new MalformedBodyProblem;
            }
            foreach ($a['letters'] as $l) {
                if (! is_array($l) || ! is_string($l['letter'] ?? null) || ! isset($l['points'])) {
                    throw new MalformedBodyProblem;
                }
                $letters[] = ['letter' => $l['letter'], 'points' => Dec::of($l['points'])];
            }
        } else {
            foreach (self::DEFAULT_LETTERS as $letter => $points) {
                $letters[] = ['letter' => (string) $letter, 'points' => BigDecimal::of($points)];
            }
        }
        $dec = static fn (string $k, string $d): BigDecimal => isset($a[$k]) ? Dec::of($a[$k]) : BigDecimal::of($d);
        $policy = $a['repeatPolicy'] ?? 'LATEST';
        if (! is_string($policy) || ! in_array($policy, self::REPEAT_POLICIES, true)) {
            throw new MalformedBodyProblem;
        }
        $suspend = $a['suspendAfterTerms'] ?? 3;
        if (! is_int($suspend)) {
            throw new MalformedBodyProblem;
        }

        return new self(
            $letters, $dec('maxCredits', '18'), $dec('probationMaxCredits', '12'), $dec('goodStandingGpa', '2.0'), $suspend, $dec('deansListGpa', '3.5'),
            $dec('deansListMinCredits', '12'), $policy,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'letters' => array_map(static fn (array $l): array => ['letter' => $l['letter'], 'points' => Dec::json($l['points'])], $this->letters),
            'maxCredits' => Dec::json($this->maxCredits), 'probationMaxCredits' => Dec::json($this->probationMaxCredits), 'goodStandingGpa' => Dec::json($this->goodStandingGpa),
            'suspendAfterTerms' => $this->suspendAfterTerms, 'deansListGpa' => Dec::json($this->deansListGpa), 'deansListMinCredits' => Dec::json($this->deansListMinCredits),
            'repeatPolicy' => $this->repeatPolicy,
        ];
    }

    public function points(string $letter): ?BigDecimal
    {
        foreach ($this->letters as $l) {
            if ($l['letter'] === $letter) {
                return $l['points'];
            }
        }

        return null;
    }

    public function validate(): void
    {
        $names = array_column($this->letters, 'letter');
        $bad = $this->letters === [] || count(array_unique($names)) !== count($names)
            || array_any($this->letters, static fn (array $l): bool => trim($l['letter']) === '' || mb_strlen($l['letter']) > 4 || $l['points']->isNegative() || $l['points']->isGreaterThan(5));
        if ($bad) {
            throw new DomainProblem('invalid-scale', 'Letters must be unique, with points from 0 to 5');
        }
        if (! $this->maxCredits->isPositive() || ! $this->probationMaxCredits->isPositive() || $this->probationMaxCredits->isGreaterThan($this->maxCredits)) {
            throw new DomainProblem('invalid-credits', 'Check the credit limits');
        }
        if ($this->suspendAfterTerms < 2) {
            throw new DomainProblem('invalid-standing', 'Suspension needs at least two terms');
        }
    }
}
