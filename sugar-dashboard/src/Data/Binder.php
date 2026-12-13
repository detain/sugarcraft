<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Data;

use InvalidArgumentException;

/**
 * An immutable name -> source map the render pass reads in one go.
 *
 * Panels ask the Binder for {@see values()} once per tick; the Binder pulls each
 * bound source exactly once per call and never caches, so freshness rules stay
 * with the sources themselves. Binding returns a new Binder — live panels holding
 * an old instance keep reading the old table until they are handed the new one.
 */
final class Binder
{
    /** @param array<string, DataSource> $bindings */
    private function __construct(private readonly array $bindings) {}

    public static function new(): self
    {
        return new self([]);
    }

    public function withBinding(string $key, DataSource $source): self
    {
        $bindings = $this->bindings;
        $bindings[$key] = $source;

        return new self($bindings);
    }

    public function withoutBinding(string $key): self
    {
        if (! isset($this->bindings[$key])) {
            throw new InvalidArgumentException("Binder has no binding named '{$key}'.");
        }

        $bindings = $this->bindings;
        unset($bindings[$key]);

        return new self($bindings);
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->bindings);
    }

    public function bound(string $key): bool
    {
        return isset($this->bindings[$key]);
    }

    /** @return array<string, mixed> */
    public function values(): array
    {
        $values = [];
        foreach ($this->bindings as $key => $source) {
            $values[$key] = $source->fetch();
        }

        return $values;
    }

    /** Conflicts resolve in the argument's favour — merging is "these win". */
    public function merge(self $other): self
    {
        return new self($other->bindings + $this->bindings);
    }
}
