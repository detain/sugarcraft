<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Mode;

/**
 * Keyboard transmit state derived from the DEC private modes that
 * re-encode key presses: DECCKM (mode ?1) moves the cursor keys into
 * application mode (SS3-style codes), DECKPAM (mode ?3) does the same
 * for the numeric keypad. Mirrors xterm's key-transmit selection; this
 * is input-side state — the library emits nothing for it, consumers
 * decoding key bytes read the flags.
 */
final readonly class KeyEncoding
{
    public function __construct(
        public bool $appCursorKeys = false,
        public bool $appKeypad = false,
    ) {
    }

    public static function for(Mode $mode): self
    {
        return new self($mode->appCursorKeys, $mode->appKeypad);
    }

    public function appCursorKeys(): bool
    {
        return $this->appCursorKeys;
    }

    public function appKeypad(): bool
    {
        return $this->appKeypad;
    }

    public function equals(self $other): bool
    {
        return $this->appCursorKeys === $other->appCursorKeys
            && $this->appKeypad === $other->appKeypad;
    }
}
