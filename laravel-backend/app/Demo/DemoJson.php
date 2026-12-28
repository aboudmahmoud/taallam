<?php

declare(strict_types=1);

namespace App\Demo;

use RuntimeException;

/** An answer of the API, read by dotted paths. A path that is not there is an error, not a silent null. */
final readonly class DemoJson
{
    public function __construct(private mixed $value) {}

    public function raw(?string $path = null): mixed
    {
        return $path === null ? $this->value : data_get($this->value, $path);
    }

    public function id(): string
    {
        return $this->text('id');
    }

    public function text(string $path): string
    {
        $v = $this->raw($path);

        return is_scalar($v) ? (string) $v : throw new RuntimeException("No value at {$path}");
    }

    public function int(string $path): int
    {
        return (int) $this->text($path);
    }

    /** @return list<self> the items at the path; an object with `items` is a page of them */
    public function items(?string $path = null): array
    {
        $v = $this->raw($path);
        if (is_array($v) && isset($v['items']) && is_array($v['items'])) {
            $v = $v['items'];
        }

        return is_array($v) ? array_values(array_map(static fn (mixed $i): self => new self($i), $v)) : [];
    }

    /** @return array<string, string> `$key` => id of every item */
    public function idsBy(string $key): array
    {
        $out = [];
        foreach ($this->items() as $i) {
            $out[$i->text($key)] = $i->id();
        }

        return $out;
    }
}
