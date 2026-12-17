<?php

declare(strict_types=1);

namespace SugarCraft\Mouse;

use SugarCraft\Core\MouseAction as CoreAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseMsg;
use SugarCraft\Core\Msg\MouseMotionMsg;
use SugarCraft\Core\Msg\MouseReleaseMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;

/**
 * Immutable mouse event — x/y are 1-based terminal cell coordinates,
 * matching the coordinate space used by {@see Scanner::hit()}.
 *
 * Modeled on the mouse message bubblezone hit-tests against — that event
 * type belongs to bubbletea, not bubblezone, and reports 0-based
 * coordinates where this value object is 1-based like the rest of the
 * package (see {@see Zone::inBounds()}).
 *
 * Verification basis (by clone, 2026-12-17): lrstanley/bubblezone @ master
 * 3179700 (190 revisions + tag v1.0.0) ships no event type of its own —
 * `git log --all -S 'type MouseEvent'` is empty across its history; it
 * consumes `tea.MouseMsg`. The analog is charmbracelet/bubbletea @ v1.3.4
 * `mouse.go:17`, whose coordinates are 0-based (`parseSGRMouseEvent`,
 * mouse.go:196-198: "We subtract 1 to normalize it to (0,0)"; the X10 path
 * does the same at :217-219; v2.4.1's docblock still reads "The X and Y
 * coordinates are zero-based"). This port is deliberately 1-based — the
 * divergence stated above — and it drops upstream's Shift/Alt/Ctrl
 * modifiers: the primitive layer never carries them (core's
 * {@see MouseMsg} does).
 */
final readonly class MouseEvent
{
    /**
     * House `::new()` factory - same signature as the public
     * constructor, which stays public for BC.
     *
     * @param int $x Terminal column (1-based) — (col, row) order.
     * @param int $y Terminal row (1-based) — (col, row) order.
     */
    public static function new(int $x, int $y, int $button, PrimitiveAction $action): self
    {
        return new self($x, $y, $button, $action);
    }

    /**
     * Terminal (x, y) is (col, row) order — the transpose into the
     * row-first Selection island belongs to {@see Selection::beginEvent()},
     * never to a hand-rolled call site.
     *
     * @param int $x Terminal column (1-based) — (col, row) order.
     * @param int $y Terminal row (1-based) — (col, row) order.
     */
    public function __construct(
        public int $x,
        public int $y,
        public int $button,
        public PrimitiveAction $action,
    ) {
    }

    /**
     * Convenience factory for a press event.
     *
     * @param int $x Terminal column (1-based) — (col, row) order.
     * @param int $y Terminal row (1-based) — (col, row) order.
     */
    public static function press(int $x, int $y, int $button = 0): self
    {
        return new self($x, $y, $button, PrimitiveAction::Press);
    }

    /**
     * Convenience factory for a release event.
     *
     * @param int $x Terminal column (1-based) — (col, row) order.
     * @param int $y Terminal row (1-based) — (col, row) order.
     */
    public static function release(int $x, int $y, int $button = 0): self
    {
        return new self($x, $y, $button, PrimitiveAction::Release);
    }

    /**
     * Convenience factory for a drag event.
     *
     * @param int $x Terminal column (1-based) — (col, row) order.
     * @param int $y Terminal row (1-based) — (col, row) order.
     */
    public static function drag(int $x, int $y, int $button = 0): self
    {
        return new self($x, $y, $button, PrimitiveAction::Drag);
    }

    /**
     * Convenience factory for a scroll event.
     *
     * @param int $x Terminal column (1-based) — (col, row) order.
     * @param int $y Terminal row (1-based) — (col, row) order.
     */
    public static function scroll(int $x, int $y, int $button = 0): self
    {
        return new self($x, $y, $button, PrimitiveAction::Scroll);
    }

    /**
     * The inverse of {@see \SugarCraft\Mouse\Zones\Zone::toMouseEvent()} —
     * translate a primitive event into the core wire vocabulary so a hand
     * built {@see MouseEvent} can be replayed through the Zones layer
     * (trackers, Manager) without the caller re-spelling the enums by hand.
     *
     * Buttons map the X10 numbers this enum's constants carry onto
     * {@see MouseButton}; a number outside the spelled set cannot name a
     * core button, so it throws rather than silently becoming Left (the
     * forward bridge's lenient default is a wire-decoder convenience, not a
     * contract to reuse here). Actions map onto the concrete core message
     * subclasses: Press → {@see MouseClickMsg}, Release →
     * {@see MouseReleaseMsg}, Drag → {@see MouseMotionMsg} (core has no
     * "drag" action; held motion is its spelling), Scroll →
     * {@see MouseWheelMsg} carrying action Press — the exact shape core's
     * own reader emits, which is what makes the round trip through
     * `toMouseEvent()` faithful.
     *
     * Core's shift/alt/ctrl flags come back false: the primitive layer
     * never carries modifiers (they are stripped at decode, see README), so
     * the bridge cannot invent them.
     */
    public static function fromMouseEvent(self $event): MouseMsg
    {
        $button = match ($event->button) {
            PrimitiveAction::BUTTON_LEFT => MouseButton::Left,
            PrimitiveAction::BUTTON_MIDDLE => MouseButton::Middle,
            PrimitiveAction::BUTTON_RIGHT => MouseButton::Right,
            PrimitiveAction::BUTTON_WHEEL_UP => MouseButton::WheelUp,
            PrimitiveAction::BUTTON_WHEEL_DOWN => MouseButton::WheelDown,
            default => throw new \InvalidArgumentException(
                "MouseEvent button {$event->button} is not an X10 button this package spells (0/1/2/64/65)"
            ),
        };

        return match ($event->action) {
            PrimitiveAction::Press => new MouseClickMsg($event->x, $event->y, $button, CoreAction::Press),
            PrimitiveAction::Release => new MouseReleaseMsg($event->x, $event->y, $button, CoreAction::Release),
            PrimitiveAction::Drag => new MouseMotionMsg($event->x, $event->y, $button, CoreAction::Motion),
            PrimitiveAction::Scroll => new MouseWheelMsg($event->x, $event->y, $button, CoreAction::Press),
        };
    }
}
