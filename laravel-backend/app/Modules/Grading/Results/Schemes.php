<?php

declare(strict_types=1);

namespace App\Modules\Grading\Results;

use App\Modules\Grading\Calc\AbsentPolicy;
use App\Modules\Grading\Calc\Aggregation;
use App\Modules\Grading\Calc\CategoryKey;
use App\Modules\Grading\Calc\ExcusedPolicy;
use App\Modules\Grading\Calc\RankMethod;
use App\Modules\Grading\Calc\Rounding;
use App\Modules\Grading\Calc\ScaleBand;
use App\Modules\Grading\Calc\ScaleKind;
use App\Modules\Grading\Calc\SchemeCategory;
use App\Modules\Grading\Calc\SchemeRules;
use App\Modules\Grading\Models\GradingScheme;
use App\Modules\Grading\Support\Num;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use Brick\Math\BigDecimal;

/**
 * A scheme's stored JSON (categories and bands as Kotlin's Jackson wrote them) and the calculation rules it gives.
 *
 * @phpstan-type CategoryJson array{key: string, name: array<string, string|null>, weight: float, aggregation: string, n: int|null}
 * @phpstan-type BandJson array{minPct: float, maxPct: float, letter: string|null, gpaPoints: float|null, label: array<string, string|null>|null}
 */
final class Schemes
{
    public static function rules(GradingScheme $s): SchemeRules
    {
        return new SchemeRules(
            self::categories($s->categories), ScaleKind::from($s->scale_kind), BigDecimal::of($s->pass_threshold), Rounding::from($s->rounding), $s->decimals,
            RankMethod::from($s->rank_method), AbsentPolicy::from($s->absent_policy), ExcusedPolicy::from($s->excused_policy), self::bands($s->bands),
        );
    }

    /** Used when no scheme is set up: every category counts equally, percentages rounded to 2 decimals. */
    public static function defaultRules(): SchemeRules
    {
        return new SchemeRules(array_map(
            static fn (CategoryKey $k): SchemeCategory => new SchemeCategory($k, ['ar' => $k->value, 'en' => $k->value], BigDecimal::one(), Aggregation::Average),
            CategoryKey::cases(),
        ));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<SchemeCategory>
     */
    public static function categories(array $rows): array
    {
        return array_map(static fn (array $c): SchemeCategory => new SchemeCategory(
            CategoryKey::from(is_string($c['key'] ?? null) ? $c['key'] : 'CUSTOM'), self::text($c['name'] ?? null), Num::of($c['weight'] ?? 0),
            Aggregation::from(is_string($c['aggregation'] ?? null) ? $c['aggregation'] : 'AVERAGE'), is_int($c['n'] ?? null) ? $c['n'] : null,
        ), $rows);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<ScaleBand>
     */
    public static function bands(array $rows): array
    {
        return array_map(static fn (array $b): ScaleBand => new ScaleBand(
            Num::of($b['minPct'] ?? 0), Num::of($b['maxPct'] ?? 0), is_string($b['letter'] ?? null) ? $b['letter'] : null, Num::ofNullable($b['gpaPoints'] ?? null),
            is_array($b['label'] ?? null) ? self::text($b['label']) : null,
        ), $rows);
    }

    /**
     * @param  list<SchemeCategory>  $categories
     * @return list<CategoryJson>
     */
    public static function categoriesJson(array $categories): array
    {
        return array_map(static fn (SchemeCategory $c): array => [
            'key' => $c->key->value, 'name' => ['ar' => $c->name['ar'] ?? '', 'en' => $c->name['en'] ?? null], 'weight' => (float) (string) $c->weight,
            'aggregation' => $c->aggregation->value, 'n' => $c->n,
        ], $categories);
    }

    /**
     * @param  list<ScaleBand>  $bands
     * @return list<BandJson>
     */
    public static function bandsJson(array $bands): array
    {
        return array_map(static fn (ScaleBand $b): array => [
            'minPct' => (float) (string) $b->minPct, 'maxPct' => (float) (string) $b->maxPct, 'letter' => $b->letter, 'gpaPoints' => Num::json($b->gpaPoints),
            'label' => $b->label === null ? null : ['ar' => $b->label['ar'] ?? '', 'en' => $b->label['en'] ?? null],
        ], $bands);
    }

    /**
     * Categories as the client sent them: every field is checked (Kotlin binds `SchemeCategory` strictly).
     *
     * @param  list<mixed>  $rows
     * @return list<SchemeCategory>
     */
    public static function categoriesFromBody(array $rows): array
    {
        return array_map(static function (mixed $x): SchemeCategory {
            $c = Binding::object($x);

            return new SchemeCategory(
                CategoryKey::from(Binding::enum($c['key'] ?? null, array_column(CategoryKey::cases(), 'value'))), Binding::text($c['name'] ?? null),
                Num::of($c['weight'] ?? throw new MalformedBodyProblem),
                Aggregation::from(Binding::enum($c['aggregation'] ?? 'AVERAGE', array_column(Aggregation::cases(), 'value'))), Binding::optionalInt($c['n'] ?? null),
            );
        }, $rows);
    }

    /**
     * @param  list<mixed>  $rows
     * @return list<ScaleBand>
     */
    public static function bandsFromBody(array $rows): array
    {
        return array_map(static function (mixed $x): ScaleBand {
            $b = Binding::object($x);

            return new ScaleBand(
                Num::of($b['minPct'] ?? throw new MalformedBodyProblem), Num::of($b['maxPct'] ?? throw new MalformedBodyProblem), Binding::optionalString($b['letter'] ?? null),
                Num::field($b['gpaPoints'] ?? null), Binding::optionalText($b['label'] ?? null),
            );
        }, $rows);
    }

    /** @return array<string, string|null> */
    private static function text(mixed $v): array
    {
        if (! is_array($v)) {
            return ['ar' => '', 'en' => null];
        }

        return ['ar' => is_string($v['ar'] ?? null) ? $v['ar'] : '', 'en' => is_string($v['en'] ?? null) ? $v['en'] : null];
    }
}
