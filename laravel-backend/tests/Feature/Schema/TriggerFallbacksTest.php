<?php

declare(strict_types=1);

use App\Modules\Identity\Models\UserAccount;
use App\Platform\Database\ChangeSeq;
use App\Platform\Database\Triggers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Identity\Accounts;
use Tests\Support\RefreshDatabase;
use Tests\Support\Schema;

/*
| The application's stand-ins for the triggers where the database user may not create them
| (TAALLAM_DB_TRIGGERS=false, shared hosting with binary logging). Runs only against a database
| migrated that way; TriggersTest covers the triggers themselves.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    if (Triggers::enabled()) {
        $this->markTestSkipped('triggers are on: TriggersTest covers them');
    }
});

it('has no triggers in the database', function (): void {
    expect(DB::select('select trigger_name from information_schema.triggers where trigger_schema = database()'))->toBe([]);
});

it('reserves change sequence values in blocks', function (): void {
    $first = ChangeSeq::next();
    $block = ChangeSeq::next(3);

    expect($block)->toBe($first + 1)
        ->and(ChangeSeq::next())->toBe($first + 4)
        ->and((int) DB::table('platform_change_seq')->where('id', 1)->value('value'))->toBe($first + 4);
});

it('gives every row a change sequence of its own when touched together', function (): void {
    DB::statement('SET FOREIGN_KEY_CHECKS = 0');
    try {
        $tenant = (string) Str::uuid7();
        $timetable = (string) Str::uuid7();
        $sample = array_map(fn (mixed $v): mixed => is_array($v) && isset($v['__json__']) ? $v['__json__'] : $v, Schema::flyway()['scheduling_timetable_entry']['sample']);
        foreach (range(1, 3) as $ignored) {
            DB::table('scheduling_timetable_entry')->insert([...$sample, 'id' => (string) Str::uuid7(), 'tenant_id' => $tenant, 'timetable_id' => $timetable,
                'period_slot_id' => (string) Str::uuid7(), 'change_seq' => 0]);
        }

        $touched = ChangeSeq::touch(DB::table('scheduling_timetable_entry')->where('timetable_id', $timetable), ['version' => 5]);
        $rows = DB::table('scheduling_timetable_entry')->where('timetable_id', $timetable)->orderBy('id')->get(['change_seq', 'version']);
    } finally {
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    }

    $seqs = $rows->pluck('change_seq')->map(intval(...))->all();
    expect($touched)->toBe(3)
        ->and($rows->pluck('version')->map(intval(...))->unique()->all())->toBe([5])
        ->and(array_unique($seqs))->toHaveCount(3)
        ->and($seqs[2] - $seqs[0])->toBe(2);
});

it('keeps the phone directory in step with the accounts through the model', function (): void {
    $tenant = Accounts::tenant()->id;
    $directory = fn (string $user): array => DB::table('identity_phone_directory')->where('user_id', $user)->pluck('phone_hash')->all();

    $user = Accounts::user($tenant, ['phone_e164' => '+201000000071']);
    $none = Accounts::user($tenant, ['phone_e164' => null]);
    expect($directory($user->id))->toBe([hash('sha256', '+201000000071')])
        ->and($directory($none->id))->toBe([]);

    Accounts::in($tenant, function () use ($user, $directory): void {
        $account = UserAccount::query()->findOrFail($user->id);
        $account->update(['phone_e164' => '+201000000072']);
        expect($directory($user->id))->toBe([hash('sha256', '+201000000072')]);

        $account->update(['display_name' => 'renamed']);
        expect($directory($user->id))->toBe([hash('sha256', '+201000000072')]);

        $account->delete();
        expect($directory($user->id))->toBe([]);

        $account->restore();
        expect($directory($user->id))->toBe([hash('sha256', '+201000000072')]);
    });
});
