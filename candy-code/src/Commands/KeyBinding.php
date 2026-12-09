<?php

declare(strict_types=1);

namespace SugarCraft\Code\Commands;

use SugarCraft\Core\Keys\KeyBindings;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Code\Tui\Keys\KeyReference;

/**
 * One keyboard (or mouse) binding, as {@see KeyBindingRegistry} declares it.
 *
 * The same relationship {@see CommandSpec} has to slash commands: pure
 * display data plus the one machine-readable field the runtime consumes
 * ({@see ctrlRune()}, which {@see \SugarCraft\Code\Tui\KeyboardHandler}
 * derives its claim sets from). What a key DOES still lives in
 * `Chat::update()` / `KeyboardHandler` — a row here describes a binding, it
 * does not create one.
 */
final class KeyBinding
{
    public function __construct(
        /** Stable identifier, e.g. "chat.palette" — what tests name a row by. */
        public readonly string $id,
        /** The chord as a user reads it, e.g. "Ctrl+P", "Alt+1…9", "Esc Esc". */
        public readonly string $keys,
        /**
         * One line, in the imperative: "Open the command palette". Already
         * translated: the registry looks it up under `keys.<id>`.
         */
        public readonly string $description,
        /**
         * Grouping key — one of {@see KeyBindingRegistry}'s CONTEXT_* values,
         * English in every locale; {@see KeyBindingRegistry::contextLabel()}
         * is the heading shown for it.
         */
        public readonly string $context,
        /**
         * Why this row is NOT shown in the in-app reference. Non-null means
         * the key is claimed by a handler but has no observable effect yet,
         * so advertising it would promise something the app does not do.
         *
         * The row stays declared either way — a dormant seam is documented in
         * this repo, not deleted — and the reason is per-row, because whether
         * dropping the row would change routing differs from chord to chord
         * (a bare `Ctrl+<rune>` row feeds {@see KeyBindingRegistry::shellCtrlRunes()},
         * a two-key sequence or a letter in a pane's own context feeds no
         * derived set at all).
         *
         * No row is dormant today: the last one, the Agent View's `Ctrl+X b`
         * (`agentview.background`), went live with roadmap P-E3, after
         * `Ctrl+G` and the agent dashboard's `c`/`r`/`s` did with P-D3. The
         * field stays for the next chord that is claimed before it is wired.
         */
        public readonly ?string $dormantReason = null,
        /**
         * Why the pane SHELL keeps this chord for itself while one of its own
         * keyboard-owning views is up, even though the row's context is
         * {@see KeyBindingRegistry::CONTEXT_CHAT}. Null (the default) means
         * the content model owns the chord unconditionally.
         *
         * Only meaningful on a `Ctrl+<rune>` chat row — see
         * {@see KeyBindingRegistry::chatCtrlRunesYieldedToShell()} for the
         * criterion and {@see \SugarCraft\Code\Tui\KeyboardHandler::chatOwns()}
         * for the one place that reads it.
         */
        public readonly ?string $yieldsToShellReason = null,
        /**
         * The slash command this chord runs, without its slash ("agents"), or
         * null for a binding that does not run one. The `/help` and `/` popup
         * shortcut column reads it, so a command's shortcut is stated once,
         * here, and not hand-copied onto the command's own spec.
         */
        public readonly ?string $command = null,
    ) {}

    public static function new(
        string $id,
        string $keys,
        string $description,
        string $context,
        ?string $dormantReason = null,
        ?string $yieldsToShellReason = null,
        ?string $command = null,
    ): self {
        return new self($id, $keys, $description, $context, $dormantReason, $yieldsToShellReason, $command);
    }

    /** Whether the in-app reference lists this row. */
    public function isLive(): bool
    {
        return $this->dormantReason === null;
    }

    /**
     * Whether the pane shell takes this chord back while it owns the keyboard.
     *
     * @see $yieldsToShellReason
     */
    public function yieldsToShell(): bool
    {
        return $this->yieldsToShellReason !== null;
    }

    /**
     * The lowercase rune of a bare `Ctrl+<rune>` chord, or null for anything
     * else — `Ctrl+Tab`, `Alt+1…9`, `Enter`, a mouse gesture.
     *
     * Deliberately strict about the single-character tail: `Ctrl+Shift+Tab`
     * and `Ctrl+Enter` are chords the terminal reports as a named key, not as
     * `KeyType::Char` with a rune, so treating their tail as a rune would put
     * a name into a set that is compared against `KeyMsg::$rune`.
     */
    public function ctrlRune(): ?string
    {
        if (!str_starts_with($this->keys, 'Ctrl+')) {
            return null;
        }

        $rest = substr($this->keys, 5);

        return mb_strlen($rest) === 1 ? mb_strtolower($rest) : null;
    }

    /**
     * This row's chord as a canonical key id — the shape a press answers with
     * in the shared grammar ({@see KeyBindings::chordOf()}) — or
     * null when the label describes anything OTHER than one pressable chord:
     * a dual ("↑ / ↓"), a range ("Alt+1…9"), a sequence ("Esc Esc",
     * "Ctrl+X b"), a mouse gesture ("Wheel", "Click tab"), or free text
     * ("any text").
     *
     * The id space is sugar-core's, not a convention invented here:
     * modifiers lowercase in the order `ctrl`/`alt`/`shift`, then the key —
     * a lowercased rune for printable keys, the `KeyType` value for named
     * ones. Two spellings share an id exactly when the wire reports them
     * identically (plan_comparison TUI-4c; CC2-KEYS moved the alphabet onto
     * the single source, {@see KeyReference::chordForLabel()}).
     */
    public function chord(): ?string
    {
        return self::parseChord($this->keys);
    }

    /**
     * Parse one label into the canonical key id of the single chord it
     * names, or null. `Ctrl+P` and `ctrl+p` and `CTRL+P` all parse to
     * `ctrl+p`; `Alt+Enter` to `alt+enter`; `F10` to `f10`; `?` to `?`.
     *
     * The parse is DELEGATED to the single chord grammar — sugar-core
     * {@see KeyBindings::parseChord()} behind
     * {@see KeyReference::chordForLabel()}, which adds only the arrow-glyph
     * spelling this repo's labels use. Null (never a throw) is the contract
     * this app's callers route on: {@see \SugarCraft\Code\Config\Settings\Validator\KeyBindingsValidator}
     * refuses an override whose label parses to null, so a non-single-press
     * label must answer null rather than guess — a wrong parse is a silently
     * dead alias.
     */
    public static function parseChord(string $label): ?string
    {
        return KeyReference::chordForLabel($label);
    }

    /**
     * The canonical id of a press, in {@see parseChord()}'s alphabet —
     * sugar-core {@see KeyBindings::chordOf()}, i.e. `KeyMsg::string()` with
     * the `Char` rune lowercased. Lowercasing is what makes Shift+P answer as
     * `p`: on a legacy terminal the two presses arrive identically, so
     * chord-exact matching since P2-1 folds shift over printables and keeps
     * it only where the wire can still tell (named keys, space).
     */
    public static function pressId(KeyMsg $msg): string
    {
        return KeyBindings::chordOf($msg);
    }

    /**
     * The `KeyMsg` a canonical id ({@see parseChord()}, {@see pressId()})
     * describes — the reconstruction of a press from the wire's own shape,
     * so a chord-lane alias lands at handlers as if the shipped chord had
     * been typed. Null for ids outside the alphabet; {@see parseChord()}
     * only ever emits ids inside it, so this is a fail-closed guard, not a
     * user-facing door.
     */
    public static function keyMsgFromId(string $id): ?KeyMsg
    {
        $rest = $id;
        $ctrl = false;
        $alt = false;
        $shift = false;

        while (true) {
            if (!$ctrl && str_starts_with($rest, 'ctrl+')) {
                $ctrl = true;
                $rest = substr($rest, 5);
                continue;
            }
            if (!$alt && str_starts_with($rest, 'alt+')) {
                $alt = true;
                $rest = substr($rest, 4);
                continue;
            }
            if (!$shift && str_starts_with($rest, 'shift+')) {
                $shift = true;
                $rest = substr($rest, 6);
                continue;
            }
            break;
        }

        if ($rest === '') {
            return null;
        }

        $type = KeyType::tryFrom($rest);
        if ($type !== null && $type !== KeyType::Char) {
            return new KeyMsg($type, '', $alt, $ctrl, $shift);
        }

        return mb_strlen($rest) === 1
            ? new KeyMsg(KeyType::Char, $rest, $alt, $ctrl, $shift)
            : null;
    }
}
