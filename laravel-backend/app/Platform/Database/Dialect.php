<?php

declare(strict_types=1);

namespace App\Platform\Database;

use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;

/**
 * The few statements MySQL 8 and MariaDB write differently. Both run through the `mysql` driver.
 */
final class Dialect
{
    public static function isMariaDb(): bool
    {
        $connection = DB::connection();

        return $connection instanceof MySqlConnection && $connection->isMaria();
    }

    /**
     * `for update of <alias> skip locked`: locks only the rows of `$alias` in a join. MariaDB has no `of`; there the rows of
     * every joined table are locked, and a claim skips rows another claim holds, so only how many rows one claim gets differs.
     *
     * @param  literal-string  $alias
     * @return literal-string
     */
    public static function forUpdateOfSkipLocked(string $alias): string
    {
        return self::isMariaDb() ? 'for update skip locked' : "for update of {$alias} skip locked";
    }
}
