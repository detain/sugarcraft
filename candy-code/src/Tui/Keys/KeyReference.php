<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Keys;

use SugarCraft\Core\KeyType;
use SugarCraft\Core\Keys\KeyBindings;
use SugarCraft\Core\Msg\KeyMsg;
use Throwable;

use function array_key_exists;
use function in_array;
use function mb_strtolower;
use function strtr;

/**
 * The chord reference bridge: one place where candy-code's shipped keybinding
 * labels (the `$keys` column of {@see \SugarCraft\Code\Commands\KeyBindingRegistry}
 * rows) become sugar-core {@see KeyBindings} chord tokens, and where a live
 * {@see KeyMsg} is asked which shipped action it actuates.
 *
 * Why this exists: the registry rows are the SINGLE SOURCE OF TRUTH for every
 * key the app claims (the reference screen, KeyboardHandler's pane-shell claim
 * sets, and KeyBindingDriftTest's live presses all derive from them). Before
 * CC2-KEYS each consumer hand-rolled its own label/rune comparison; sugar-core
 * already ships the canonical chord algebra (`[ctrl+][alt+][shift+]<base>`,
 * lowercase, mods in ctrl/alt/shift order, exact-match since P2-1). KeyBinding
 * and the Chat key handler now ask THIS class instead of re-parsing.
 *
 * Label forms that do NOT describe one press stay null here, exactly as they
 * were null in the hand-rolled matcher: duals ('↑ / ↓'), sequences ('Esc Esc'),
 * ranges ('Alt+1…9'), mouse gestures, and prose. Those actions keep their
 * inline gate behavior (legacy fallback law, CC2-KEYS): an action with no
 * single chord is matched by the arm that ships it, never through the stack.
 *
 * The stack is built from SHIPPED labels, not user overrides: override/
 * suppression rewriting rides upstream at {@see \SugarCraft\Code\Commands\KeyBindingRegistry::aliasPress()}
 * (the funnel App::handleKey() runs before dispatch), so by the time a gate
 * asks us, the message already speaks shipped grammar.
 */
final class KeyReference
{
    /**
     * Reference-screen glyphs normalized to sugar-core token spellings before
     * parse. candy-code labels arrows as '↑'/'↓'/'←'/'→' where sugar-core's
     * ALIASES table knows only the 'up'/'down'/'left'/'right' spellings.
     */
    public const GLYPH_TOKENS = ['↑' => 'up', '↓' => 'down', '←' => 'left', '→' => 'right'];

    /** @var array<string,?string> label => chord (null = not a single press) */
    private static array $chordMemo = [];

    /** @var ?KeyBindings registry keyed by shipped binding id */
    private static ?KeyBindings $bindings = null;

    /**
     * The shipped bindings as a sugar-core registry: every LIVE registry row
     * whose label describes a single chord, keyed by its binding id.
     */
    public static function bindings(): KeyBindings
    {
        if (self::$bindings !== null) {
            return self::$bindings;
        }

        $actions = [];
        foreach (\SugarCraft\Code\Commands\KeyBindingRegistry::live() as $row) {
            $chord = self::chordForLabel($row->keys);
            if ($chord !== null) {
                $actions[$row->id] = [$chord];
            }
        }

        return self::$bindings = KeyBindings::fromMap($actions);
    }

    /**
     * Canonical chord id for a shipped `$keys` label, or null when the label
     * does not describe exactly one press. Null (never an exception) is the
     * contract consumers depend on: KeyBinding::parseChord() and the launch
     * validator both branch on absence.
     */
    public static function chordForLabel(string $label): ?string
    {
        if (array_key_exists($label, self::$chordMemo)) {
            return self::$chordMemo[$label];
        }

        return self::$chordMemo[$label] = self::parse($label);
    }

    /** Does this keystroke actuate the shipped binding `$id`? Chord-exact. */
    public static function presses(KeyMsg $msg, string $id): bool
    {
        return self::bindings()->matches($msg, $id);
    }

    /**
     * Does this keystroke actuate the shipped binding `$id` on the LEGACY
     * chord-exact lane, or match its row's declared modifier set the way the
     * pre-CC2-KEYS inline gates did?
     *
     * Two lanes, in order:
     *  1. {@see presses()} — the canonical sugar-core chord (shift folded over
     *     printables, exact mods otherwise).
     *  2. the legacy ctrl-lane — every modifier the ROW names must be present
     *     on the press; extra modifiers are ignored, exactly as the hand-rolled
     *     `$msg->ctrl && $msg->rune === 'p'` arms did. A row with no single
     *     chord (dual/sequence/range labels) answers false here, so those
     *     actions keep their inline gate behavior (legacy fallback law).
     *
     * Chat's ctrl-chord arms convert through THIS method, never presses():
     * the pre-4c handlers accept Alt+Ctrl+P the same as Ctrl+P, and a
     * conversion that narrowed that would be a user-visible diff (§5a).
     */
    public static function binds(KeyMsg $msg, string $id): bool
    {
        if (self::presses($msg, $id)) {
            return true;
        }

        $binding = \SugarCraft\Code\Commands\KeyBindingRegistry::byId($id);
        if ($binding === null) {
            return false;
        }

        $chord = self::chordForLabel($binding->keys);
        if ($chord === null) {
            return false;
        }

        $parts = explode('+', $chord);
        $base = (string) array_pop($parts);

        foreach (['ctrl', 'alt', 'shift'] as $modifier) {
            if (in_array($modifier, $parts, true) && !self::modifierSet($modifier, $msg)) {
                return false;
            }
        }

        if ($base === 'space') {
            return $msg->type === KeyType::Space || ($msg->type === KeyType::Char && $msg->rune === ' ');
        }

        if (KeyType::tryFrom($base) !== null && $base !== KeyType::Char->value) {
            return $msg->type->value === $base;
        }

        return $msg->type === KeyType::Char && mb_strtolower($msg->rune) === $base;
    }

    private static function modifierSet(string $modifier, KeyMsg $msg): bool
    {
        return match ($modifier) {
            'ctrl' => $msg->ctrl,
            'alt' => $msg->alt,
            'shift' => $msg->shift,
            default => false,
        };
    }

    /** Which shipped binding (declared-row order) this keystroke actuates. */
    public static function actionFor(KeyMsg $msg): ?string
    {
        return self::bindings()->actionFor($msg);
    }

    /** The canonical press id of a live keystroke (mod order, lowercase). */
    public static function pressId(KeyMsg $msg): string
    {
        return KeyBindings::chordOf($msg);
    }

    /** Test seam: rebuild everything from the current registry state. */
    public static function reset(): void
    {
        self::$chordMemo = [];
        self::$bindings = null;
    }

    private static function parse(string $label): ?string
    {
        // Preserve the shipped null-semantics: sugar-core maps the lone space
        // char to 'space', candy-code labels never meant that; empty, and any
        // label carrying a space/tab/'…', is not a single press.
        if ($label === '' || strtr($label, [' ' => '', "\t" => '', '…' => '']) !== $label) {
            return null;
        }

        try {
            return KeyBindings::parseChord(mb_strtolower(strtr($label, self::GLYPH_TOKENS)));
        } catch (Throwable) {
            return null;
        }
    }
}
