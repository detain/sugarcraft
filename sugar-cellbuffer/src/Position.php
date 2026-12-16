<?php

declare(strict_types=1);

namespace SugarCraft\CellBuffer;

use SugarCraft\CellBuffer\Support\SerializedPayload;

/**
 * A 2-D coordinate in the buffer grid.
 *
 * Negative coordinates may be used for relative offsets (e.g., anchoring
 * a region at (-1, -1) to mean "one cell before the left/top edge").
 *
 * @readonly
 */
final class Position implements \JsonSerializable
{
    use SerializedPayload;

    public function __construct(
        /**
         * @deprecated the accessor is the canonical read surface (AGENTS.md
         * bare-accessor house law); the property stays published for
         * byte-compat with existing consumers. Use {@see self::col()}.
         */
        public readonly int $col,
        /** @deprecated use {@see self::row()} — canonical read surface. */
        public readonly int $row,
    ) {}

    public static function new(int $col, int $row): self
    {
        return new self($col, $row);
    }

    /** Column (0-based, horizontal axis). */
    public function col(): int { return $this->col; }

    /** Row (0-based, vertical axis). */
    public function row(): int { return $this->row; }

    /**
     * Value equality — the same coordinate spelled by a different call
     * site is the same place (consumer idiom: "did the selection move?").
     */
    public function equals(self $other): bool
    {
        return $this->col === $other->col() && $this->row === $other->row();
    }

    /**
     * Serialization hook for caching/IPC use cases.
     *
     * @return array{col: int, row: int}
     */
    public function __serialize(): array
    {
        return ['col' => $this->col, 'row' => $this->row];
    }

    /**
     * Unserialization hook for caching/IPC use cases.
     *
     * @param array{col: int, row: int} $data
     */
    public function __unserialize(array $data): void
    {
        // Direct initialization is legal for readonly properties inside
        // __unserialize (the object is fresh); no throwaway instance needed.
        // Both keys are required ints: the silent `(int)`-cast of a missing
        // key into the origin (0,0) — and of 'banana' into 0 — was a
        // tolerance the named refusals of SerializedPayload retire.
        $this->col = self::requireInt($data, 'col', 'Position');
        $this->row = self::requireInt($data, 'row', 'Position');
    }

    /**
     * JSON serialization support.
     *
     * @return array{col: int, row: int}
     */
    public function jsonSerialize(): array
    {
        return $this->__serialize();
    }
}
