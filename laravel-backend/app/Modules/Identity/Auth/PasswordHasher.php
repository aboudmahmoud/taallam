<?php

declare(strict_types=1);

namespace App\Modules\Identity\Auth;

use SensitiveParameter;

/**
 * Argon2id password hashes in the PHC string form that Spring's
 * `Argon2PasswordEncoder.defaultsForSpringSecurity_v5_8()` writes and reads
 * (`$argon2id$v=19$m=16384,t=2,p=1$<salt 16>$<hash 32>`), so hashes copied from the Kotlin
 * database verify here and the other way round (03 §6).
 *
 * Built on libsodium (`sodium_crypto_pwhash_str*`) instead of `password_hash(PASSWORD_ARGON2ID)`:
 * same format and parameters, and it does not depend on how PHP's own libargon2 was compiled
 * (on some builds it needs CPU instructions older servers lack). Hashes of other algorithms
 * (bcrypt) still verify through `password_verify`.
 */
final class PasswordHasher
{
    /** Spring's defaults: 2 iterations over 16 MiB, one lane. */
    private const int OPS_LIMIT = 2;

    private const int MEM_LIMIT = 16 * 1024 * 1024;

    public function hash(#[SensitiveParameter] string $password): string
    {
        return sodium_crypto_pwhash_str($password, self::OPS_LIMIT, self::MEM_LIMIT);
    }

    public function verify(#[SensitiveParameter] string $password, ?string $hash): bool
    {
        if ($hash === null || $hash === '') {
            return false;
        }
        if (str_starts_with($hash, '$argon2')) {
            return sodium_crypto_pwhash_str_verify($hash, $password);
        }

        return password_verify($password, $hash);
    }
}
