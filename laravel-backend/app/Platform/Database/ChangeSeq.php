<?php

declare(strict_types=1);

namespace App\Platform\Database;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * platform_change_seq: the one counter that orders the writes of the offline-synced tables (04 §5.2). The triggers
 * of migration 2026_01_03_000004 draw from it; where triggers are off ({@see Triggers}) the application does.
 */
final class ChangeSeq
{
    /**
     * Reserves `$count` values and returns the first; the same statement as the trigger, so both can run side by side.
     */
    public static function next(int $count = 1): int
    {
        DB::update('update platform_change_seq set value = last_insert_id(value + ?) where id = 1', [$count]);

        return (int) DB::selectOne('select last_insert_id() as v')->v - $count + 1;
    }

    /**
     * Updates the rows of `$query` with `$values` so that each gets a new change_seq, as an update fires the trigger
     * for each row. With triggers off every row is written on its own with a value of its own: sync clients page by
     * change_seq, and rows sharing one value could be skipped at a page boundary.
     *
     * @param  array<string, mixed>  $values
     */
    public static function touch(Builder $query, array $values): int
    {
        if (Triggers::enabled()) {
            return $query->update($values);
        }
        $ids = (clone $query)->orderBy('id')->pluck('id')->all();
        if ($ids === []) {
            return 0;
        }
        $seq = self::next(count($ids));
        foreach ($ids as $i => $id) {
            (clone $query)->where('id', $id)->update([...$values, 'change_seq' => $seq + $i]);
        }

        return count($ids);
    }
}
