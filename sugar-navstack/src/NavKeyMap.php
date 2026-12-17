<?php

declare(strict_types=1);

namespace SugarCraft\NavStack;

use InvalidArgumentException;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;

use function in_array;
use function is_array;
use function implode;

/**
 * The breadcrumb bar's keyboard vocabulary: which chords drive the NS-16
 * focus family, spelled as data.
 *
 * This is the lib-local twin of sugar-forms' `FormKeyMap` by deliberate
 * precedent: both libs keep their own chord table because the host is
 * mounting a widget, not owning a global dispatcher — sugar-core's
 * `Keys\KeyBindings` is the canonical *host-level* registry, and a widget
 * answering through it would silently clobber the application's bindings
 * whenever both claim the same arrow. A pasted {@see Breadcrumb} carries
 * its defaults with it; {@see Breadcrumb::handleKey()} is the single
 * dispatch choke and the host's own KeyBindings stay untouched until the
 * map hands back FALSE (unclaimed).
 *
 * Defaults are the printable-free focus family — `home` first, `←`
 * previous, `→` next, `end` last — each matched only as the BARE key, so
 * chorded arrows stay the host's. Movement semantics live in Breadcrumb:
 * the map never clamps, it only recognises.
 *
 * The entry shape mirrors sugar-forms (and, through it, sugar-core's
 * serialized key-binding form): `array{type: KeyType, rune?: string,
 * ctrl?: bool, alt?: bool, shift?: bool}`. A listed modifier must match
 * exactly; an omitted modifier is a wildcard on that leg — and that law
 * covers MODIFIERS only: a `KeyType::Char` entry REQUIRES `rune`, refused
 * at both doors. A rune-less Char chord would be a catch-all swallowing
 * every typed character out of the host's input pipeline, and a
 * four-verb movement map has no legitimate action for that.
 *
 * Mirrors nothing upstream — charmbracelet's crumb bar has no key layer.
 */
final class NavKeyMap
{
    public const FOCUS_FIRST = 'focusFirst';

    public const FOCUS_PREVIOUS = 'focusPrevious';

    public const FOCUS_NEXT = 'focusNext';

    public const FOCUS_LAST = 'focusLast';

    /**
     * The dispatch order when several actions claim the same chord: the
     * first match in this order wins (mirrors sugar-core KeyBindings'
     * first-come priority), so a collision is deterministic, never a race.
     */
    public const ACTION_ORDER = [self::FOCUS_FIRST, self::FOCUS_PREVIOUS, self::FOCUS_NEXT, self::FOCUS_LAST];

    /**
     * Action => purpose, in the vocabulary help surfaces present. Shipped
     * as DATA (the datepicker `Model::keymap()` precedent): the bar itself
     * renders no help overlay, so there are no UI strings to localize —
     * hosts compose their own legend from {@see help()}.
     */
    public const PURPOSES = [
        self::FOCUS_FIRST => 'Focus the first crumb',
        self::FOCUS_PREVIOUS => 'Focus the previous crumb',
        self::FOCUS_NEXT => 'Focus the next crumb',
        self::FOCUS_LAST => 'Focus the last crumb',
    ];

    /**
     * @param array<string, list<array{type: KeyType, rune?: string, ctrl?: bool, alt?: bool, shift?: bool}>> $bindings action => chords; only bound actions are claimed
     */
    public function __construct(public readonly array $bindings = [])
    {
        foreach ($this->bindings as $action => $chords) {
            self::refuseUnknownAction($action);
            self::refuseEmptyChords($action, $chords);
            foreach ($chords as $chord) {
                if (! is_array($chord) || ! ($chord['type'] ?? null) instanceof KeyType) {
                    throw new InvalidArgumentException(
                        'Nav action ' . $action . ' chords need an array with a KeyType "type".'
                    );
                }

                if ($chord['type'] === KeyType::Char && ! isset($chord['rune'])) {
                    throw new InvalidArgumentException(
                        'Nav action ' . $action . ' Char chords need a "rune".'
                    );
                }
            }
        }
    }

    /**
     * The shipped vocabulary: bare Home / Left / Right / End driving the
     * focus family, in the Breadcrumb's own intent semantics.
     */
    public static function new(): self
    {
        return new self([
            self::FOCUS_FIRST => [
                ['type' => KeyType::Home, 'ctrl' => false, 'alt' => false, 'shift' => false],
            ],
            self::FOCUS_PREVIOUS => [
                ['type' => KeyType::Left, 'ctrl' => false, 'alt' => false, 'shift' => false],
            ],
            self::FOCUS_NEXT => [
                ['type' => KeyType::Right, 'ctrl' => false, 'alt' => false, 'shift' => false],
            ],
            self::FOCUS_LAST => [
                ['type' => KeyType::End, 'ctrl' => false, 'alt' => false, 'shift' => false],
            ],
        ]);
    }

    /**
     * The single dispatch choke: the first action (in ACTION_ORDER) whose
     * chords claim the key, or null — the host's fall-through signal.
     */
    public function match(KeyMsg $msg): ?string
    {
        foreach (self::ACTION_ORDER as $action) {
            if (isset($this->bindings[$action]) && self::anyMatches($this->bindings[$action], $msg)) {
                return $action;
            }
        }

        return null;
    }

    /**
     * Whether this map claims any chord for the action at all.
     */
    public function isBound(string $action): bool
    {
        self::refuseUnknownAction($action);

        return isset($this->bindings[$action]);
    }

    /**
     * Replace one action's chords — the pair that replaces the retired
     * per-key setters: hosts edit the map object, never the live table.
     */
    public function withAction(string $action, array $chords): self
    {
        self::refuseUnknownAction($action);
        self::refuseEmptyChords($action, $chords);
        foreach ($chords as $chord) {
            if (! is_array($chord) || ! ($chord['type'] ?? null) instanceof KeyType) {
                throw new InvalidArgumentException(
                    'Nav action ' . $action . ' chords need an array with a KeyType "type".'
                );
            }

            if ($chord['type'] === KeyType::Char && ! isset($chord['rune'])) {
                throw new InvalidArgumentException(
                    'Nav action ' . $action . ' Char chords need a "rune".'
                );
            }
        }

        $bindings = $this->bindings;
        $bindings[$action] = $chords;

        return $this->mutate($bindings);
    }

    /**
     * Merge several actions' chords in one rebuild (the shape
     * KeyBindings::registerAll serves for hosts seeding a full map).
     */
    public function withActions(array $overrides): self
    {
        $bindings = $this->bindings;

        foreach ($overrides as $action => $chords) {
            self::refuseUnknownAction($action);
            self::refuseEmptyChords($action, $chords);
            $bindings[$action] = $chords;
        }

        return $this->mutate($bindings);
    }

    /**
     * Free an action's keys entirely — handleKey() then falls through with
     * FALSE, leaving the vocabulary to the host.
     */
    public function withoutAction(string $action): self
    {
        self::refuseUnknownAction($action);

        $bindings = $this->bindings;
        unset($bindings[$action]);

        return $this->mutate($bindings);
    }

    /**
     * Human spellings for one action's chords ('home', 'ctrl+→', …).
     *
     * @return list<string>
     */
    public function describe(string $action): array
    {
        self::refuseUnknownAction($action);

        if (! isset($this->bindings[$action])) {
            return [];
        }

        $out = [];
        foreach ($this->bindings[$action] as $entry) {
            $out[] = self::entryLabel($entry);
        }

        return $out;
    }

    /**
     * The help surface as data — key spelling => purpose, one row per
     * chord spelling in action order. Duplicated purposes across chords
     * are the point: the legend lists keys, not commands. When two
     * actions claim the same spelling, the FIRST one in ACTION_ORDER
     * keeps the row — the same winner {@see match()} dispatches — so
     * the legend never advertises an action that can never fire; the
     * collision costs a row, never the truth. No cross-action dedup
     * exists at the doors: this priority is the documented rule
     * (sugar-navstack-024).
     *
     * @return array<string,string>
     */
    public function help(): array
    {
        $rows = [];

        foreach (self::ACTION_ORDER as $action) {
            if (! isset($this->bindings[$action])) {
                continue;
            }

            foreach ($this->bindings[$action] as $entry) {
                $label = self::entryLabel($entry);

                if (isset($rows[$label])) {
                    continue;
                }

                $rows[$label] = self::PURPOSES[$action];
            }
        }

        return $rows;
    }

    /**
     * The one rebuild site every setter funnels through (the SF-41 /
     * sugar-forms-057 law kept as its own contract here): nothing else in
     * this class constructs a map, so no setter can drift a field.
     *
     * @param array<string, list<array{type: KeyType, rune?: string, ctrl?: bool, alt?: bool, shift?: bool}>> $bindings
     */
    private function mutate(array $bindings): self
    {
        return new self($bindings);
    }

    private static function refuseUnknownAction(string $action): void
    {
        if (! in_array($action, self::ACTION_ORDER, true)) {
            throw new InvalidArgumentException('Unknown nav action: ' . $action . '.');
        }
    }

    /**
     * @param list<array{type: KeyType, rune?: string, ctrl?: bool, alt?: bool, shift?: bool}> $chords
     */
    private static function refuseEmptyChords(string $action, array $chords): void
    {
        if ($chords === []) {
            throw new InvalidArgumentException('Nav action ' . $action . ' needs at least one chord.');
        }
    }

    /**
     * @param list<array{type: KeyType, rune?: string, ctrl?: bool, alt?: bool, shift?: bool}> $entries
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
     * @param array{type: KeyType, rune?: string, ctrl?: bool, alt?: bool, shift?: bool} $entry
     */
    private static function matches(array $entry, KeyMsg $msg): bool
    {
        if ($entry['type'] !== $msg->type) {
            return false;
        }

        if ($entry['type'] === KeyType::Char && isset($entry['rune']) && $entry['rune'] !== $msg->rune) {
            return false;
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

    /**
     * The same human-help spelling sugar-forms' map uses (arrows, `esc`,
     * bare runes, `ctrl+…` prefixes), extended with `home`/`end`.
     *
     * @param array{type: KeyType, rune?: string, ctrl?: bool, alt?: bool, shift?: bool} $entry
     */
    private static function entryLabel(array $entry): string
    {
        $base = match ($entry['type']) {
            KeyType::Left => '←',
            KeyType::Right => '→',
            KeyType::Up => '↑',
            KeyType::Down => '↓',
            KeyType::Home => 'home',
            KeyType::End => 'end',
            KeyType::Escape => 'esc',
            KeyType::Char => $entry['rune'] ?? '?',
            default => $entry['type']->value,
        };

        $prefix = '';

        if (! empty($entry['ctrl'])) {
            $prefix .= 'ctrl+';
        }

        if (! empty($entry['alt'])) {
            $prefix .= 'alt+';
        }

        if (! empty($entry['shift'])) {
            $prefix .= 'shift+';
        }

        return $prefix . $base;
    }
}
