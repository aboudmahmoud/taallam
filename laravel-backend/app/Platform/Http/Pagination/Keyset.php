<?php

declare(strict_types=1);

namespace App\Platform\Http\Pagination;

use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use LogicException;

/**
 * Keyset pagination for normal lists (05 §6). The sort keys must be NOT NULL columns and
 * end with a unique one (usually `id`), so that the order is total:
 *
 *     Keyset::paginate(Student::query(), ['created_at' => 'desc', 'id' => 'desc'], PageRequest::fromRequest($r))
 *
 * Reads `limit + 1` rows to know whether there is a next page.
 */
final class Keyset
{
    /**
     * @param  EloquentBuilder<covariant Model>|QueryBuilder  $query
     * @param  array<string, 'asc'|'desc'>  $order  column => direction; the last column is unique
     * @return CursorPage<object> Eloquent models, or rows of a query builder
     */
    public static function paginate(EloquentBuilder|QueryBuilder $query, array $order, PageRequest $page): CursorPage
    {
        if ($order === []) {
            throw new LogicException('Keyset pagination needs at least one sort key');
        }
        $columns = array_keys($order);

        if ($page->cursor !== null) {
            $after = Cursor::decode($page->cursor, count($columns));
            $query->where(function (BuilderContract $where) use ($order, $columns, $after): void {
                foreach ($columns as $i => $column) {
                    $where->orWhere(function (BuilderContract $branch) use ($order, $columns, $after, $i, $column): void {
                        for ($j = 0; $j < $i; $j++) {
                            $branch->where($columns[$j], '=', $after[$j]);
                        }
                        $branch->where($column, $order[$column] === 'desc' ? '<' : '>', $after[$i]);
                    });
                }
            });
        }

        foreach ($order as $column => $direction) {
            $query->orderBy($column, $direction);
        }

        $rows = array_values($query->limit($page->limit + 1)->get()->all());
        $more = count($rows) > $page->limit;
        if ($more) {
            array_pop($rows);
        }

        $next = null;
        if ($more && $rows !== []) {
            $last = $rows[array_key_last($rows)];
            $next = Cursor::encode(array_map(static fn (string $column): string|int|float|bool => self::value($last, $column), $columns));
        }

        return new CursorPage($rows, $next);
    }

    private static function value(mixed $row, string $column): string|int|float|bool
    {
        $name = str_contains($column, '.') ? substr($column, (int) strrpos($column, '.') + 1) : $column;
        $value = match (true) {
            $row instanceof Model => $row->getRawOriginal($name),
            is_object($row) => $row->{$name} ?? null,
            default => null,
        };
        if (! is_string($value) && ! is_int($value) && ! is_float($value) && ! is_bool($value)) {
            throw new LogicException("Sort key {$column} must be selected and not null");
        }

        return $value;
    }
}
