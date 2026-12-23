<?php

declare(strict_types=1);

namespace SugarCraft\Flappy\Support;

use SugarCraft\Core\Keys\KeyBindings;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\KeyReleaseMsg;
use SugarCraft\Core\Msg\KeyRepeatMsg;
use SugarCraft\Core\Util\AtomicJsonFile;
use SugarCraft\Flappy\Lang;
use RuntimeException;

/**
 * The shipped key table plus the dispatcher that consults it (P4-3c).
 * Three verbs, folded out of the hand-written runes Game::update() used
 * to match inline: flap (space/enter/up/w), quit (q/esc/ctrl+c) and
 * restart (r). The defaults reproduce the old gates token for token, so
 * the shipped keyboard experience is unchanged; the point of the table
 * is the user file {@see load()} that rebinds it — the keymap
 * customization leg of UPSTREAM-PLAN §"candy-flappy".
 *
 * The file is deliberately permissive about WHICH ids appear (naming an
 * action the game does not dispatch is inert, not an error) and strict
 * about SHAPE and VOCABULARY, refusing loudly rather than half-applying
 * a malformed map: a typo in a key file must not silently strand a
 * binding mid-session (the candy-tetris-032 lesson — 'spce' for 'space'
 * loaded "valid", bound nothing, and a stranded begin locks the player
 * behind the first-run card). The law reaches past names to collisions:
 * dispatch is the fixed chain quit, then restart, then flap, so a token
 * two actions both answer would starve the lower one silently — the
 * loader refuses a cross-action collision too, naming the token and
 * both ids. An inert id colliding with a shipped token is refused on
 * the same door: the likeliest reading of a misspelled id wearing a
 * real key is a typo for the action it shadows. The granularity is the
 * fold's own: one colliding token throws before anything is returned,
 * so the bin's warn-and-shipped-table route drops the file's EVERY
 * override, never half a map.
 *
 * A missing file is the defaults — byte for byte, no notices. An
 * unreadable one costs the session its overrides, not its game: the
 * binary catches the throw, warns on stderr, and boots the shipped
 * table. A slot occupied by anything other than a plain file (symlink,
 * socket, FIFO) counts as unreadable: refused by name, never followed,
 * never opened.
 *
 * Mirrors candy-tetris Support\Bindings + Support\KeyMap (the sibling
 * app's shipped loader) per the P4-3 keymap family.
 */
final class Keymap
{
    /**
     * The shipped action table: every flap chord the old inline gate
     * answered, every quit chord (the three-way q/Esc/Ctrl+C), restart.
     * Bare tokens live under the registry's chord-exact semantics — the
     * ctrl arm of {@see actuates()} owns the Ctrl+C quit and the
     * ctrl-gate that keeps Ctrl+Q/Ctrl+W/Ctrl+Enter inert.
     *
     * @var array<string, list<string>>
     */
    public const MAP = [
        'flap' => ['space', 'enter', 'up', 'w'],
        'quit' => ['q', 'escape', 'ctrl+c'],
        'restart' => ['r'],
    ];

    /**
     * Longest binding token the loader accepts, in bytes. Named keys are
     * short words ('backspace' is the widest the decoder emits); a single
     * character rune costs at most four bytes. Anything past this ceiling
     * is not a key name — same door as the sibling tetris loader.
     */
    private const MAX_TOKEN_BYTES = 32;

    private static ?KeyBindings $defaultTable = null;

    /**
     * The shipped table, built once per process.
     */
    public static function table(): KeyBindings
    {
        return self::$defaultTable ??= KeyBindings::fromMap(self::MAP);
    }

    /**
     * Does $msg actuate action $id under $keys?
     *
     * The registry's own matches() is chord-exact (a bare token never
     * fires under a modifier), so the control arm needs the app-side
     * fold: under ctrl ONLY a literal 'ctrl+…' token actuates — the
     * Ctrl+C quit binds, while Ctrl+Q/Ctrl+W/Ctrl+Enter stay inert
     * exactly as the hand-written gates left them (flappy n4/m1 law:
     * Ctrl+Esc must not quit on a kitty-negotiated terminal; the legacy
     * Ctrl+[ bare-0x1B byte arrives as a plain Escape and still quits —
     * decoder-inseparable, unchanged by the table).
     *
     * A key RELEASE or REPEAT never actuates anything: the old inline
     * gates ran on the KeyMsg instanceof alone, so a release message
     * that reached them could flap a second time. Consulting the table
     * closes that hole by construction.
     *
     * Shift over a NAMED key (not Char, not Space) answers the bare
     * token when nothing binds the exact shift+chord — Shift+Enter must
     * still flap because plenty of terminals fold it to a plain Enter,
     * while Shift+W flaps through the Char arm where chordOf discards
     * the shift. A Shift+Space arrives as a real Space+shift chord under
     * kitty; the 'space' token still flaps there — unlike the tetris
     * shape, the fold excludes only the Char and Space *names* when a
     * NAMED-key fallback is wrong (the space rune is folded to 'space'
     * by tokenOf, so the fallback below is what keeps Shift+Space
     * answering 'space'; the exclusion set is Char plus no others).
     */
    public static function actuates(KeyBindings $keys, KeyMsg $msg, string $id): bool
    {
        if ($msg instanceof KeyReleaseMsg || $msg instanceof KeyRepeatMsg) {
            return false;
        }

        if ($msg->ctrl === true) {
            return in_array('ctrl+' . KeyBindings::tokenOf($msg), $keys->tokens($id), true);
        }

        if ($keys->matches($msg, $id)) {
            return true;
        }

        return $msg->shift === true
            && $msg->alt === false
            && $msg->type !== KeyType::Char
            && $keys->actionFor($msg) === null
            && in_array(KeyBindings::tokenOf($msg), $keys->tokens($id), true);
    }

    /**
     * Fold the user's overrides (when the file exists) onto $defaults.
     *
     * @throws RuntimeException when the file is unparseable or malformed
     */
    public static function load(?string $path, KeyBindings $defaults): KeyBindings
    {
        if ($path === null) {
            return $defaults;
        }

        // lstat, not is_file(): lstat never follows a symlink, so a
        // planted keys.json -> <anything> is refused instead of being
        // read through. A socket or FIFO occupying the slot must never
        // reach the reader either — the gate and the open then judge the
        // exact same inode, and a pre-planted special file costs the
        // session its overrides loudly rather than an open() that blocks
        // startup forever waiting for a writer.
        $slot = @lstat($path);
        if ($slot === false) {
            return $defaults;
        }

        if (($slot['mode'] & 0o170000) !== 0o100000) {
            throw new RuntimeException(self::problem($path, 'key file is not a regular file'));
        }

        // A syntax-broken file throws JsonException out of the reader,
        // which bin's catch (\RuntimeException) would not see — the raw
        // trace is exactly the internals-on-display shape this lane's
        // warn-and-shipped-table fallback exists to avoid, and the
        // docblock above already promises RuntimeException for the
        // unparseable case (candy-flappy-006).
        try {
            $entries = AtomicJsonFile::new($path)->read();
        } catch (\JsonException $problem) {
            throw new RuntimeException(
                self::problem($path, 'key file is not valid JSON: ' . $problem->getMessage()),
                0,
                $problem,
            );
        }

        $bindings = $defaults;
        foreach ($entries as $id => $tokens) {
            if (!\is_string($id) || $id === '') {
                throw new RuntimeException(self::problem($path, 'action name is not a non-empty string'));
            }

            if (!\is_array($tokens) || $tokens === [] || array_is_list($tokens) === false) {
                throw new RuntimeException(self::problem($path, "tokens for \"$id\" are not a non-empty list"));
            }

            foreach ($tokens as $token) {
                if (!\is_string($token) || $token === '' || str_contains($token, ' ')) {
                    throw new RuntimeException(self::problem($path, "token for \"$id\" is not a single key"));
                }

                // The on-screen hints are static text, but this lane's
                // stderr warning prints the live message verbatim, so
                // control bytes must not reach it. Control bytes
                // (\x00-\x1f, \x7f) and over-long tokens are refused at
                // the validation gate, and the vocabulary door rejects
                // any name no decoder can ever emit (candy-tetris-032).
                if (preg_match('/[\x00-\x1f\x7f]/', $token) === 1
                    || \strlen($token) > self::MAX_TOKEN_BYTES
                ) {
                    throw new RuntimeException(self::problem($path, "token for \"$id\" is not a printable key name"));
                }

                if (self::isKnownToken($token) === false) {
                    throw new RuntimeException(self::problem($path, "unknown key name \"$token\" for \"$id\""));
                }
            }

            // The registry's own chord grammar is the last word: a token
            // the vocab gate above admits but parseChord() refuses must
            // still surface as this loader's RuntimeException, never as
            // an InvalidArgumentException outside the documented contract.
            try {
                $bindings = $bindings->withOverride($id, ...$tokens);
            } catch (\InvalidArgumentException $problem) {
                throw new RuntimeException(
                    self::problem($path, "unknown key name for \"$id\": " . $problem->getMessage()),
                    0,
                    $problem,
                );
            }
        }

        // The collision door (candy-flappy-006): every entry validated in
        // isolation above, but the merged map can still hand one token to
        // two actions, and Game's fixed dispatch (quit, then restart, then
        // flap) would answer the first and starve the rest — the silent
        // stranding the class docblock's tetris-032 law forbids. Walk the
        // merged canonical map (withOverride already folded case and
        // within-action duplicates, so 'SPACE' collides with 'space' and a
        // repeated token inside ONE action stays the registry's own dedup,
        // refused nowhere) and name both ids on the first collision.
        $owner = [];
        foreach ($bindings->map() as $id => $tokens) {
            foreach ($tokens as $token) {
                if (isset($owner[$token])) {
                    throw new RuntimeException(self::problem(
                        $path,
                        "key \"$token\" is bound to both \"{$owner[$token]}\" and \"$id\" — every override in the file is dropped",
                    ));
                }

                $owner[$token] = $id;
            }
        }

        return $bindings;
    }

    /**
     * Vocabulary door: one ctrl+ prefix at most (parseChord refuses a
     * repeated modifier, so recursing further would admit a token the
     * registry then throws on); then either a KeyType case value or a
     * single printable character — never the type name 'char'.
     */
    public static function isKnownToken(string $token): bool
    {
        $token = strtolower($token);

        if (str_starts_with($token, 'ctrl+') && $token !== 'ctrl+') {
            $base = substr($token, 5);

            return !str_starts_with($base, 'ctrl+') && self::isKnownToken($base);
        }

        if ($token === 'char' || $token === '') {
            return false;
        }

        foreach (KeyType::cases() as $case) {
            if ($case->value === $token) {
                return true;
            }
        }

        // Single printable character (runes included — strlen would say
        // no to 'é'): exactly one codepoint, no control byte, not a
        // space (the decoder folds the space rune to the 'space' name).
        return preg_match('/^[\P{C}\P{Z}]/u', $token) === 1 && mb_strlen($token) === 1;
    }

    private static function problem(string $path, string $detail): string
    {
        // The frame localizes (the config.problem template is shipped in
        // every locale); the detail stays the code's own diagnostic
        // vocabulary — it names a structural fact about the file,
        // translatable later with the strings themselves. Same policy as
        // the sibling tetris loader.
        return Lang::t('config.problem', ['detail' => $detail, 'path' => $path]);
    }
}
