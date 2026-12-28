<?php

declare(strict_types=1);

namespace App\Platform\Crypto;

use RuntimeException;

/** A stored ciphertext that cannot be decrypted (unknown version, truncated, wrong key, tampered). */
final class InvalidCiphertext extends RuntimeException {}
