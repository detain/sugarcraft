<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Hover;

/**
 * The clickable the pointer rests on: its zone id and its box in FRAME
 * cells (1-based, inclusive), whichever registry it came from. Chat zones
 * are recorded against the chat's own sub-frame, so they arrive here
 * already moved by the zone origin; the overlay paints frame lines and must
 * not care which registry a box came from.
 */
final class HoverTarget
{
    private function __construct(
        public readonly string $id,
        public readonly int $x0,
        public readonly int $x1,
        public readonly int $y0,
        public readonly int $y1,
    ) {
    }

    public static function new(string $id, int $x0, int $x1, int $y0, int $y1): self
    {
        return new self($id, min($x0, $x1), max($x0, $x1), min($y0, $y1), max($y0, $y1));
    }

    /** Same zone over the same cells: moving inside it changes nothing on screen. */
    public function sameAs(?self $other): bool
    {
        return $other !== null
            && $other->id === $this->id
            && $other->x0 === $this->x0
            && $other->x1 === $this->x1
            && $other->y0 === $this->y0
            && $other->y1 === $this->y1;
    }
}
