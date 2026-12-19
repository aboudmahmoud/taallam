<?php

declare(strict_types=1);

namespace App\Platform\Search;

use JsonSerializable;

/** Contract schema SearchHit; the deep link is the record's path in the web app. */
final readonly class SearchHit implements JsonSerializable
{
    public function __construct(public string $type, public string $id, public string $title, public ?string $subtitle, public string $deepLink, public float $score) {}

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return ['type' => $this->type, 'id' => $this->id, 'title' => $this->title, 'subtitle' => $this->subtitle, 'deepLink' => $this->deepLink, 'score' => $this->score];
    }
}
