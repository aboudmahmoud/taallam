<?php

declare(strict_types=1);

namespace App\Platform\Outbox;

use DateTimeImmutable;
use JsonSerializable;

/**
 * An immutable business fact published through the outbox (ADR-0003, Kotlin `DomainEvent`).
 * `jsonSerialize()` is the stored payload: the whole event, envelope fields included, as
 * Jackson wrote the Kotlin event object ({@see AbstractDomainEvent}).
 */
interface DomainEvent extends JsonSerializable
{
    public function eventId(): string;

    public function tenantId(): string;

    public function occurredAt(): DateTimeImmutable;

    public function aggregateType(): string;

    public function aggregateId(): string;

    /** Stable routing name, e.g. `people.student-enrolled`. */
    public function eventType(): string;
}
