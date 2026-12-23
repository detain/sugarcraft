<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Keys;


/**
 * Keyboard shortcut handler.
 *
 * Features:
 * - Register key combinations to actions
 * - Handle key events and dispatch to actions
 * - Support for single keys and modifier combinations
 *
 * Resolution semantics (finding sugar-dashboard-106 — the old docblock
 * advertised "priority-based" resolution that never existed): a key first
 * checks its specific registrations, then the onAny globals; per key the
 * FIRST registration wins and later duplicates are shadowed — on() emits
 * an error_log warning naming the shadow at registration time so the
 * mistake is visible in the developer's log, not silently invisible inside
 * a running PTY.
 *
 * Key grammar (finding sugar-dashboard-074): on(), off() and has() speak
 * one chord string — modifiers ride in front of the base key as
 * '[ctrl+][alt+][shift+]<base>', case-insensitive — or name their
 * modifiers as arguments: on('n', $fn, alt: true). The positional triple
 * on('n', $fn, false, true) is deprecated: its order mistakes are
 * uncatchable at the call site, and a fourth modifier would break every
 * call site written against it. Chord words and named flags union, so
 * on('ctrl+n', $fn, alt: true) is Ctrl+Alt+N.
 *
 * Mirrors keymap handling from bubble-keymap but adapted
 * to PHP with wither-style immutable setters.
 */
final class KeyMap implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    /** @var array<string, list<KeyAction>> */
    private array $actions = [];

    /** @var list<KeyAction> */
    private array $globalActions = [];

    /** @var array{width: int|null, height: int|null} */
    private array $size = ['width' => null, 'height' => null];

    public function __construct(
        private readonly \SugarCraft\Charts\Plot\Foundation\Item $content,
    ) {}

    /**
     * Create a new keymap with default styling.
     */
    public static function new(\SugarCraft\Charts\Plot\Foundation\Item $content): self
    {
        return new self($content);
    }

    /**
     * Render the content managed by this keymap.
     */
    public function render(): string
    {
        return $this->content->render();
    }

    /**
     * Set the allocated dimensions for this keymap.
     */
    public function setSize(int $width, int $height): static
    {
        $newContent = $this->content;
        if ($newContent instanceof \SugarCraft\Charts\Plot\Foundation\Sizer) {
            $newContent = $newContent->setSize($width, $height);
        }
        $clone = new self($newContent);
        $clone->actions = $this->actions;
        $clone->globalActions = $this->globalActions;
        $clone->size = ['width' => $width, 'height' => $height];
        return $clone;
    }

    /**
     * Get the dimensions of the managed content.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        if ($this->size['width'] !== null && $this->size['height'] !== null) {
            return [$this->size['width'], $this->size['height']];
        }
        if (! $this->content instanceof \SugarCraft\Charts\Plot\Foundation\SizedItem) {
            return [0, 0];
        }
        return $this->content->innerSize();
    }

    // ─── Action Registration ───────────────────────────────────────

    /**
     * Register an action for a key combination.
     *
     * The FIRST registration for a combination is the one handle() runs;
     * registering a second action for the same combination shadows nothing
     * that already fires — the newcomer never runs, and the shadowing is
     * announced via error_log so a typo-collision is diagnosable instead
     * of a silent unreachable entry (documented first-wins policy).
     *
     * $key takes either the bare base key or the chord-string form
     * 'ctrl+alt+n'; $ctrl/$alt/$shift are the named-argument spelling
     * (on('n', $fn, alt: true) — the preferred explicit form) and the
     * deprecated positional triple. Passing a modifier the grammar does
     * not know ('ctr+n') throws instead of registering a combination no
     * decoded KeyMsg can ever spell.
     *
     * @param callable(Key): \SugarCraft\Charts\Plot\Foundation\Item $action
     */
    public function on(string $key, callable $action, bool $ctrl = false, bool $alt = false, bool $shift = false): self
    {
        [$key, $ctrl, $alt, $shift] = self::parseChord($key, $ctrl, $alt, $shift);
        $clone = clone $this;
        $keyObj = new Key($key, $ctrl, $alt, $shift);
        $keyString = $keyObj->toString();

        if (($clone->actions[$keyString] ?? []) !== []) {
            // Kept in the roster for introspection (registeredKeys()/off()
            // see the combination), but unreachable through handle().
            error_log("KeyMap: action for '{$keyString}' is already registered; the first registration wins and this one is shadowed (finding sugar-dashboard-106 policy: first-wins).");
        }

        $clone->actions[$keyString][] = new KeyAction($keyString, $action);

        return $clone;
    }

    /**
     * Register a global action that fires on any key.
     *
     * Global actions are checked after specific actions; the FIRST global
     * registration wins (later ones are shadowed, same first-wins policy
     * as on()).
     *
     * @param callable(Key): \SugarCraft\Charts\Plot\Foundation\Item $action
     */
    public function onAny(callable $action): self
    {
        $clone = clone $this;
        if ($clone->globalActions !== []) {
            error_log('KeyMap: onAny() global already registered; the first one wins and this one is shadowed (first-wins policy).');
        }
        $clone->globalActions[] = new KeyAction('any', $action);
        return $clone;
    }

    /**
     * Remove an action by key combination. Accepts the same chord-string
     * and named-argument grammar as on(); off('ctrl+n') clears what
     * on('ctrl+n') registered.
     */
    public function off(string $key, bool $ctrl = false, bool $alt = false, bool $shift = false): self
    {
        [$key, $ctrl, $alt, $shift] = self::parseChord($key, $ctrl, $alt, $shift);
        $clone = clone $this;
        $keyObj = new Key($key, $ctrl, $alt, $shift);
        $keyString = $keyObj->toString();
        unset($clone->actions[$keyString]);
        return $clone;
    }

    // ─── Key Handling ──────────────────────────────────────────────

    /**
     * Handle a key event and return the new state.
     *
     * Specific registrations are checked before the onAny globals; per
     * source only the FIRST registered action executes (first-wins policy
     * in the class docblock) — the old foreach-over-roster shape implied
     * iteration that could never reach entry two.
     *
     * L-74 (D-157) contract, stated plainly: when an action runs, slot 0 is
     * the action's NEW CONTENT item — the KeyMap wrapper (and all bindings)
     * is NOT re-attached. The caller owns the map for the frame's lifetime
     * and keeps it while replacing content; the unhandled leg returns this
     * map unchanged so the two legs stay usable through one list().
     *
     * @return array{0:Item, 1:bool} [new content, whether a key was handled]
     */
    public function handle(Key $key): array
    {
        $keyString = $key->toString();

        // Check for specific action: first registration wins.
        $specific = $this->actions[$keyString][0] ?? null;
        if ($specific !== null) {
            return [$specific->execute($key), true];
        }

        // Check global actions: first registration wins, same policy.
        $global = $this->globalActions[0] ?? null;
        if ($global !== null) {
            return [$global->execute($key), true];
        }

        // No action handled the key - return this keymap unchanged
        return [$this, false];
    }

    /**
     * Check if a key combination is registered. Accepts the same
     * chord-string and named-argument grammar as on().
     */
    public function has(string $key, bool $ctrl = false, bool $alt = false, bool $shift = false): bool
    {
        [$key, $ctrl, $alt, $shift] = self::parseChord($key, $ctrl, $alt, $shift);
        $keyObj = new Key($key, $ctrl, $alt, $shift);
        $keyString = $keyObj->toString();
        return isset($this->actions[$keyString]) && $this->actions[$keyString] !== [];
    }

    /**
     * Get all registered key combinations.
     *
     * @return list<string>
     */
    public function registeredKeys(): array
    {
        return array_keys(array_filter($this->actions));
    }

    /**
     * Check if any global actions are registered.
     */
    public function hasGlobalActions(): bool
    {
        return $this->globalActions !== [];
    }

    /**
     * Split a binding chord into base key and modifier flags.
     *
     * Leading 'ctrl+', 'alt+' and 'shift+' words (any case) peel off in
     * front of the base and union with the named flags. The base is what
     * remains, so the '+' key stays reachable: 'ctrl++' peels to Ctrl+'+'.
     * Anything else left holding a '+' ('ctr+n', '+n') names a modifier
     * the grammar does not know and refuses loudly — registering it would
     * store a bucket no decoded KeyMsg can spell, the silent-miss class
     * finding sugar-dashboard-074 was about.
     *
     * @return array{0: string, 1: bool, 2: bool, 3: bool} [base, ctrl, alt, shift]
     */
    private static function parseChord(string $chord, bool $ctrl, bool $alt, bool $shift): array
    {
        $base = $chord;
        $chordCtrl = $chordAlt = $chordShift = false;

        while (preg_match('/^(ctrl|alt|shift)\+(.*)$/i', $base, $peeled) === 1) {
            match (strtolower($peeled[1])) {
                'ctrl' => $chordCtrl = true,
                'alt' => $chordAlt = true,
                'shift' => $chordShift = true,
            };
            $base = $peeled[2];
        }

        if ($base === '') {
            throw new \InvalidArgumentException("Key chord '{$chord}' names no base key.");
        }

        if ($base !== '+' && str_contains($base, '+')) {
            throw new \InvalidArgumentException(
                "Key chord '{$chord}' carries an unknown modifier before '{$base}';"
                . " expected '[ctrl+][alt+][shift+]<base>'.",
            );
        }

        return [$base, $ctrl || $chordCtrl, $alt || $chordAlt, $shift || $chordShift];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set new content.
     */
    public function withContent(\SugarCraft\Charts\Plot\Foundation\Item $content): static
    {
        $clone = new self($content);
        $clone->actions = $this->actions;
        $clone->globalActions = $this->globalActions;
        $clone->size = $this->size;

        // D-16 (finding sugar-dashboard-012): setSize() hands the box to the
        // managed content, so a content swap has to hand it to the newcomer
        // too — otherwise innerSize() keeps reporting a frame the new view
        // was never given and ->setSize(80,24)->withContent() renders at
        // natural size.
        if ($this->size['width'] !== null && $this->size['height'] !== null
            && $content instanceof \SugarCraft\Charts\Plot\Foundation\Sizer) {
            return $clone->setSize($this->size['width'], $this->size['height']);
        }

        return $clone;
    }

    /**
     * Create a new KeyMap with an action registered for a simple key.
     *
     * @param callable(Key): \SugarCraft\Charts\Plot\Foundation\Item $action
     */
    public function withAction(string $key, callable $action): static
    {
        return $this->on($key, $action);
    }

    /**
     * Dispatch a decoded core key message through handle().
     *
     * The convenience half of the Key::fromKeyMsg bridge (D6, plan
     * :214): a host holding a Core\Msg\KeyMsg no longer hand-rolls
     * the char-vs-named decode before consulting the map. Resolution
     * semantics are exactly handle()'s — first registration per
     * combination wins, globals catch what specific chords miss, and
     * the unhandled leg hands back the map itself in slot zero.
     *
     * @return array{0:Item,1:bool}
     */
    public function handleKeyMsg(\SugarCraft\Core\Msg\KeyMsg $msg): array
    {
        return $this->handle(Key::fromKeyMsg($msg));
    }
}
