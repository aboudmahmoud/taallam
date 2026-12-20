<?php

declare(strict_types=1);

use App\Platform\Crypto\FieldEncryptor;
use App\Platform\Crypto\InvalidCiphertext;
use App\Providers\PlatformServiceProvider;
use Illuminate\Support\Facades\Log;

/**
 * Compatibility with the Kotlin FieldEncryptor format. The vectors were built from the
 * documented format with an independent implementation (no JVM available; see
 * tests/Fixtures/crypto/generate_field_vectors.py).
 *
 * @return array<string, mixed>
 */
function fieldVectors(): array
{
    /** @var array<string, mixed> */
    return json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/crypto/field-encryptor-vectors.json'), true, flags: JSON_THROW_ON_ERROR);
}

it('decrypts every vector', function (): void {
    $v = fieldVectors();
    $encryptor = new FieldEncryptor($v['key']);

    foreach ($v['encrypt'] as $vector) {
        expect($encryptor->decrypt($vector['ciphertext']))->toBe($vector['plain']);
    }
});

it('produces the vector ciphertext for the same IV', function (): void {
    $v = fieldVectors();

    foreach ($v['encrypt'] as $vector) {
        $encryptor = new FieldEncryptor($v['key'], fn (int $length): string => (string) hex2bin($vector['iv']));
        expect($encryptor->encrypt($vector['plain']))->toBe($vector['ciphertext']);
    }
});

it('round-trips with a fresh IV every time', function (): void {
    $encryptor = new FieldEncryptor(FieldEncryptor::generateKey());

    $a = (string) $encryptor->encrypt('سر');
    $b = (string) $encryptor->encrypt('سر');

    expect($a)->not->toBe($b)
        ->and(base64_decode($a)[0])->toBe("\x01")
        ->and(strlen(base64_decode($a)))->toBe(1 + 12 + strlen('سر') + 16)
        ->and($encryptor->decrypt($a))->toBe('سر')
        ->and($encryptor->encrypt(null))->toBeNull()
        ->and($encryptor->decrypt(null))->toBeNull();
});

it('derives purpose keys and keyed hashes as Kotlin does', function (): void {
    $v = fieldVectors();
    $encryptor = new FieldEncryptor($v['key']);

    foreach ($v['derivedKeys'] as $label => $hex) {
        expect(bin2hex($encryptor->derivedKey((string) $label)))->toBe($hex);
    }
    foreach ($v['keyedHashes'] as $hash) {
        expect($encryptor->keyedHash($hash['label'], $hash['value']))->toBe($hash['hex']);
    }
});

it('refuses ciphertexts that do not authenticate or are not version 1', function (string $case): void {
    $v = fieldVectors();

    expect(fn (): ?string => (new FieldEncryptor($v['key']))->decrypt($v['invalid'][$case]))->toThrow(InvalidCiphertext::class);
})->with(['tampered', 'wrongVersion', 'truncated', 'notBase64']);

it('refuses a ciphertext under another key', function (): void {
    $v = fieldVectors();

    expect(fn (): ?string => (new FieldEncryptor(FieldEncryptor::generateKey()))->decrypt($v['encrypt'][1]['ciphertext']))
        ->toThrow(InvalidCiphertext::class, 'does not authenticate');
});

it('accepts only 32-byte base64 keys', function (string $key): void {
    expect(fn (): FieldEncryptor => new FieldEncryptor($key))->toThrow(InvalidArgumentException::class, 'Field key must be 32 bytes');
})->with([base64_encode(str_repeat('k', 16)), 'not base64!', '']);

it('requires the field key in production and uses an ephemeral key elsewhere', function (): void {
    config(['taallam.security.field_key' => '', 'taallam.mode' => 'production']);
    expect(fn (): FieldEncryptor => PlatformServiceProvider::fieldEncryptor())->toThrow(RuntimeException::class, 'Set TAALLAM_FIELD_KEY');

    Log::spy();
    config(['taallam.mode' => 'beta']);
    $ephemeral = PlatformServiceProvider::fieldEncryptor();
    expect($ephemeral->decrypt($ephemeral->encrypt('x')))->toBe('x');
    Log::shouldHaveReceived('warning')->once();

    config(['taallam.security.field_key' => fieldVectors()['key'], 'taallam.mode' => 'production']);
    expect(PlatformServiceProvider::fieldEncryptor()->decrypt(fieldVectors()['encrypt'][1]['ciphertext']))->toBe('29001011234567');
});
