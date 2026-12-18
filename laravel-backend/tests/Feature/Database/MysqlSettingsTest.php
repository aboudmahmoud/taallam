<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/*
| The MySQL settings the rebuild depends on (laravel-rebuild-plan/04 §2).
|
| Session settings come from config/database.php and are checked everywhere. Server-wide
| settings (FULLTEXT token size, server collation) need the server config of
| docker/mysql/conf.d and are checked where TAALLAM_CHECK_SERVER_SETTINGS=1 (CI).
|
| Outside CI the tests are skipped while the local test database is not reachable, so a
| machine without MySQL can still run the rest of the suite; in CI they always run.
*/

beforeEach(function (): void {
    if (getenv('CI') !== false) {
        return;
    }

    try {
        DB::connection()->getPdo();
    } catch (Throwable $e) {
        $this->markTestSkipped('MySQL test database not reachable: '.$e->getMessage());
    }
});

it('runs on MySQL 8 (8.0.16+ for CHECK constraints; 8.4 in CI and production)', function (): void {
    $version = (string) DB::scalar('select version()');

    expect(DB::connection()->getDriverName())->toBe('mysql')
        ->and(version_compare(explode('-', $version)[0], '8.0.16', '>='))->toBeTrue("MySQL {$version} is too old");

    if (getenv('TAALLAM_CHECK_SERVER_SETTINGS') === '1') {
        expect($version)->toStartWith('8.4.');
    }
});

it('uses UTC, READ COMMITTED, utf8mb4 and strict modes in the session', function (): void {
    $row = DB::selectOne(
        'select @@session.time_zone as tz, @@session.transaction_isolation as iso, @@session.sql_mode as mode,'
        .' @@session.character_set_connection as cs, @@session.collation_connection as coll'
    );

    expect($row->tz)->toBe('+00:00')
        ->and($row->iso)->toBe('READ-COMMITTED')
        ->and($row->cs)->toBe('utf8mb4')
        ->and($row->coll)->toBe('utf8mb4_0900_ai_ci')
        ->and(explode(',', $row->mode))->toContain(
            'STRICT_TRANS_TABLES',
            'NO_ZERO_DATE',
            'NO_ZERO_IN_DATE',
            'ERROR_FOR_DIVISION_BY_ZERO',
            'ONLY_FULL_GROUP_BY',
        );
});

it('has the server settings of 04 §2', function (): void {
    if (getenv('TAALLAM_CHECK_SERVER_SETTINGS') !== '1') {
        $this->markTestSkipped('server-wide settings are checked in CI (TAALLAM_CHECK_SERVER_SETTINGS=1)');
    }

    $row = DB::selectOne(
        'select @@global.time_zone as tz, @@global.transaction_isolation as iso,'
        .' @@innodb_ft_min_token_size as ft, @@character_set_server as cs, @@collation_server as coll,'
        .' @@explicit_defaults_for_timestamp as edt'
    );

    expect($row->tz)->toBe('+00:00')
        ->and($row->iso)->toBe('READ-COMMITTED')
        ->and((int) $row->ft)->toBe(1)
        ->and($row->cs)->toBe('utf8mb4')
        ->and($row->coll)->toBe('utf8mb4_0900_ai_ci')
        ->and((int) $row->edt)->toBe(1);
});
