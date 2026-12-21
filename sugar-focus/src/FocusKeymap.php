<?php

declare(strict_types=1);

namespace SugarCraft\Focus;

use Countable;
use InvalidArgumentException;
use JsonException;
use JsonSerializable;
use SugarCraft\Focus\Support\IdDescriptor;

use function array_fill_keys;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_search;
use function array_values;
use function count;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function strval;

use const JSON_THROW_ON_ERROR;

/**
 * Key bindings indexed by focus region — the routing half that FocusRing stops short of.
 *
 * The ring decides WHERE focus is; this decides what a key DOES there. The
 * join is one call: hand actionForRing() the ring and the key, and it answers
 * only for a focus the ring's wall actually lets through.
 *
 * {@code
 *     $action = $keys->actionForRing($ring, 'tab');
 * }
 *
 * Passing a region id to actionFor() by hand stays available to a host that
 * owns the wall itself; what it must not do is route keys off a bare
 * current(). Focus legally PARKS on a disabled region, and on an empty ring
 * current() is null — cast to a string that is '', which names no region, so
 * the keystroke is swallowed in silence instead of answering honestly that
 * nothing here is reachable.
 *
 * This is the keymap-per-region join the README's modal ritual always assumed
 * but never owned: the ring's disabled wall gates WHERE keys may land, the
 * keymap names WHAT they mean per region, and because both are keyed by the
 * same ids, a dialog's keys are simply a dialog region — no trap plumbing, no
 * shadow tables, no second source of truth for "which pane is this".
 *
 * Original SugarCraft design: upstream Go counterparts carry no keybinding
 * surface at all (bubbles' key handling lives in the app), so there is nothing
 * to mirror — only the house invariants to keep. Keys are OPAQUE strings: this
 * library stays dependency-free, hosts choose the vocabulary (sugar-input
 * enums, candy-code's normalized "ctrl+k" spellings, literal bytes — anything
 * the host can name consistently), and no key ever dies at a wire boundary
 * here because nothing here speaks wire formats.
 *
 * Immutability matches the ring exactly: every mutator returns a new map —
 * except the no-ops, which return $this unchanged. A bind that would store
 * what is already stored, or an unbind of an unbound key, costs nothing and
 * moves nothing; identity is the cheapest correct answer, and hosts may
 * compare maps with === to learn whether anything moved.
 *
 * Errors follow the query doctrine the ring established: mutations demand
 * their target (binding into an unregistered region is a bug caught at the
 * call), while queries answer about what is (actionFor() on an unknown region
 * reports null because asking is harmless). Message literals carry a
 * fixed-sentence core, and where a message names the offending region or key
 * the caller text arrives only as a quoted, clipped descriptor through the
 * shared Support\IdDescriptor sanitizer — the same mechanism the ring's
 * ofStrict() error proves safe — so a hostile name can never forge terminal
 * output through an error the host prints verbatim.
 */
final class FocusKeymap implements Countable, JsonSerializable
{
    /**
     * Error message literals. The sentences are stable; where a message names
     * an offending region or key (see the class docblock), the caller text is
     * appended as a quoted descriptor through IdDescriptor::describe() —
     * escaped and clipped, never raw.
     */
    private const string EMPTY_REGION = 'A region name cannot be empty.';
    private const string EMPTY_KEY = 'A keymap binding needs a non-empty key.';
    private const string EMPTY_ACTION = 'A keymap binding needs a non-empty action.';
    private const string DUPLICATE_REGION = 'A region can only be registered once.';
    private const string UNKNOWN_REGION = 'The region is not registered in this keymap.';
    private const string OF_REQUIRES_REGIONS = 'FocusKeymap::of() requires at least one region; use new() for an empty map.';
    private const string RESTORE_REGIONS_SHAPE = 'The snapshot regions must be an ordered list of names.';
    private const string RESTORE_BINDINGS_SHAPE = 'The snapshot bindings must be a map of region names to key maps.';
    private const string RESTORE_UNLISTED_REGION = 'The snapshot binds keys for a region its list does not name.';
    private const string RESTORE_KEY_MAP_SHAPE = 'Each snapshot key map must be an associative array of non-empty keys to actions.';
    private const string RESTORE_ACTION_SHAPE = 'Every snapshot binding needs a non-empty string action.';
    private const string REPLACE_BINDINGS_SHAPE = 'Bindings must be an associative array of non-empty keys to non-empty actions.';

    /**
     * Context phrases appended to the fixed-sentence cores above, each
     * followed by the quoted descriptor of the offending region/key.
     */
    private const string CONTEXT_UNLISTED_REGION = 'Unlisted region:';
    private const string CONTEXT_KEY_MAP_REGION = 'Region with the malformed key map:';
    private const string CONTEXT_KEY_MAP_KEY = 'Malformed key:';
    private const string CONTEXT_ACTION_KEY = 'Key with the malformed action:';
    private const string CONTEXT_UNKNOWN_REGION = 'Unknown region:';

    /**
     * @param list<string> $regionOrder every region this map knows, in registration order
     * @param array<string, array<array-key, string>> $bindings region => (key => action); stored
     *        maps may hold int keys for digit-string names — PHP's array coercion runs on both
     *        write and lookup identically, so the round-trip never diverges
     */
    private function __construct(
        private readonly array $regionOrder,
        private readonly array $bindings,
    ) {}

    /**
     * An empty map — the seed before addRegion() calls.
     */
    public static function new(): self
    {
        /** @var self $map */
        $map = new self([], []);

        return $map;
    }

    /**
     * A map with regions but no bindings yet — the shape a host builds when
     * the region names are known up front (usually: the ring's enabled ids).
     *
     * @throws InvalidArgumentException on an empty or repeated region name
     */
    public static function of(string ...$regions): self
    {
        if ($regions === []) {
            throw new InvalidArgumentException(self::OF_REQUIRES_REGIONS);
        }

        return self::new()->addRegion(...$regions);
    }

    /**
     * An empty regions list is legal — it restores an empty map, the exact
     * read-back of new().
     *
     * @throws InvalidArgumentException on malformed input (regions missing
     * or not a list, empty name, repeated name)
     */
    public static function restore(array $snapshot): self
    {
        $rawRegions = $snapshot['regions'] ?? null;
        if (!is_array($rawRegions) || !array_is_list($rawRegions)) {
            throw new InvalidArgumentException(self::RESTORE_REGIONS_SHAPE);
        }

        $regions = [];
        $ordered = [];
        $bindings = [];
        foreach ($rawRegions as $region) {
            if (!is_string($region) && !is_int($region)) {
                throw new InvalidArgumentException(self::RESTORE_REGIONS_SHAPE);
            }
            $name = strval($region);
            if ($name === '') {
                throw new InvalidArgumentException(self::EMPTY_REGION);
            }
            if (isset($regions[$name])) {
                throw new InvalidArgumentException(self::DUPLICATE_REGION);
            }
            $regions[$name] = true;
            $bindings[$name] = [];
            // Pushed as a VALUE: digit-string names would otherwise come back
            // as ints through array_keys() — PHP coerces numeric keys, so the
            // list contract needs positional storage, not a map's keys.
            $ordered[] = $name;
        }

        $rawBindings = $snapshot['bindings'] ?? [];
        if (!is_array($rawBindings)) {
            throw new InvalidArgumentException(self::RESTORE_BINDINGS_SHAPE);
        }

        // $bindings already carries one seeded entry per listed region (the
        // registration invariant addRegion() keeps); this loop overlays the
        // snapshot's tables onto it.
        foreach ($rawBindings as $region => $keys) {
            $name = strval($region);
            if (!isset($regions[$name])) {
                throw new InvalidArgumentException(self::RESTORE_UNLISTED_REGION . ' ' . self::CONTEXT_UNLISTED_REGION . ' "' . IdDescriptor::describe($name) . '"');
            }
            if (!is_array($keys)) {
                throw new InvalidArgumentException(self::RESTORE_KEY_MAP_SHAPE . ' ' . self::CONTEXT_KEY_MAP_REGION . ' "' . IdDescriptor::describe($name) . '"');
            }
            $stored = [];
            foreach ($keys as $key => $action) {
                if (!is_string($key) && !is_int($key)) {
                    throw new InvalidArgumentException(self::RESTORE_KEY_MAP_SHAPE . ' ' . self::CONTEXT_KEY_MAP_KEY . ' "' . IdDescriptor::describe(strval($key)) . '"');
                }
                if (strval($key) === '') {
                    throw new InvalidArgumentException(self::EMPTY_KEY);
                }
                if (!is_string($action) || $action === '') {
                    throw new InvalidArgumentException(self::RESTORE_ACTION_SHAPE . ' ' . self::CONTEXT_ACTION_KEY . ' "' . IdDescriptor::describe(strval($key)) . '"');
                }
                $stored[$key] = $action;
            }
            $bindings[$name] = $stored;
        }

        return new self($ordered, $bindings);
    }

    /**
     * The restore()/jsonSerialize() pair read back from JSON text — the shape
     * a session store keeps, one compact snapshot instead of two hand-built
     * tables.
     *
     * Returns null when the text is not parseable JSON (no input is ever
     * blamed in an exception for what may be a typo in a config file); a
     * well-formed object that fails restore()'s shape validation still
     * throws — that is corruption worth naming, not silence.
     */
    public static function fromJson(string $json): ?self
    {
        try {
            /** @var array<array-key, mixed> $decoded */
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return self::restore($decoded);
    }

    /**
     * Regions in registration order — the iteration order a settings editor
     * would show, and the order restore() round-trips.
     *
     * @return list<string>
     */
    public function regions(): array
    {
        return $this->regionOrder;
    }

    public function hasRegion(string $region): bool
    {
        return array_key_exists($region, $this->bindings);
    }

    /**
     * The region names as a set for O(1) existence checks by hosts that route
     * hot paths through here (the ring's idSet is the same trick).
     *
     * @return array<string, true>
     */
    public function regionSet(): array
    {
        return array_fill_keys($this->regionOrder, true);
    }

    public function count(): int
    {
        return count($this->regionOrder);
    }

    public function isEmpty(): bool
    {
        return $this->regionOrder === [];
    }

    /**
     * Every binding across every region — the count a modal ritual checks
     * before painting key hints for the dialog.
     */
    public function totalBindings(): int
    {
        $total = 0;
        foreach ($this->bindings as $keys) {
            $total += count($keys);
        }

        return $total;
    }

    /**
     * Register regions — bindings live under them, so they come first.
     * Registration order is preserved through removals and reported back by
     * regions(); duplicate names are refused (two meanings for one id is how
     * routing bugs happen).
     *
     * @throws InvalidArgumentException on an empty or repeated region name
     */
    public function addRegion(string ...$regions): self
    {
        $order = $this->regionOrder;
        $bindings = $this->bindings;

        foreach ($regions as $region) {
            if ($region === '') {
                throw new InvalidArgumentException(self::EMPTY_REGION);
            }
            if (array_key_exists($region, $bindings)) {
                throw new InvalidArgumentException(self::DUPLICATE_REGION);
            }
            $order[] = $region;
            $bindings[$region] = [];
        }

        return new self($order, $bindings);
    }

    /**
     * Forget regions and everything bound under them — the symmetric undo of
     * addRegion(), for a dialog pane torn down completely.
     *
     * @throws InvalidArgumentException on a region the map does not know
     */
    public function removeRegion(string ...$regions): self
    {
        $order = $this->regionOrder;
        $bindings = $this->bindings;

        foreach ($regions as $region) {
            if (!array_key_exists($region, $bindings)) {
                throw new InvalidArgumentException(self::UNKNOWN_REGION . ' ' . self::CONTEXT_UNKNOWN_REGION . ' "' . IdDescriptor::describe($region) . '"');
            }
            unset($bindings[$region]);
            $at = array_search($region, $order, true);
            if ($at !== false) {
                unset($order[$at]);
            }
        }

        return new self(array_values($order), $bindings);
    }

    /**
     * Bind a key to an action within one region.
     *
     * The region must be registered — binding into a phantom region is a
     * typo, not a wish. Re-binding a key to the same action returns this map
     * unchanged (identity no-op); to any other action, a new one with the
     * replacement in place.
     *
     * @throws InvalidArgumentException on an unregistered region, empty key, or empty action
     */
    public function bind(string $region, string $key, string $action): self
    {
        $this->assertKnownRegion($region);
        if ($key === '') {
            throw new InvalidArgumentException(self::EMPTY_KEY);
        }
        if ($action === '') {
            throw new InvalidArgumentException(self::EMPTY_ACTION);
        }

        /** @var array<array-key, string> $stored */
        $stored = $this->bindings[$region];
        if (isset($stored[$key]) && $stored[$key] === $action) {
            return $this;
        }

        $stored[$key] = $action;

        return $this->mutate($this->regionOrder, $this->swap($region, $stored));
    }

    /**
     * Drop one binding. An unbound key within a known region is a no-op (the
     * idempotent clear the ring's enable() is for state); an unknown region
     * is refused like bind().
     *
     * @throws InvalidArgumentException on an unregistered region
     */
    public function unbind(string $region, string $key): self
    {
        $this->assertKnownRegion($region);

        /** @var array<array-key, string> $stored */
        $stored = $this->bindings[$region];
        if (!isset($stored[$key])) {
            return $this;
        }

        unset($stored[$key]);

        return $this->mutate($this->regionOrder, $this->swap($region, $stored));
    }

    /**
     * Replace a region's whole key table at once — locale rebinds, layout
     * swaps, or a host that stores bindings externally and refreshes them on
     * load. Validated like bind(); always returns a new map.
     *
     * @param array<array-key, string> $bindings key => action (a list table keys positionally from '0')
     *
     * @throws InvalidArgumentException on an unregistered region or a malformed table
     */
    public function replace(string $region, array $bindings): self
    {
        $this->assertKnownRegion($region);

        return $this->mutate($this->regionOrder, $this->swap($region, $this->validatedTable($bindings)));
    }

    /**
     * Overlay bindings onto a region without disturbing the rest — the modal
     * ritual's helper: merge the dialog's keys over its region when it opens,
     * and background regions were never touched, so closing needs no undo.
     *
     * @param array<array-key, string> $additional key => action (a list table keys positionally from '0')
     *
     * @throws InvalidArgumentException on an unregistered region or a malformed table
     */
    public function mergeRegionBindings(string $region, array $additional): self
    {
        $this->assertKnownRegion($region);

        /** @var array<array-key, string> $merged */
        $merged = $this->bindings[$region];
        foreach ($this->validatedTable($additional) as $key => $action) {
            $merged[$key] = $action;
        }

        return $this->mutate($this->regionOrder, $this->swap($region, $merged));
    }

    /**
     * What a key means in a region — the routing answer. Null for both an
     * unknown region and an unbound key: queries report, they do not blame.
     */
    public function actionFor(string $region, string $key): ?string
    {
        /** @var array<array-key, string> $stored */
        $stored = $this->bindings[$region] ?? [];

        return $stored[$key] ?? null;
    }

    /**
     * What a key means wherever the ring is focused right now — the gated
     * conjunction of the two surfaces in one named verb.
     *
     * Null when the ring is empty (there is no region to route into) or when
     * its current() is disabled (focus is parked behind the wall traversal
     * skips), so a parked panel can never fire its shortcuts. Anywhere else
     * this delegates to actionFor() with the focused id, which keeps the
     * query doctrine intact: an unbound key still answers null, so the gate
     * adds the wall and no new failure mode.
     *
     * The alternative is every host re-deriving current() plus isEnabled() at
     * its own call site, which is how the `(string)` cast on a null current()
     * reached a shipped recipe; naming the conjunction here is what stops it.
     */
    public function actionForRing(FocusRing $ring, string $key): ?string
    {
        $id = $ring->current();
        if ($id === null || !$ring->isEnabled($id)) {
            return null;
        }

        return $this->actionFor($id, $key);
    }

    public function isBound(string $region, string $key): bool
    {
        return $this->actionFor($region, $key) !== null;
    }

    /**
     * The keys bound in a region, binding order preserved. Digit-string names
     * come back as strings even though PHP stores them as ints (the coercion
     * runs identically on lookup, so both spellings resolve the same action).
     *
     * @return list<string>
     */
    public function keysFor(string $region): array
    {
        /** @var array<array-key, string> $stored */
        $stored = $this->bindings[$region] ?? [];

        return array_map(strval(...), array_keys($stored));
    }

    /**
     * The whole table for one region, key names cast to strings.
     *
     * @return array<string, string>
     */
    public function bindingsFor(string $region): array
    {
        /** @var array<array-key, string> $stored */
        $stored = $this->bindings[$region] ?? [];
        $named = [];
        foreach ($stored as $key => $action) {
            $named[strval($key)] = $action;
        }

        return $named;
    }

    /**
     * @return array{regions: list<string>, bindings: array<string, array<array-key, string>>}
     */
    public function jsonSerialize(): array
    {
        return [
            'regions' => $this->regionOrder,
            'bindings' => $this->bindings,
        ];
    }

    /**
     * @param list<string> $regionOrder
     * @param array<string, array<array-key, string>> $bindings
     */
    private function mutate(array $regionOrder, array $bindings): self
    {
        return new self($regionOrder, $bindings);
    }

    /**
     * @param array<array-key, string> $table
     *
     * @return array<string, array<array-key, string>>
     */
    private function swap(string $region, array $table): array
    {
        $bindings = $this->bindings;
        $bindings[$region] = $table;

        return $bindings;
    }

    /**
     * Validate a caller-supplied key table: keys must be names (int or
     * string, non-empty when cast — digit-string coercion applies as it does
     * in bind()), actions must be non-empty strings.
     *
     * @param array<array-key, mixed> $table key => action (a list table keys positionally from '0')
     *
     * @return array<array-key, string>
     *
     * @throws InvalidArgumentException on any malformed row
     */
    private function validatedTable(array $table): array
    {
        $checked = [];
        foreach ($table as $key => $action) {
            if (!is_string($key) && !is_int($key)) {
                throw new InvalidArgumentException(self::REPLACE_BINDINGS_SHAPE);
            }
            if (strval($key) === '') {
                throw new InvalidArgumentException(self::EMPTY_KEY);
            }
            if (!is_string($action) || $action === '') {
                throw new InvalidArgumentException(self::REPLACE_BINDINGS_SHAPE);
            }
            $checked[$key] = $action;
        }

        return $checked;
    }

    /**
     * The mutation entry gate: an unknown region is refused; the empty name
     * would never have been registered, so its absence means "not known" —
     * one honest message rather than a spelling quiz.
     *
     * @throws InvalidArgumentException
     */
    private function assertKnownRegion(string $region): void
    {
        if ($region !== '' && array_key_exists($region, $this->bindings)) {
            return;
        }

        throw new InvalidArgumentException(self::UNKNOWN_REGION . ' ' . self::CONTEXT_UNKNOWN_REGION . ' "' . IdDescriptor::describe($region) . '"');
    }
}
