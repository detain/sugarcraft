<?php

declare(strict_types=1);

namespace SugarCraft\Forms;

use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;

/**
 * Form-level key bindings — defines which keys advance / retreat /
 * submit / abort a {@see Form}.
 *
 * Mirrors the long-requested upstream charmbracelet/huh #272
 * ("Overriding KeyMaps and KeyBinds"). Construct via the named-args
 * constructor (with sensible defaults from {@see FormKeyMap::new()})
 * and pass to {@see Form::withKeyMap()}.
 *
 * Every binding is a list of `KeyMsg`-shaped predicates: each entry
 * matches when its `KeyType` (and optional `rune` for `Char`-typed
 * entries, plus `ctrl` / `alt` / `shift` modifiers) matches the inbound
 * message. The `shift` leg exists because the terminal encodes
 * Shift+Tab on the wire as CSI `Z` (`\x1b[Z`), which
 * {@see \SugarCraft\Core\InputReader} decodes to a `Tab`-typed key with
 * `shift: true` — a map that wants to bind Shift+Tab must match that
 * shape (the leg was absent, so the documented
 * `prev` binding never fired).
 *
 * The `next` binding is consulted before `submit` — a key that's
 * present in both lists triggers `next` on a non-final field and
 * `submit` on the last field, so users can rebind both to the same
 * key (e.g. Enter advances on every field, submits on the last).
 *
 * `submit` and `abort` additionally carry optional gates — a
 * `?\Closure(KeyMsg):bool` consulted only AFTER the chord matched, so
 * a host can veto submission (e.g. while an async validation is in
 * flight) without rebinding keys. See {@see self::withSubmitPredicate()}
 * and {@see self::withAbortPredicate()}.
 */
final class FormKeyMap
{
    /**
     * @param list<array{type:KeyType,rune?:string,ctrl?:bool,alt?:bool,shift?:bool}> $next Move focus to the next field.
     * @param list<array{type:KeyType,rune?:string,ctrl?:bool,alt?:bool,shift?:bool}> $prev Move focus to the previous field.
     * @param list<array{type:KeyType,rune?:string,ctrl?:bool,alt?:bool,shift?:bool}> $submit Submit on the last non-skippable field of the last group.
     * @param list<array{type:KeyType,rune?:string,ctrl?:bool,alt?:bool,shift?:bool}> $abort Cancel the form.
     * @param ?\Closure(KeyMsg):bool $submitPredicate Gate consulted when (and only when) a key matched the `submit` list; null (the default) admits every matched submit key.
     * @param ?\Closure(KeyMsg):bool $abortPredicate Gate consulted when (and only when) a key matched the `abort` list; null admits every matched abort key.
     */
    public function __construct(
        public readonly array $next,
        public readonly array $prev,
        public readonly array $submit,
        public readonly array $abort,
        public readonly ?\Closure $submitPredicate = null,
        public readonly ?\Closure $abortPredicate = null,
    ) {}

    /**
     * Default huh-style bindings (the canonical factory — AGENTS.md naming:
     * `::new()` default, never `::default()`; audit rename, no
     * cross-lib callers existed):
     *
     * next — Tab, Down arrow (a widget advertising Tab as content —
     * Confirm's toggle arm — only sees it when a custom map
     * frees it from navigation, same door as the Ctrl+C chord
     * below; both polarities pinned in FormKeyDispatchTest)
     * prev — Shift+Tab (Tab + shift, the shape CSI `Z` decodes to), Up
     * arrow; alt+Tab is kept as a legacy alias spelling
     * submit — Enter (only effective on the last field of the last group)
     * abort — Escape, Ctrl-C (checked before any field sees the key, so
     * a widget advertising a Ctrl+C chord — TextArea copy — gets
     * it only when a custom map frees Ctrl+C from abort)
     */
    public static function new(): self
    {
        return new self(
            next: [
                ['type' => KeyType::Tab,  'alt' => false, 'ctrl' => false, 'shift' => false],
                ['type' => KeyType::Down, 'ctrl' => false],
            ],
            prev: [
                ['type' => KeyType::Tab, 'shift' => true],
                ['type' => KeyType::Tab, 'alt' => true],
                ['type' => KeyType::Up,  'ctrl' => false],
            ],
            submit: [
                ['type' => KeyType::Enter],
            ],
            abort: [
                ['type' => KeyType::Escape],
                ['type' => KeyType::Char, 'rune' => 'c', 'ctrl' => true],
            ],
        );
    }

    /** True when `$msg` matches any of the entries in the `next` list. */
    public function isNext(KeyMsg $msg): bool   { return self::anyMatches($this->next,   $msg); }
    /** True when `$msg` matches any of the entries in the `prev` list. */
    public function isPrev(KeyMsg $msg): bool   { return self::anyMatches($this->prev,   $msg); }

    /**
     * True when `$msg` matches the `submit` list AND the optional submit
     * predicate admits it. The predicate is consulted ONLY after a chord
     * match — a map whose predicate inspects submit-only context never sees
     * navigation or abort keys. Null predicate (the default) admits every
     * matched submit key, so the base map's behavior is byte-unchanged.
     */
    public function isSubmit(KeyMsg $msg): bool
    {
        return self::anyMatches($this->submit, $msg)
            && ($this->submitPredicate === null || ($this->submitPredicate)($msg) === true);
    }

    /**
     * True when `$msg` matches the `abort` list AND the optional abort
     * predicate admits it. Same consult-only-on-match law as
     * {@see self::isSubmit()}; null admits every matched abort key.
     */
    public function isAbort(KeyMsg $msg): bool
    {
        return self::anyMatches($this->abort, $msg)
            && ($this->abortPredicate === null || ($this->abortPredicate)($msg) === true);
    }

    /**
     * Human-readable key labels for one binding list, in the order they
     * are bound — the surface {@see Form::keyBinds()} renders so help
     * text always reflects the ACTIVE map, never a hardcoded string
     * (m21). Modifier prefixes follow {@see KeyMsg::string()}'s
     * `ctrl+` / `alt+` / `shift+` order.
     *
     * @return list<string>
     */
    public function labelsFor(string $binding): array
    {
        $entries = match ($binding) {
            'next'   => $this->next,
            'prev'   => $this->prev,
            'submit' => $this->submit,
            'abort'  => $this->abort,
            default  => throw new \InvalidArgumentException(
                Lang::t('keys.unknown_binding', ['binding' => $binding]),
            ),
        };

        return array_map(self::entryLabel(...), $entries);
    }

    /**
     * @param array{type:KeyType,rune?:string,ctrl?:bool,alt?:bool,shift?:bool} $entry
     */
    private static function entryLabel(array $entry): string
    {
        $base = match ($entry['type']) {
            KeyType::Down   => '↓',
            KeyType::Up     => '↑',
            KeyType::Left   => '←',
            KeyType::Right  => '→',
            KeyType::Escape => 'esc',
            KeyType::Char   => $entry['rune'] ?? '?',
            default         => $entry['type']->value,
        };

        $prefix = '';
        if (!empty($entry['ctrl'])) {
            $prefix .= 'ctrl+';
        }
        if (!empty($entry['alt'])) {
            $prefix .= 'alt+';
        }
        if (!empty($entry['shift'])) {
            $prefix .= 'shift+';
        }

        return $prefix . $base;
    }

    /** Replace the `next` binding list. */
    public function withNext(array $entries): self
    {
        return $this->mutate(next: $entries);
    }

    /** Replace the `prev` binding list. */
    public function withPrev(array $entries): self
    {
        return $this->mutate(prev: $entries);
    }

    /** Replace the `submit` binding list. */
    public function withSubmit(array $entries): self
    {
        return $this->mutate(submit: $entries);
    }

    /** Replace the `abort` binding list. */
    public function withAbort(array $entries): self
    {
        return $this->mutate(abort: $entries);
    }

    /**
     * Set (or with null, clear) the submit gate. Only a literal `true` from
     * the predicate admits a matched submit key — a predicate that returns a
     * truthy non-bool vetoes, the fail-closed direction for a durability
     * action (submit publishes values; abort only discards).
     */
    public function withSubmitPredicate(?\Closure $predicate): self
    {
        return $this->mutate(submitPredicate: $predicate, submitPredicateSet: true);
    }

    /**
     * Set (or with null, clear) the abort gate. Same strict-literal-true law
     * as {@see self::withSubmitPredicate()} so host predicates behave alike
     * on both durability doors.
     */
    public function withAbortPredicate(?\Closure $predicate): self
    {
        return $this->mutate(abortPredicate: $predicate, abortPredicateSet: true);
    }

    /**
     * Single rebuild site: the binding-list setters
     * and the predicate setters all funnel here so the immutable snapshot has
     * exactly one construction path outside the canonical {@see self::new()}
     * factory. The predicate legs carry a Set sentinel because null means two
     * different things to THIS builder (leave alone vs clear) even though both
     * land on the same observable object — the AGENTS.md sentinel rule bites
     * only at the builder boundary, so the public surface stays a plain
     * `?Closure` (Confirm's validator/validatorSet carrier is the precedent).
     *
     * @param list<array{type: KeyType, alt?: bool, ctrl?: bool, shift?: bool}>|null $next
     * @param list<array{type: KeyType, alt?: bool, ctrl?: bool, shift?: bool}>|null $prev
     * @param list<array{type: KeyType, alt?: bool, ctrl?: bool, shift?: bool}>|null $submit
     * @param list<array{type: KeyType, alt?: bool, ctrl?: bool, shift?: bool}>|null $abort
     */
    private function mutate(
        ?array $next = null,
        ?array $prev = null,
        ?array $submit = null,
        ?array $abort = null,
        ?\Closure $submitPredicate = null,
        bool $submitPredicateSet = false,
        ?\Closure $abortPredicate = null,
        bool $abortPredicateSet = false,
    ): self {
        return new self(
            $next ?? $this->next,
            $prev ?? $this->prev,
            $submit ?? $this->submit,
            $abort ?? $this->abort,
            $submitPredicateSet ? $submitPredicate : $this->submitPredicate,
            $abortPredicateSet ? $abortPredicate : $this->abortPredicate,
        );
    }

    /**
     * @param list<array{type:KeyType,rune?:string,ctrl?:bool,alt?:bool,shift?:bool}> $entries
     */
    private static function anyMatches(array $entries, KeyMsg $msg): bool
    {
        foreach ($entries as $entry) {
            if (self::matches($entry, $msg)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array{type:KeyType,rune?:string,ctrl?:bool,alt?:bool,shift?:bool} $entry
     */
    private static function matches(array $entry, KeyMsg $msg): bool
    {
        if ($entry['type'] !== $msg->type) {
            return false;
        }
        if ($msg->type === KeyType::Char && isset($entry['rune'])) {
            if ($entry['rune'] !== $msg->rune) {
                return false;
            }
        }
        if (isset($entry['ctrl']) && $entry['ctrl'] !== $msg->ctrl) {
            return false;
        }
        if (isset($entry['alt']) && $entry['alt'] !== $msg->alt) {
            return false;
        }
        if (isset($entry['shift']) && $entry['shift'] !== $msg->shift) {
            return false;
        }
        return true;
    }
}