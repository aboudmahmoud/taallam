<?php

declare(strict_types=1);

namespace App\Platform\Crypto;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Eloquent cast for a column holding a {@see FieldEncryptor} ciphertext: `'national_id_enc' =>
 * Encrypted::class`. Not Laravel's `encrypted` cast, whose format the Kotlin data does not use.
 *
 * @implements CastsAttributes<?string, ?string>
 */
final class Encrypted implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return is_string($value) ? resolve(FieldEncryptor::class)->decrypt($value) : null;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : resolve(FieldEncryptor::class)->encrypt($value);
    }
}
