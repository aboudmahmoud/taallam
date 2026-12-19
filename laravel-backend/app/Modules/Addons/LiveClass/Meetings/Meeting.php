<?php

declare(strict_types=1);

namespace App\Modules\Addons\LiveClass\Meetings;

/** A meeting a provider opened (Kotlin `Meeting`): the provider's reference, the join link and the host link. */
final readonly class Meeting
{
    public function __construct(public ?string $ref, public string $joinUrl, public string $hostUrl) {}
}
