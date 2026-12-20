<?php

declare(strict_types=1);

namespace TBela\CSS\Wasm;

use Error;

/**
 * the entries of a result: read-only properties, set by Runtime::result()
 *
 * @internal
 */
trait Entries
{
    private array $entries = [];

    public function __get(string $name): mixed
    {
        if (!array_key_exists($name, $this->entries)) {
            throw new Error('Undefined property: ' . static::class . "::\$$name");
        }

        return $this->entries[$name];
    }

    public function __isset(string $name): bool
    {
        return isset($this->entries[$name]);
    }

    public function __set(string $name, mixed $value): void
    {
        throw new Error('Cannot modify readonly property ' . static::class . "::\$$name");
    }

    /** the properties as an array */
    public function toArray(): array
    {
        return $this->entries;
    }

    public function jsonSerialize(): mixed
    {
        return $this->entries;
    }

    public function __debugInfo(): array
    {
        return $this->entries;
    }
}
