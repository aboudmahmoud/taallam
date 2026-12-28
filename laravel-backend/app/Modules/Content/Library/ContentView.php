<?php

declare(strict_types=1);

namespace App\Modules\Content\Library;

use Carbon\CarbonImmutable;

/**
 * How the caller sees a content item (Kotlin `ContentService.View`): staff (owner, office, a teacher it is shared
 * with) see the draft; a student or parent sees the published version from `$visibleFrom`.
 */
final readonly class ContentView
{
    private function __construct(public bool $canEdit, public ?string $share, public ?CarbonImmutable $visibleFrom) {}

    public static function staff(bool $canEdit, ?string $share): self
    {
        return new self($canEdit, $share, null);
    }

    public static function learner(CarbonImmutable $visibleFrom): self
    {
        return new self(false, null, $visibleFrom);
    }

    public function isStaff(): bool
    {
        return $this->visibleFrom === null;
    }
}
