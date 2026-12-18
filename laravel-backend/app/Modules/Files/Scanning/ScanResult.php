<?php

declare(strict_types=1);

namespace App\Modules\Files\Scanning;

/** Outcome of a malware scan: clean, or infected with a named signature. */
final readonly class ScanResult
{
    private function __construct(public ?string $signature) {}

    public static function clean(): self
    {
        return new self(null);
    }

    public static function infected(string $signature): self
    {
        return new self($signature);
    }

    public function isClean(): bool
    {
        return $this->signature === null;
    }
}
