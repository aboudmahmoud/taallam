<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Engine;

use App\Platform\Http\Binding;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\MalformedBodyProblem;

/**
 * What to read and how to lay it out: the part of contract schema ReportDefinition the engine needs (Kotlin
 * `ReportSpec`). Columns are `{field, aggregation}`, filters `{field, op, value}`, sort keys `{field, dir}`.
 *
 * @phpstan-type Column array{field: string, aggregation: string|null}
 * @phpstan-type Filter array{field: string, op: string, value: mixed}
 * @phpstan-type Sort array{field: string, dir: string}
 */
final readonly class ReportSpec
{
    public const array AGGREGATIONS = ['COUNT', 'SUM', 'AVG', 'MIN', 'MAX'];

    public const array OPS = ['EQ', 'NE', 'IN', 'GT', 'GTE', 'LT', 'LTE', 'BETWEEN', 'CONTAINS'];

    /**
     * @param  list<Column>  $columns
     * @param  list<Filter>  $filters
     * @param  list<string>  $groupBy
     * @param  list<Sort>  $sort
     */
    public function __construct(public string $source, public array $columns, public array $filters = [], public array $groupBy = [], public array $sort = []) {}

    /**
     * The column's key in the result: the field, or the field and its aggregation (`amount_sum`).
     *
     * @param  Column  $column
     */
    public static function key(array $column): string
    {
        return $column['aggregation'] === null ? $column['field'] : $column['field'].'_'.strtolower($column['aggregation']);
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_map(self::key(...), $this->columns);
    }

    public function grouped(): bool
    {
        return $this->groupBy !== [] || array_filter($this->columns, static fn (array $c): bool => $c['aggregation'] !== null) !== [];
    }

    /** @param  array<string, mixed>  $b */
    public static function fromBody(array $b): self
    {
        if (! is_string($b['source'] ?? null) || ! is_array($b['columns'] ?? null)) {
            throw new MalformedBodyProblem;
        }

        return new self(
            $b['source'],
            array_map(static function (mixed $c): array {
                $c = Binding::object($c);
                $a = $c['aggregation'] ?? null;
                if ($a !== null && ! in_array($a, self::AGGREGATIONS, true)) {
                    throw new MalformedBodyProblem;
                }

                return ['field' => Binding::string($c['field'] ?? null), 'aggregation' => $a];
            }, Binding::list($b['columns'])),
            array_map(static function (mixed $f): array {
                $f = Binding::object($f);
                $op = $f['op'] ?? 'EQ';
                if (! in_array($op, self::OPS, true)) {
                    throw new MalformedBodyProblem;
                }

                return ['field' => Binding::string($f['field'] ?? null), 'op' => $op, 'value' => $f['value'] ?? null];
            }, Binding::list($b['filters'] ?? [])),
            array_map(Binding::string(...), Binding::list($b['groupBy'] ?? [])),
            array_map(static function (mixed $s): array {
                $s = Binding::object($s);
                $dir = $s['dir'] ?? 'ASC';
                if ($dir !== 'ASC' && $dir !== 'DESC') {
                    throw new MalformedBodyProblem;
                }

                return ['field' => Binding::string($s['field'] ?? null), 'dir' => $dir];
            }, Binding::list($b['sort'] ?? [])),
        );
    }

    /**
     * `{field: value}`, `{field: [values]}` or `{field: {op, value}}`; null values are left out.
     *
     * @param  array<array-key, mixed>  $m
     * @return list<Filter>
     */
    public static function filters(array $m): array
    {
        $out = [];
        foreach ($m as $field => $v) {
            $field = (string) $field;
            if ($v === null) {
                continue;
            }
            if (is_array($v) && ! array_is_list($v)) {
                $op = $v['op'] ?? null;
                if (! is_string($op) || ! in_array($op, self::OPS, true)) {
                    throw new DomainProblem('invalid-report', 'Unknown comparison '.(is_scalar($op) ? (string) $op : ''), ['field' => 'filters']);
                }
                $out[] = ['field' => $field, 'op' => $op, 'value' => $v['value'] ?? null];
            } elseif (is_array($v)) {
                $out[] = ['field' => $field, 'op' => 'IN', 'value' => $v];
            } else {
                $out[] = ['field' => $field, 'op' => 'EQ', 'value' => $v];
            }
        }

        return $out;
    }

    /** @return array{source: string, columns: list<Column>, filters: list<Filter>, groupBy: list<string>, sort: list<Sort>} */
    public function json(): array
    {
        return ['source' => $this->source, 'columns' => $this->columns, 'filters' => $this->filters, 'groupBy' => $this->groupBy, 'sort' => $this->sort];
    }

    /** @param  array<string, mixed>  $j */
    public static function fromJson(array $j): self
    {
        return self::fromBody($j);
    }
}
