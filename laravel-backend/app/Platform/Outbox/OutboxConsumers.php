<?php

declare(strict_types=1);

namespace App\Platform\Outbox;

use InvalidArgumentException;
use LogicException;

/** Registry of outbox consumers; modules register theirs from their service provider. */
final class OutboxConsumers
{
    /** @var array<string, class-string<OutboxConsumer>> name => class */
    private array $consumers = [];

    /** @param class-string<OutboxConsumer> $class */
    public function register(string $class): void
    {
        if (! is_subclass_of($class, OutboxConsumer::class)) {
            throw new InvalidArgumentException("{$class} is not an outbox consumer");
        }
        $name = $class::name();
        if ($name === '' || strlen($name) > 255) {
            throw new InvalidArgumentException("Consumer name of {$class} must be 1–255 characters");
        }
        if (isset($this->consumers[$name]) && $this->consumers[$name] !== $class) {
            throw new LogicException("Consumer name {$name} is used by {$this->consumers[$name]} and {$class}");
        }
        $this->consumers[$name] = $class;
    }

    /** @return list<string> names of the consumers of this event type */
    public function for(string $eventType): array
    {
        $names = [];
        foreach ($this->consumers as $name => $class) {
            $types = $class::eventTypes();
            if (in_array('*', $types, true) || in_array($eventType, $types, true)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    public function resolve(string $name): OutboxConsumer
    {
        $class = $this->consumers[$name] ?? throw new LogicException("Unknown outbox consumer {$name}");

        return resolve($class);
    }
}
