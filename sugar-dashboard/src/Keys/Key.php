<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Keys;

use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;

/**
 * Represents a keyboard key combination.
 */
final class Key
{
    public function __construct(
        public readonly string $key,
        public readonly bool $ctrl = false,
        public readonly bool $alt = false,
        public readonly bool $shift = false,
    ) {}

    /**
     * Decode a core key message into the dashboard's key vocabulary.
     *
     * Why this bridge exists (D6, plan :214 "keyboard and mouse input"):
     * KeyMap registers chords as Key strings, but hosts receive decoded
     * input as Core\Msg\KeyMsg, and the README (:1070) promises the map
     * "dispatches decoded input through handle()". This decoder makes
     * that true without every host re-implementing the char-vs-named
     * split. Printables keep their rune verbatim — an uppercase glyph
     * carries its own shift, mirroring the core chord grammar — while
     * named keys use the enum case name, the display spelling the
     * roster stores.
     */
    public static function fromKeyMsg(KeyMsg $msg): self
    {
        if ($msg->type === KeyType::Char) {
            return new self($msg->rune, ctrl: $msg->ctrl, alt: $msg->alt, shift: $msg->shift);
        }

        return new self($msg->type->name, ctrl: $msg->ctrl, alt: $msg->alt, shift: $msg->shift);
    }

    /**
     * Create a key with Ctrl modifier.
     */
    public function withCtrl(): self
    {
        return new self($this->key, true, $this->alt, $this->shift);
    }

    /**
     * Create a key with Alt modifier.
     */
    public function withAlt(): self
    {
        return new self($this->key, $this->ctrl, true, $this->shift);
    }

    /**
     * Create a key with Shift modifier.
     */
    public function withShift(): self
    {
        return new self($this->key, $this->ctrl, $this->alt, true);
    }

    /**
     * Get the normalized key string representation.
     */
    public function toString(): string
    {
        $parts = [];
        if ($this->ctrl) {
            $parts[] = 'Ctrl';
        }
        if ($this->alt) {
            $parts[] = 'Alt';
        }
        if ($this->shift) {
            $parts[] = 'Shift';
        }
        $parts[] = self::displayBase($this->key);
        return implode('+', $parts);
    }

    /**
     * Display spelling for a key base.
     *
     * Single characters keep the historical upper-case glyph (the
     * dormant roster and its pins were built on 'A', 'Q'). Multi-char
     * names canonize to the core enum case spelling — 'tab' to 'Tab',
     * 'f5' to 'F5', 'pageup' to 'PageUp' — so a chord registered as
     * on('tab') and a decoded KeyMsg(Tab) land on one string instead
     * of silently missing each other on case.
     */
    private static function displayBase(string $base): string
    {
        if (strlen($base) === 1) {
            return strtoupper($base);
        }

        return KeyType::tryFrom(strtolower($base))?->name ?? strtoupper($base);
    }

    /**
     * Check if this key matches a given key string and modifiers.
     */
    public function matches(string $key, bool $ctrl = false, bool $alt = false, bool $shift = false): bool
    {
        return $this->key === $key
            && $this->ctrl === $ctrl
            && $this->alt === $alt
            && $this->shift === $shift;
    }
}
