<?php

declare(strict_types=1);

namespace SugarCraft\Core\Msg;

use SugarCraft\Core\KeyType;
use SugarCraft\Core\Modifiers;
use SugarCraft\Core\Msg;

/**
 * A single keypress. For named keys (arrows, function keys, etc.) the
 * {@see $type} field is sufficient; for printable text {@see $type} is
 * {@see KeyType::Char} and {@see $rune} carries the character.
 *
 * The original `alt` / `ctrl` booleans remain for back-compat. New
 * code can use {@see modifiers()} to get the bundled
 * {@see Modifiers} value, or {@see text()} / {@see code()} as
 * v2-style aliases for `$rune` / `$type`.
 *
 * Intentionally non-final (sc-22 / finding sugar-core-043): the
 * kitty-family event classes — {@see KeyPressMsg}, {@see KeyReleaseMsg},
 * {@see KeyRepeatMsg} — extend it so legacy `instanceof KeyMsg`
 * handlers keep matching every key event, with the subtype classes as
 * the documented extension point for protocol-specific key events.
 */
class KeyMsg implements Msg, Modifiable
{
    /**
     * The accepted key-type / rune combos are {@see KeyType::Char} behind its
     * text, {@see KeyType::Space} behind `' '` — a space is text — and every
     * other named key behind `''`.
     *
     * The two degenerate shapes are legal rather than guarded
     * (sugar-core-068): `new KeyMsg(KeyType::Enter, 'x')` labels as `enter`
     * while {@see text()} answers `x`, and `new KeyMsg(KeyType::Char)` labels
     * as `''`. WHY no throw: `new <Msg>(...)` is the blessed construction
     * idiom for this family (see {@see Msg}), and both shapes already reach
     * this ctor through pass-through APIs the fleet cannot stop calling —
     * sugar-testing's `ScriptedInput::namedKey()` forwards a caller-supplied
     * rune to whichever named type it is handed. A guard would therefore
     * redden the caller of a helper rather than the producer that mis-set
     * the rune, and producers never mis-set it: the decoder gives a rune
     * only to Char and Space. Both edges are pinned as legal-with-note.
     *
     * @param KeyType $type  the logical key.
     * @param string  $rune  the text the keypress carries: the typed
     *                       character for {@see KeyType::Char}, `' '` for
     *                       {@see KeyType::Space}, `''` for every other
     *                       named key.
     * @param bool    $alt   Alt was held.
     * @param bool    $ctrl  Ctrl was held.
     * @param bool    $shift Shift was held.
     */
    public function __construct(
        public readonly KeyType $type,
        public readonly string $rune = '',
        public readonly bool $alt = false,
        public readonly bool $ctrl = false,
        public readonly bool $shift = false,
    ) {
    }

    /**
     * Human-readable label, e.g. "ctrl+c", "shift+up", "alt+a", "a". An
     * ASCII control byte carried in the rune is caret-rendered instead of
     * echoed — `^X` (the byte plus 0x40), so the chord typed Ctrl+\ reads
     * `^\`, Ctrl+_ reads `^_` and DEL reads `^?`.
     *
     * WHY (sugar-core-077): the legacy decoder hands 0x1C-0x1F over as bare
     * Char runes with `ctrl` unset, so an unescaped label printed a raw
     * control byte toward the terminal and no binding name could ever match
     * it. The stored flags stay exactly as the producer set them — letting
     * this method invent `ctrl` would hide the decoder-table gap, which the
     * runtime route fixes outside this class.
     */
    public function string(): string
    {
        $base = $this->type === KeyType::Char
            ? self::caretEscape($this->rune)
            : $this->type->value;
        $prefix = '';
        if ($this->ctrl) {
            $prefix .= 'ctrl+';
        }
        if ($this->alt) {
            $prefix .= 'alt+';
        }
        if ($this->shift) {
            $prefix .= 'shift+';
        }
        return $prefix . $base;
    }

    /**
     * v2-style alias for {@see $rune}: the literal text the user typed,
     * returned verbatim — so a printable char answers its character, a space
     * answers `' '`, and a named key answers `''`.
     *
     * WHY the rune and not a Char gate (sugar-core-054): the old body
     * returned '' for every non-Char type, which dropped the space the
     * decoder puts in `rune` for {@see KeyType::Space}. That wire shape is
     * what the fleet builds and what its binding tables fold into a token,
     * so the space is text and this accessor must answer it. Callers after
     * the physical key ask {@see code()}, which still answers the enum.
     */
    public function text(): string
    {
        return $this->rune;
    }

    /**
     * v2-style alias for {@see $type}: the logical key code.
     */
    public function code(): KeyType
    {
        return $this->type;
    }

    /**
     * Bundle the modifier flags into a single {@see Modifiers} value.
     *
     * Routed through {@see Modifiers::of()} (sugar-core-064) — the entry
     * point that class names for itself — so the key family picks up any
     * validation landing there instead of being the one leg that
     * constructor-calls past it. MouseMsg already bundles the same way.
     */
    public function modifiers(): Modifiers
    {
        return Modifiers::of(shift: $this->shift, alt: $this->alt, ctrl: $this->ctrl);
    }

    /**
     * {@inheritdoc}
     */
    public function has(int $modifier): bool
    {
        // Same call as MouseMsg::has(), so `$msg->has(Modifiers::CTRL)` reads
        // the same on a key press and a click, whatever the carrier stores.
        return $this->modifiers()->has($modifier);
    }

    /**
     * Caret-escape every ASCII control byte in $text (`^X`, the byte plus
     * 0x40; DEL as `^?`), leaving printable text untouched.
     *
     * WHY the walk is byte-safe: a byte below 0x20 can never sit inside a
     * well-formed UTF-8 sequence — continuation bytes are 0x80-0xBF — so
     * matching single control bytes cannot split a multibyte rune.
     */
    private static function caretEscape(string $text): string
    {
        if ($text === '' || preg_match('/[\x00-\x1f\x7f]/', $text) !== 1) {
            return $text;
        }

        return (string) preg_replace_callback(
            '/[\x00-\x1f\x7f]/',
            static fn (array $m): string => $m[0] === "\x7f" ? '^?' : '^' . \chr(\ord($m[0]) + 0x40),
            $text,
        );
    }
}
