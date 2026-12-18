<?php

declare(strict_types=1);

use App\Platform\Security\PermissionMatcher;

/* Port of the Kotlin PermissionMatcherTest. */
it('matches grants with wildcards as Kotlin does', function (string $granted, string $required, bool $expected): void {
    expect(PermissionMatcher::matches($granted, $required))->toBe($expected);
})->with([
    ['*', 'finance:invoice:create', true],
    ['finance:*', 'finance:invoice:create', true],
    ['finance:invoice:*', 'finance:invoice:create', true],
    ['finance:invoice:create', 'finance:invoice:create', true],
    ['finance:invoice:view', 'finance:invoice:create', false],
    ['grading:*', 'finance:invoice:create', false],
    ['finance:invoice', 'finance:invoice:create', false],
    ['academic:*:view', 'academic:year:view', true],
    ['academic:*:view', 'academic:year:create', false],
    ['academic:*:view', 'people:student:view', false],
    ['finance:*', 'finance', false],
    ['*', 'platform:tenant:view', false],
    ['platform:*', 'platform:tenant:view', true],
]);

it('checks a list of grants', function (): void {
    expect(PermissionMatcher::anyMatches(['grading:*', 'common:job:*'], 'common:job:view-any'))->toBeTrue()
        ->and(PermissionMatcher::anyMatches([], 'common:job:view-any'))->toBeFalse();
});
