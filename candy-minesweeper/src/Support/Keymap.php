<?php

declare(strict_types=1);

namespace SugarCraft\Minesweeper\Support;

use SugarCraft\Core\Keys\KeyBindings;

/**
 * The game's remappable verb vocabulary (P4-3b).
 *
 * One source of truth for what each gameplay verb answers to by default;
 * {@see load()} folds the player's own keys.json on top of it and Game
 * dispatches everything through the resulting {@see KeyBindings}. Every
 * id here is a lowercase-safe verb: the shared registry canonicalises
 * chords (parseChord() lowercases, chordOf() drops shift over printable
 * runes), so CapsLock and Shift arrive as the same press — exactly the
 * fold the hand-written gates used before the map existed.
 *
 * DECISION 2026-12-11 — 'S' (save) and 'L' (load) are deliberately NOT
 * map verbs. They ride uppercase runes precisely because their lowercase
 * twins are spoken for by plain keys ('l' steers the cursor, 's' must
 * stay inert so a slip never rewrites the savegame); a registry that
 * folds every chord to lowercase can never tell 'S' from 's', so the
 * case lives in Game's literal gates and these two keys are fixed
 * forever. Ctrl+C likewise stays the terminal's own contract — an
 * explicit gate above the map, never a remappable token.
 *
 * Divergence from the candy-flappy Keymap (its sibling in this program):
 * none of flappy's hand-rolled validation is repeated here. Core's
 * KeyBindings::fromFile() already enforces the file grammar (JSON
 * object, per-action chord lists, parseChord() rejection, the 40-byte
 * chord cap and the 1 MiB file cap), the slot policy (directory / FIFO /
 * symlink / unreadable all refused by lstat, never followed), and the
 * vocabulary door (a non-empty base declares the app's ids, so a
 * misspelled action throws instead of binding nothing) — and every
 * refusal is an InvalidArgumentException/RuntimeException already
 * localised through sugar-core's own keys.* catalog across all sixteen
 * locales. Inventing lib-local error strings on top would only fork
 * that vocabulary, so the earlier config.problem mint was withdrawn in
 * the same commit this class landed.
 */
final class Keymap
{
    /**
     * Default verb => chords, in dispatch order (actionFor() answers the
     * first match). Tokens are core's canonical names: the arrow keys
     * spell 'up'/'down'/'left'/'right', PgUp/PgDn spell 'pageup'/
     * 'pagedown', and the reveal pair is the Space key plus Enter.
     *
     * @var array<string,list<string>>
     */
    public const MAP = [
        'up'         => ['up', 'k'],
        'down'       => ['down', 'j'],
        'left'       => ['left', 'h'],
        'right'      => ['right', 'l'],
        'jumpStart'  => ['home'],
        'jumpEnd'    => ['end'],
        'pageUp'     => ['pageup'],
        'pageDown'   => ['pagedown'],
        'reveal'     => ['space', 'enter'],
        'flag'       => ['f'],
        'chord'      => ['c'],
        'restart'    => ['r'],
        'difficulty' => ['n'],
        'quit'       => ['q', 'escape'],
    ];

    private static ?KeyBindings $table = null;

    /**
     * The shipped default registry (memoised — bind() validates every
     * token, so building it can only succeed once, at first call).
     */
    public static function table(): KeyBindings
    {
        if (self::$table === null) {
            $keys = KeyBindings::new();
            foreach (self::MAP as $id => $tokens) {
                $keys = $keys->bind($id, $tokens);
            }
            self::$table = $keys;
        }

        return self::$table;
    }

    /**
     * The registry a session boots with: defaults when no slot is named
     * (or it is simply absent/blank — the first-run shape), the user's
     * overrides folded onto defaults otherwise. A broken slot THROWS
     * rather than half-applying: an unusable keys.json must never
     * silently strand a binding mid-map (the caller decides how loud to
     * be — the bin warns on stderr and boots on {@see table()}).
     */
    public static function load(?string $path): KeyBindings
    {
        if ($path === null || trim($path) === '') {
            return self::table();
        }

        return KeyBindings::fromFile($path, self::table());
    }
}
