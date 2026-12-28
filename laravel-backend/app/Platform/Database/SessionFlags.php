<?php

declare(strict_types=1);

namespace App\Platform\Database;

use Closure;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

/**
 * Connection-scoped flags that database triggers read (04 §5.1, I-05): the replacement of
 * PostgreSQL's transaction-scoped `set_config(name, value, true)`. A MySQL user variable
 * lives as long as the connection, so the flag is always reset in `finally`, also when the
 * work fails, and a long-lived worker never carries it into the next request or job.
 */
final readonly class SessionFlags
{
    /** The published-mark guard of grading_mark lets changes through while this is 'on'. */
    public const string MARK_AMENDMENT = 'taallam_mark_amendment';

    public function __construct(private ConnectionInterface $connection) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function with(string $flag, Closure $work): mixed
    {
        if (preg_match('/^[a-z_]+$/', $flag) !== 1) {
            throw new InvalidArgumentException("Invalid session flag {$flag}");
        }
        $this->connection->statement("set @{$flag} = 'on'");

        try {
            return $work();
        } finally {
            $this->connection->statement("set @{$flag} = null");
        }
    }

    public function isOn(string $flag): bool
    {
        if (preg_match('/^[a-z_]+$/', $flag) !== 1) {
            throw new InvalidArgumentException("Invalid session flag {$flag}");
        }

        return $this->connection->selectOne("select @{$flag} as flag")?->flag === 'on';
    }
}
