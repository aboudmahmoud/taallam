<?php

declare(strict_types=1);

use App\Modules\Identity\Console\SetPassword;

it('reads a phone as the web sign-in page does', function (string $typed, ?string $e164): void {
    expect(SetPassword::e164($typed))->toBe($e164);
})->with([
    ['01012345678', '+201012345678'], ['1012345678', '+201012345678'], ['00201012345678', '+201012345678'],
    ['+201012345678', '+201012345678'], ['٠١٠١٢٣٤٥٦٧٨', '+201012345678'], ['010 1234 5678', '+201012345678'], ['12345', null], ['01312345678', null],
]);
