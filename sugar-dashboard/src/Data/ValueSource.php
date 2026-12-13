<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Data;

/**
 * A constant source: answers the same value every read.
 *
 * Useful as a seed for {@see ComputedSource} folds and as the stable side of a
 * {@see Binder::merge()} — the shapes that never move are worth naming.
 */
final class ValueSource implements DataSource
{
    public function __construct(private readonly mixed $value) {}

    public static function new(mixed $value): self
    {
        return new self($value);
    }

    public function fetch(): mixed
    {
        return $this->value;
    }

    public function value(): mixed
    {
        return $this->value;
    }
}
