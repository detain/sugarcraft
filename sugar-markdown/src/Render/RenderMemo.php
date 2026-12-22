<?php

declare(strict_types=1);

namespace SugarCraft\Markdown\Render;

/**
 * A string-keyed memo bounded in bytes, for pieces of a block that is still
 * arriving and is therefore rendered again for every chunk.
 *
 * Two generations: when the current one is full it becomes the old one, and an
 * entry read from the old one moves back. A growing block leaves an entry
 * behind for every length it had; those are never read again and go with the
 * old generation, while the finished parts stay.
 *
 * Mirrors no upstream symbol: glamour renders a whole document once.
 *
 * @internal
 */
final class RenderMemo
{
    /** Rough PHP overhead of one entry, so that many tiny ones count too. */
    private const ENTRY_BYTES = 100;

    /** @var array<string, string|int> */
    private array $current = [];

    /** @var array<string, string|int> */
    private array $old = [];

    private int $bytes = 0;

    private int $computed = 0;

    public function __construct(private readonly int $generationBytes = 1_048_576)
    {
    }

    /**
     * The value kept under $key, or what $compute returns, which is kept.
     *
     * @template T of string|int
     *
     * @param \Closure(): T $compute
     *
     * @return T
     */
    public function get(string $key, \Closure $compute): string|int
    {
        if (isset($this->current[$key])) {
            return $this->current[$key];
        }
        if (isset($this->old[$key])) {
            $value = $this->old[$key];
        } else {
            $value = $compute();
            $this->computed++;
        }

        $size = self::ENTRY_BYTES + \strlen($key) + (\is_string($value) ? \strlen($value) : 0);
        if ($this->bytes + $size > $this->generationBytes) {
            $this->old = $this->current;
            $this->current = [];
            $this->bytes = 0;
        }
        // A piece larger than a whole generation is not worth the memory.
        if ($size <= $this->generationBytes) {
            $this->current[$key] = $value;
            $this->bytes += $size;
        }

        return $value;
    }

    /** How many values had to be computed so far: the work counter tests read. */
    public function computed(): int
    {
        return $this->computed;
    }
}
