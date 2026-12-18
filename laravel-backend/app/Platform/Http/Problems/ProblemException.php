<?php

declare(strict_types=1);

namespace App\Platform\Http\Problems;

use RuntimeException;
use Throwable;

/**
 * An error with a stable problem `code` (ADR-0005, 05 §5), rendered as
 * `application/problem+json` by {@see ProblemRenderer}.
 *
 * `getCode()` stays PHP's integer code; the problem code is {@see problemCode()}.
 */
abstract class ProblemException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $properties  extra problem members (e.g. `conflicts`)
     * @param  array<string, string>  $headers
     */
    public function __construct(
        private readonly string $problemCode,
        string $detail,
        private readonly array $properties = [],
        private readonly array $headers = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($detail, 0, $previous);
    }

    abstract public function status(): int;

    public function problemCode(): string
    {
        return $this->problemCode;
    }

    /** @return array<string, mixed> */
    public function properties(): array
    {
        return $this->properties;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headers;
    }
}
