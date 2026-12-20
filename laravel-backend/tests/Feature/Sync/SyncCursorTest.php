<?php

declare(strict_types=1);

use App\Modules\Scheduling\Calendar\CalendarTarget;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Sync\SyncCursor;

/*
| Cursors issued by the Kotlin backend stay valid (05 §11): `s:<seq>` base64url without padding, and the timetable's
| `t:<seq>:<fingerprint>` whose fingerprint is Java's String.hashCode in signed hex.
*/

it('reads and writes the Kotlin change-sequence cursor', function (): void {
    // Base64.getUrlEncoder().withoutPadding().encodeToString("s:42".toByteArray())
    expect(SyncCursor::encode(42))->toBe('czo0Mg')
        ->and(SyncCursor::decode('czo0Mg'))->toBe(42)
        ->and(SyncCursor::decode('czo0Mg=='))->toBe(42)
        ->and(SyncCursor::decode(null))->toBe(0)
        ->and(SyncCursor::decode(' '))->toBe(0)
        ->and(SyncCursor::encode(0))->toBe('czow');
});

it('refuses cursors that are not its own', function (string $cursor): void {
    expect(static fn (): int => SyncCursor::decode($cursor))->toThrow(DomainProblem::class, 'The sync cursor is not valid');
})->with(['garbage', 'czo', 'dDo1OmFi', 'czp4eXo', 'cz+0Mg', '!!!!']);

it('fingerprints a calendar target as Kotlin did', function (): void {
    // "abc".hashCode() == 96354 == 0x17862; ids are joined with commas after sorting each group.
    expect((new CalendarTarget(['abc']))->fingerprint())->toBe('17862')
        ->and((new CalendarTarget(['b', 'a'], ['c']))->fingerprint())->toBe((new CalendarTarget(['a', 'b'], ['c']))->fingerprint())
        // "a,b,c".hashCode() == 0x56c5dce
        ->and((new CalendarTarget(['a', 'b'], ['c']))->fingerprint())->toBe('56c5dce')
        // A negative hash prints with a minus sign: "zzzzzzzzzzzzzzzzzzzzzzzzzzzzzz".hashCode() == -0x115e6b40
        ->and((new CalendarTarget([str_repeat('z', 30)]))->fingerprint())->toBe('-115e6b40');
});
