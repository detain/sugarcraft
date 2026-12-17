<?php

declare(strict_types=1);

namespace SugarCraft\Mouse;

/**
 * Immutable mouse event — x/y are 1-based terminal cell coordinates,
 * matching the coordinate space used by {@see Scanner::hit()}.
 *
 * Modeled on the mouse message bubblezone hit-tests against — that event
 * type belongs to bubbletea, not bubblezone, and reports 0-based
 * coordinates where this value object is 1-based like the rest of the
 * package (see {@see Zone::inBounds()}).
 */
final readonly class MouseEvent
{
    /**
     * House `::new()` factory - same signature as the public
     * constructor, which stays public for BC.
     */
    public static function new(int $x, int $y, int $button, MouseAction $action): self
    {
        return new self($x, $y, $button, $action);
    }

    public function __construct(
        public int $x,
        public int $y,
        public int $button,
        public MouseAction $action,
    ) {
    }

    /**
     * Convenience factory for a press event.
     */
    public static function press(int $x, int $y, int $button = 0): self
    {
        return new self($x, $y, $button, MouseAction::Press);
    }

    /**
     * Convenience factory for a release event.
     */
    public static function release(int $x, int $y, int $button = 0): self
    {
        return new self($x, $y, $button, MouseAction::Release);
    }

    /**
     * Convenience factory for a drag event.
     */
    public static function drag(int $x, int $y, int $button = 0): self
    {
        return new self($x, $y, $button, MouseAction::Drag);
    }

    /**
     * Convenience factory for a scroll event.
     */
    public static function scroll(int $x, int $y, int $button = 0): self
    {
        return new self($x, $y, $button, MouseAction::Scroll);
    }
}
