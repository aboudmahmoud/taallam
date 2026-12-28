<?php

declare(strict_types=1);

namespace App\Modules\Notification\Api;

final readonly class PushMessage
{
    /** @param array<string, string> $data */
    public function __construct(public string $token, public string $title, public string $body, public array $data, public bool $critical) {}
}
