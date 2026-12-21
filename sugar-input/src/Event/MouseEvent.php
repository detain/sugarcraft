<?php

declare(strict_types=1);

namespace SugarCraft\Input\Event;

use SugarCraft\Input\Event;
use SugarCraft\Input\KeyModifier;

/**
 * A mouse event (SGR 1006/1016, urxvt 1015, X10 1000).
 *
 * Mirrors charmbracelet/bubbletea's `tea.MouseMsg` (mouse.go).
 *
 * Instances are immutable value objects: every field is fixed at construction.
 */
final readonly class MouseEvent implements Event
{
    /**
     * Mouse button identifiers. Buttons 0/1/2 are the press buttons; 3 is the
     * "no button / release" code of the X10 button space — mode 1000 and its
     * numeric twin urxvt 1015, which carry no final-byte distinction. SGR
     * 1006/1016 instead signals release with the final 'm' byte while keeping
     * the real button number, so an SGR 'M' frame whose button bits read 3
     * (35 = 32|3) is a button-less motion frame — a drag, never a release.
     */
    const BUTTON_LEFT   = 0;
    const BUTTON_MIDDLE = 1;
    const BUTTON_RIGHT  = 2;
    const BUTTON_RELEASE = 3;  // X10/1015 release code only (SGR uses final 'm')

    /**
     * Normalized wheel codes. The scroll factories store these in `$button`
     * (wire codes 64/65/66/67 arrive +32), and the SGR/X10 decoder path
     * produces them through those factories — so consumers can match the
     * direction against this vocabulary instead of bare integers.
     */
    const BUTTON_SCROLL_UP    = 96;
    const BUTTON_SCROLL_DOWN  = 97;
    const BUTTON_SCROLL_LEFT  = 98;
    const BUTTON_SCROLL_RIGHT = 99;

    /**
     * Mouse action types.
     */
    const ACTION_PRESS   = 'press';
    const ACTION_RELEASE = 'release';
    const ACTION_DRAG    = 'drag';
    const ACTION_SCROLL  = 'scroll';

    /**
     * The coordinate law for wire-minted events: columns and rows are
     * 1-based, and a frame whose x or y falls outside 1..65535 is refused
     * as a counted drop — never floored, never clamped into an event. SGR
     * and urxvt-1015 digit runs saturate toward PHP_INT_MAX past the 9th
     * digit, and the X10 payload byte 0x20 de-biases to column 0; both are
     * forgeries, not positions. The law is enforced at the parse boundary
     * (EscapeDecoder::mouseFromButtonCode consults these constants), not in
     * the constructor, because direct callers legitimately carry 0 as an
     * out-of-frame miss sentinel (sugar-readline routes clicks above the
     * painted region) — a throw here would fold that sentinel into a crash.
     */
    const MIN_COORD = 1;
    const MAX_COORD = 65535;

    /**
     * @param int          $x         Column (1-based, matches terminal coordinates;
     *                                wire frames breaking the MIN_COORD..MAX_COORD
     *                                law arrive as a counted drop, never as an
     *                                event — see the constants)
     * @param int          $y         Row (1-based; same coordinate law)
     * @param int          $button    Button index (0=left, 1=middle, 2=right;
     *                                3 = X10 release code) or normalized wheel
     *                                code 96-99 (see the scroll factories)
     * @param string       $action    press|release|drag|scroll — one of the ACTION_* constants
     * @param KeyModifier  $modifiers Modifiers held during the event
     */
    public function __construct(
        public int $x,
        public int $y,
        public int $button,
        public string $action,
        public KeyModifier $modifiers,
    ) {
        // Parse-don't-validate at the boundary: an unknown action string means
        // a caller invented vocabulary this class does not model.
        if (!in_array($action, [self::ACTION_PRESS, self::ACTION_RELEASE, self::ACTION_DRAG, self::ACTION_SCROLL], true)) {
            throw new \InvalidArgumentException(sprintf(
                'Unknown mouse action "%s"; expected one of press, release, drag, scroll.',
                $action,
            ));
        }
    }

    public function isScroll(): bool
    {
        return $this->action === self::ACTION_SCROLL;
    }

    /**
     * The scroll direction for a scroll event — one of the BUTTON_SCROLL_*
     * constants — or null for any press/release/drag event.
     */
    public function scrollDirection(): ?int
    {
        return $this->isScroll() ? $this->button : null;
    }

    /** Scroll up — wire button code 64 (SGR/X10), normalized to stored code 96. */
    public static function scrollUp(int $x, int $y, ?KeyModifier $modifiers = null): self
    {
        return new self($x, $y, 96, self::ACTION_SCROLL, $modifiers ?? KeyModifier::none());
    }

    /** Scroll down — wire button code 65 (SGR/X10), normalized to stored code 97. */
    public static function scrollDown(int $x, int $y, ?KeyModifier $modifiers = null): self
    {
        return new self($x, $y, 97, self::ACTION_SCROLL, $modifiers ?? KeyModifier::none());
    }

    /** Horizontal wheel left — wire button code 66 (SGR/X10), stored as 98. */
    public static function scrollLeft(int $x, int $y, ?KeyModifier $modifiers = null): self
    {
        return new self($x, $y, 98, self::ACTION_SCROLL, $modifiers ?? KeyModifier::none());
    }

    /** Horizontal wheel right — wire button code 67 (SGR/X10), stored as 99. */
    public static function scrollRight(int $x, int $y, ?KeyModifier $modifiers = null): self
    {
        return new self($x, $y, 99, self::ACTION_SCROLL, $modifiers ?? KeyModifier::none());
    }
}
