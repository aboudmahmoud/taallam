<?php

declare(strict_types=1);

namespace App\Modules\Identity\Tokens;

use DateTimeImmutable;
use Lcobucci\JWT\Token;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint;
use Lcobucci\JWT\Validation\ConstraintViolation;

/**
 * Spring's `JwtTimestampValidator`: `exp` must not have passed and `nbf` must have come, each with
 * a clock skew; `iat` is not checked (lcobucci's ValidAt constraints would also refuse a token
 * issued "in the future" by a server whose clock runs ahead).
 */
final readonly class ValidTimestamps implements Constraint
{
    public function __construct(private DateTimeImmutable $now, private int $skewSeconds) {}

    public function assert(Token $token): void
    {
        if (! $token instanceof UnencryptedToken) {
            throw ConstraintViolation::error('The token is not readable', $this);
        }
        $expires = $token->claims()->get('exp');
        if ($expires instanceof DateTimeImmutable && $this->now->modify("-{$this->skewSeconds} seconds") > $expires) {
            throw ConstraintViolation::error('The token is expired', $this);
        }
        $notBefore = $token->claims()->get('nbf');
        if ($notBefore instanceof DateTimeImmutable && $this->now->modify("+{$this->skewSeconds} seconds") < $notBefore) {
            throw ConstraintViolation::error('The token cannot be used yet', $this);
        }
    }
}
