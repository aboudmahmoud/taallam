<?php

declare(strict_types=1);

namespace App\Modules\Files\Api;

use DateTimeImmutable;

/** A signed download link and the moment it stops working. */
final readonly class SignedFileLink
{
    public function __construct(public string $url, public DateTimeImmutable $expiresAt) {}
}
