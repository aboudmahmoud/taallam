<?php

declare(strict_types=1);

namespace App\Modules\Identity\Console;

use App\Modules\Identity\Tokens\EcJwk;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Prints a new EC P-256 private JWK for `TAALLAM_JWT_JWK` (local development and tests). A
 * production server keeps the key the Kotlin backend uses, so tokens stay valid across the move.
 */
#[Description('Print a new ES256 signing key (JWK) for TAALLAM_JWT_JWK')]
#[Signature('identity:generate-jwk {--kid= : key id (default: a random UUID)}')]
final class GenerateJwk extends Command
{
    public function handle(): int
    {
        $kid = $this->option('kid');
        $this->line(EcJwk::generate(is_string($kid) && $kid !== '' ? $kid : null)->toJson());

        return self::SUCCESS;
    }
}
