<?php

declare(strict_types=1);

namespace SugarCraft\TreeList;

use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\KeyReleaseMsg;
use SugarCraft\Core\Msg\KeyRepeatMsg;

/**
 * Optional cursor key map — the value object behind {@see Model::handleKey()}.
 *
 * Mirrors charmbracelet/bubbles/list.NewKeyMap for the cursor-moving
 * subset: upstream's `CursorUp`/`CursorDown`/`PrevPage`/`NextPage`/
 * `GoToStart`/`GoToEnd` bindings, whose defaults are the vi/arrows chords
 * this port ships (`up`/`k`, `down`/`j`, `pgup`, `pgdn`, `g`, `G`). The
 * filter/accept/quit half of the upstream map is deliberately absent:
 * those keys drive the host's loop, not the renderer, and the full
 * `Update` loop stays host-side (sugar-treelist-013).
 *
 * ## Why a VO and not a loop
 *
 * Every TEA host re-implementing a list hand-rolls the same
 * `KeyMsg -> withCursorUp()/withCursorDown()/...` switch. This map carries
 * that translation as data: {@see Model::handleKey()} reads it and calls
 * the existing cursor doors. The lib stays loop-free — a KeyMap holds no
 * message queue, dispatches nothing and returns no `Cmd`; it is a lookup
 * table plus a pure matcher.
 *
 * ## Matching rule
 *
 * A binding is a bare key token: a printable character (case kept, so
 * `g` and `G` are different keys, exactly as upstream binds them) or a
 * named key from {@see KeyType} (`up`, `pageup`, `home`, ...). The three
 * sugar-core shorthand aliases resolve before storage (`pgup`->`pageup`,
 * `pgdn`->`pagedown`, `esc`->`escape`), and a lone space rune folds to
 * `space` — the same physical key either way. A message fires a bare
 * binding when its token equals it and it carries no blocking modifier:
 * `ctrl`/`alt` block every binding, `shift` blocks named keys, and over a
 * printable character the rune itself carries the shift (the same law
 * sugar-core's `KeyBindings::chordOf()` applies). Modifier chords
 * (`ctrl+d`) are not expressible here — bind the base key or map chords
 * in the host's own switch. Kitty auto-releases and auto-repeats never
 * fire a binding, so a held key cannot double-move the cursor.
 *
 * ## Disabled is an empty list
 *
 * An action bound to zero keys cannot fire — {@see self::withoutKeys()}
 * disables, {@see self::withKeys()} rebinds by replacement, and
 * {@see self::isEnabled()} reads the distinction.
 *
 * Immutable: every `with*()` returns a new KeyMap; the receiver is never
 * touched.
 */
final class KeyMap
{
    /**
     * The six cursor actions, in dispatch-priority order: when one key is
     * bound to two actions, {@see self::actionFor()} answers the earlier one.
     */
    public const ACTIONS = ['cursorUp', 'cursorDown', 'pageUp', 'pageDown', 'first', 'last'];

    /**
     * Upstream list.KeyMap's cursor defaults, in canonical spelling
     * (`pgup`/`pgdn` are what upstream binds; `pageup`/`pagedown` are the
     * canonical tokens those aliases resolve to — see ALIASES).
     */
    private const DEFAULT_KEYS = [
        'cursorUp'   => ['up', 'k'],
        'cursorDown' => ['down', 'j'],
        'pageUp'     => ['pageup'],
        'pageDown'   => ['pagedown'],
        'first'      => ['g'],
        'last'       => ['G'],
    ];

    /** Accepted shorthand spellings, the same three sugar-core KeyBindings takes. */
    private const ALIASES = [
        'esc'  => 'escape',
        'pgup' => 'pageup',
        'pgdn' => 'pagedown',
    ];

    /**
     * Longest bindable token, in bytes. Bare tokens only, so the cap is
     * generous against the longest {@see KeyType} name and refuses a stray
     * blob (a pasted chord, a multi-key string) at the door.
     */
    private const MAX_KEY_BYTES = 40;

    /**
     * @param array<string, list<string>> $bindings action => canonical bare keys (empty list = disabled)
     */
    private function __construct(private readonly array $bindings)
    {
    }

    /**
     * The upstream-shaped default map: j/k/arrows move, pgup/pgdn page,
     * g/G jump to the ends. All six actions enabled.
     */
    public static function new(): self
    {
        return new self(self::DEFAULT_KEYS);
    }

    /**
     * The canonical keys $action answers to, empty when it is disabled.
     *
     * @return list<string>
     *
     * @throws \InvalidArgumentException on an unknown action name
     */
    public function keys(string $action): array
    {
        return $this->bindings[self::assertAction($action)];
    }

    /**
     * True while $action answers to at least one key.
     *
     * @throws \InvalidArgumentException on an unknown action name
     */
    public function isEnabled(string $action): bool
    {
        return $this->bindings[self::assertAction($action)] !== [];
    }

    /**
     * Rebind $action to exactly these keys — replacement, not append: an
     * override means "this action answers to exactly these keys now", the
     * same shape sugar-core's `KeyBindings::withOverride()` documents.
     * Passing no keys disables the action, exactly as
     * {@see self::withoutKeys()}.
     *
     * Every key is canonicalized (aliases resolved, named keys lowercased,
     * printable runes kept case-sensitive) and the whole list is validated
     * before anything is applied.
     *
     * @throws \InvalidArgumentException on an unknown action or an
     *         inexpressible key
     */
    public function withKeys(string $action, string ...$keys): self
    {
        $name = self::assertAction($action);

        return $this->mutate([$name => self::foldKeys($keys)]);
    }

    /**
     * Disable $action: its binding list goes empty, so no key message can
     * ever fire it and {@see Model::handleKey()} passes the model through
     * untouched for those keys.
     *
     * @throws \InvalidArgumentException on an unknown action name
     */
    public function withoutKeys(string $action): self
    {
        $name = self::assertAction($action);

        return $this->mutate([$name => []]);
    }

    /**
     * True when $msg fires $action: the message has the shape of a press
     * (never a Kitty auto-release or auto-repeat), carries no blocking
     * modifier, and its token is one of the action's bindings. A disabled
     * action never fires.
     *
     * @throws \InvalidArgumentException on an unknown action name
     */
    public function matches(string $action, KeyMsg $msg): bool
    {
        $keys = $this->bindings[self::assertAction($action)];
        if ($keys === [] || self::isBlockedShape($msg)) {
            return false;
        }

        [$token, $blocked] = self::labelOf($msg);

        return !$blocked && \in_array($token, $keys, true);
    }

    /**
     * The first action, in {@see self::ACTIONS} order, that $msg fires —
     * or null when nothing matches (an unknown key, a disabled action, a
     * blocked modifier, a release/repeat event).
     */
    public function actionFor(KeyMsg $msg): ?string
    {
        foreach (self::ACTIONS as $action) {
            if ($this->matches($action, $msg)) {
                return $action;
            }
        }

        return null;
    }

    /**
     * Release and auto-repeat carry the same key identity as the press
     * that started them; firing a movement for each would make one held
     * key run the cursor away, so they never actuate a binding (the same
     * law sugar-core's `KeyBindings::chordsMatch()` applies to toggles).
     */
    private static function isBlockedShape(KeyMsg $msg): bool
    {
        return $msg instanceof KeyReleaseMsg || $msg instanceof KeyRepeatMsg;
    }

    /**
     * The bare token a press presents and whether its modifiers block a
     * bare binding from firing it.
     *
     * Over a printable character the rune is the authority — shift is
     * already folded into `G` versus `g`, so a shift flag neither blocks
     * nor invents a match — while `ctrl`/`alt` always mean a chord. Over a
     * named key every modifier means a chord, `shift+up` included.
     *
     * @return array{0: string, 1: bool}
     */
    private static function labelOf(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Char) {
            $rune = $msg->rune === ' ' ? 'space' : $msg->rune;

            return [$rune, $msg->ctrl || $msg->alt];
        }

        return [$msg->type->value, $msg->ctrl || $msg->alt || $msg->shift];
    }

    /**
     * Canonicalize and de-duplicate one binding list, validating it as a
     * whole (a rejected key leaves the map untouched — mutate() is reached
     * only after this returns).
     *
     * @param list<string> $keys
     *
     * @return list<string>
     */
    private static function foldKeys(array $keys): array
    {
        $folded = [];
        foreach ($keys as $key) {
            $token = self::canonKey($key);
            if (!\in_array($token, $folded, true)) {
                $folded[] = $token;
            }
        }

        return $folded;
    }

    /**
     * One bindable key in its canonical spelling: the lone space folds to
     * `space`, the three aliases resolve case-insensitively, multi-char
     * tokens must name a {@see KeyType} (and come back lowercase), and a
     * printable rune keeps its case — `g` and `G` are different keys.
     *
     * Rejected: the empty string, control bytes and whitespace (other than
     * the lone space), malformed UTF-8, over-long tokens, modifier chords,
     * the internal `char` type name, and unknown multi-char names.
     */
    private static function canonKey(string $key): string
    {
        if ($key === ' ') {
            return 'space';
        }
        if ($key === ''
            || \strlen($key) > self::MAX_KEY_BYTES
            || preg_match('//u', $key) !== 1
            || preg_match('/[\p{C}\s]/u', $key) === 1
        ) {
            self::rejectKey($key);
        }
        if (str_contains($key, '+')) {
            self::rejectChord($key);
        }

        $lowered = mb_strtolower($key, 'UTF-8');
        $token = self::ALIASES[$lowered] ?? $lowered;
        if (mb_strlen($token, 'UTF-8') === 1) {
            return $key;
        }
        if ($token === KeyType::Char->value || KeyType::tryFrom($token) === null) {
            self::rejectKey($key);
        }

        return $token;
    }

    /** @throws \InvalidArgumentException always */
    private static function rejectKey(string $key): never
    {
        throw new \InvalidArgumentException(\sprintf(
            'KeyMap key %s is not bindable: bind a printable character (case kept) '
            . 'or a named key such as "up", "pageup" or "home"; control bytes, '
            . 'whitespace and unknown names are refused.',
            \var_export($key, true),
        ));
    }

    /** @throws \InvalidArgumentException always */
    private static function rejectChord(string $key): never
    {
        throw new \InvalidArgumentException(\sprintf(
            'KeyMap key %s is a modifier chord: the cursor map binds bare keys only, '
            . 'so map chords in the host switch instead.',
            \var_export($key, true),
        ));
    }

    /** @throws \InvalidArgumentException always */
    private static function assertAction(string $action): string
    {
        if (!\in_array($action, self::ACTIONS, true)) {
            throw new \InvalidArgumentException(\sprintf(
                'KeyMap action %s is unknown; the cursor map carries: %s.',
                \var_export($action, true),
                \implode(', ', self::ACTIONS),
            ));
        }

        return $action;
    }

    /**
     * Rebuild with these entries replaced (the KeyBindings idiom: a
     * readonly carrier cannot be cloned-and-poked, so the with*() doors
     * re-mint through the constructor).
     *
     * @param array<string, list<string>> $changes
     */
    private function mutate(array $changes): self
    {
        return new self([...$this->bindings, ...$changes]);
    }
}
