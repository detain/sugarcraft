<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Data;

/**
 * A live reading: the source defers to a callable every fetch.
 *
 * The callable is a reading, not a subscription — callers that want caching
 * wrap a memoizing closure here rather than adding a layer of invalidation.
 */
final class CallbackSource implements DataSource
{
    /** @var callable(): mixed */
    private $read;

    /** @param callable(): mixed $read */
    public function __construct(callable $read)
    {
        $this->read = $read;
    }

    /** @param callable(): mixed $read */
    public static function new(callable $read): self
    {
        return new self($read);
    }

    public function fetch(): mixed
    {
        return ($this->read)();
    }
}
