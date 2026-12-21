<?php

declare(strict_types=1);

use App\Modules\Identity\Console\SetPassword;

it('reads a phone as the web sign-in page does', function (string $typed, ?string $e164): void {
    expect(SetPassword::e164($typed))->toBe($e164);
})->with([
    ['01012345678', '+201012345678'], ['1012345678', '+201012345678'], ['00201012345678', '+201012345678'],
    ['+201012345678', '+201012345678'], ['٠١٠١٢٣٤٥٦٧٨', '+201012345678'], ['010 1234 5678', '+201012345678'], ['12345', null], ['01312345678', null],
]);

it('reads the password from the first line of standard input', function (string $input, string $password): void {
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, $input);
    rewind($stream);

    expect(SetPassword::firstLine($stream))->toBe($password);
})->with([
    ['Server-Side-Pass-42', 'Server-Side-Pass-42'], ["Server-Side-Pass-42\n", 'Server-Side-Pass-42'], ["with spaces in it \r\nsecond", 'with spaces in it '], ['', ''],
]);
