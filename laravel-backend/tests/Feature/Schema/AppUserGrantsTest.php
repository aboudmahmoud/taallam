<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\RefreshDatabase;

/*
| The application user's privileges (P02-T08, 04 §5, I-15): database/grants/app-user.sql
| gives it DML on every table the application uses and nothing else; the audit trail and
| the ledger are append-only. The behaviour against a real user needs an administrator to
| create it, so that part runs only where TAALLAM_TEST_APP_DB_USERNAME names one (CI).
*/

uses(RefreshDatabase::class);

/** @return array<string, list<string>> table => privileges */
function appGrants(): array
{
    $grants = [];
    foreach (file(base_path('database/grants/app-user.sql'), FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match("/^GRANT ([A-Z, ]+) ON `([a-z_0-9]+)` TO 'taallam_app'@'%';$/", $line, $m) === 1) {
            $grants[$m[2]] = explode(', ', $m[1]);

            continue;
        }
        expect(str_starts_with($line, '--') || $line === '')->toBeTrue("unexpected line: {$line}");
    }

    return $grants;
}

it('grants row access to every application table and nothing more', function (): void {
    $tables = array_map(
        fn (object $r): string => (string) ($r->name ?? ''),
        DB::select("select table_name as name from information_schema.tables where table_schema = database() and table_type = 'BASE TABLE'"),
    );
    $application = array_values(array_filter($tables, fn (string $t): bool => ! in_array($t, ['migrations', 'testing_schema_fingerprint'], true)
        && ! str_starts_with($t, 'test_')));
    $grants = appGrants();

    expect(array_diff($application, array_keys($grants)))->toBe([])
        ->and(array_diff(array_keys($grants), $application))->toBe([])
        ->and(array_unique(array_merge(...array_values($grants))))->each->toBeIn(['SELECT', 'INSERT', 'UPDATE', 'DELETE'])
        ->and($grants['audit_audit_event'])->toBe(['SELECT', 'INSERT'])
        ->and($grants['finance_ledger_entry'])->toBe(['SELECT', 'INSERT'])
        ->and($grants)->not->toHaveKey('migrations');
});

describe('against the application user', function (): void {
    beforeEach(function (): void {
        $username = getenv('TAALLAM_TEST_APP_DB_USERNAME');
        if ($username === false || $username === '') {
            $this->markTestSkipped('needs a database user created from database/grants/app-user.sql (CI sets TAALLAM_TEST_APP_DB_USERNAME)');
        }
        config(['database.connections.app_user' => [
            ...config('database.connections.mysql'),
            'username' => $username,
            'password' => (string) getenv('TAALLAM_TEST_APP_DB_PASSWORD'),
        ]]);
    });

    $refused = fn (string $sql): Closure => function () use ($sql): void {
        expect(fn () => DB::connection('app_user')->statement($sql))
            ->toThrow(QueryException::class, 'command denied');
    };

    it('may change rows', function (): void {
        DB::connection('app_user')->statement('update `platform_job` set `status` = `status` where 1 = 0');
        DB::connection('app_user')->statement('delete from `platform_idempotency_key` where 1 = 0');

        expect(DB::connection('app_user')->table('audit_audit_event')->count())->toBeInt();
    });

    it('may not update the audit trail', $refused('update `audit_audit_event` set `action` = `action` where 1 = 0'));
    it('may not delete from the audit trail', $refused('delete from `audit_audit_event` where 1 = 0'));
    it('may not update the ledger', $refused('update `finance_ledger_entry` set `kind` = `kind` where 1 = 0'));
    it('may not delete from the ledger', $refused('delete from `finance_ledger_entry` where 1 = 0'));
    it('may not create tables', $refused('create table `app_user_probe` (id int)'));
    it('may not alter tables', $refused('alter table `platform_job` add column `probe` int'));
    it('may not drop tables', $refused('drop table `platform_job`'));
    it('may not create triggers', $refused('create trigger `app_user_probe` before insert on `platform_job` for each row set @x = 1'));
    it('may not read the migrations table', $refused('select * from `migrations`'));
});
