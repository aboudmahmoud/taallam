<?php

declare(strict_types=1);

namespace App\Modules\Identity\Auth;

final readonly class DeviceInfo
{
    public function __construct(public ?string $deviceId, public ?string $deviceName, public ?string $ip) {}
}
