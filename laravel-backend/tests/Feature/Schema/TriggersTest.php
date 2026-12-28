<?php

declare(strict_types=1);

use App\Platform\Database\SessionFlags;
use App\Platform\Database\Triggers;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\RefreshDatabase;
use Tests\Support\Schema;

/*
| Triggers (P02-T06, 04 §5.1–§5.3): the published-mark guard and its session flag, the
| offline-sync change sequence, and the phone directory kept by identity_user_account.
*/

uses(RefreshDatabase::class);

const TR_TENANT = '0190a4c2-0000-7000-8000-0000000006a1';

beforeEach(function (): void {
    if (! Triggers::enabled()) {
        $this->markTestSkipped('TAALLAM_DB_TRIGGERS=false: TriggerFallbacksTest covers the stand-ins');
    }
    DB::statement('SET FOREIGN_KEY_CHECKS = 0');
});
afterEach(fn (): bool => Triggers::enabled() && DB::statement('SET FOREIGN_KEY_CHECKS = 1'));

/** @param array<string, mixed> $values */
function triggerRow(string $table, array $values = []): string
{
    $id = (string) Str::uuid7();
    $sample = array_map(fn (mixed $v): mixed => is_array($v) && isset($v['__json__']) ? $v['__json__'] : $v, Schema::flyway()[$table]['sample']);
    DB::table($table)->insert([...$sample, 'id' => $id, 'tenant_id' => TR_TENANT, ...$values]);

    return $id;
}

function flags(): SessionFlags
{
    return new SessionFlags(DB::connection());
}

it('lets a published mark change only through an amendment', function (): void {
    $draft = triggerRow('grading_mark', ['value' => 10, 'published' => false]);
    $published = triggerRow('grading_mark', ['value' => 10, 'published' => true, 'student_id' => (string) Str::uuid7()]);

    DB::table('grading_mark')->where('id', $draft)->update(['value' => 11]);
    expect(fn () => DB::table('grading_mark')->where('id', $published)->update(['value' => 12]))
        ->toThrow(QueryException::class, "published mark {$published} can only change through an amendment")
        ->and(fn () => DB::table('grading_mark')->where('id', $published)->delete())
        ->toThrow(QueryException::class, 'can only change through an amendment');

    flags()->with(SessionFlags::MARK_AMENDMENT, fn () => DB::table('grading_mark')->where('id', $published)->update(['value' => 12]));
    expect(DB::table('grading_mark')->where('id', $published)->value('value'))->toEqual('12.00');
});

it('resets the amendment flag afterwards, also when the amendment fails', function (): void {
    $published = triggerRow('grading_mark', ['value' => 10, 'published' => true]);

    expect(fn (): mixed => flags()->with(SessionFlags::MARK_AMENDMENT, function (): never {
        throw new RuntimeException('amendment failed');
    }))->toThrow(RuntimeException::class)
        ->and(flags()->isOn(SessionFlags::MARK_AMENDMENT))->toBeFalse()
        ->and(fn () => DB::table('grading_mark')->where('id', $published)->update(['value' => 13]))
        ->toThrow(QueryException::class, 'can only change through an amendment');
});

it('stamps every write of the synced tables with the next change sequence', function (string $table): void {
    $before = (int) DB::table('platform_change_seq')->where('id', 1)->value('value');

    $id = triggerRow($table, ['change_seq' => 0]);
    $first = (int) DB::table($table)->where('id', $id)->value('change_seq');
    DB::table($table)->where('id', $id)->update(['change_seq' => 0, 'version' => 1]);
    $second = (int) DB::table($table)->where('id', $id)->value('change_seq');

    expect($first)->toBe($before + 1)
        ->and($second)->toBe($before + 2)
        ->and((int) DB::table('platform_change_seq')->where('id', 1)->value('value'))->toBe($before + 2)
        ->and(DB::selectOne('select last_insert_id() as id')->id)->toBe(0, 'the trigger does not leak LAST_INSERT_ID');
})->with(['scheduling_timetable_entry', 'scheduling_substitution', 'attendance_session']);

it('keeps the phone directory in step with the accounts', function (): void {
    $directory = fn (string $user): array => DB::table('identity_phone_directory')->where('user_id', $user)->pluck('phone_hash')->all();

    $user = triggerRow('identity_user_account', ['phone_e164' => '+201000000001']);
    $none = triggerRow('identity_user_account', ['phone_e164' => null]);
    expect($directory($user))->toBe([hash('sha256', '+201000000001')])
        ->and($directory($none))->toBe([]);

    DB::table('identity_user_account')->where('id', $user)->update(['phone_e164' => '+201000000002']);
    expect($directory($user))->toBe([hash('sha256', '+201000000002')]);

    DB::table('identity_user_account')->where('id', $user)->update(['display_name' => 'renamed']);
    expect($directory($user))->toBe([hash('sha256', '+201000000002')]);

    DB::table('identity_user_account')->where('id', $user)->update(['deleted_at' => '2026-02-01 00:00:00']);
    expect($directory($user))->toBe([]);

    DB::table('identity_user_account')->where('id', $user)->update(['deleted_at' => null]);
    expect($directory($user))->toBe([hash('sha256', '+201000000002')]);
});
