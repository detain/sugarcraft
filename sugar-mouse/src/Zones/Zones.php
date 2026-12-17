<?php

declare(strict_types=1);

namespace SugarCraft\Mouse\Zones;

use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;

/**
 * Package-level facade over a single shared {@see Manager} instance.
 *
 * Mirrors upstream bubblezone's package-level surface:
 * `bubblezone.DefaultManager` (the singleton) plus the free functions
 * `NewPrefix`, `Mark`, `Clear`, `Get`, `Scan`, `Close`, `SetEnabled`,
 * `Enabled`. PHP has no autoloadable free functions in arbitrary
 * namespaces, so the surface ships as static methods on this class.
 * The semantics are identical: every call routes through the shared
 * manager returned by {@see defaultManager()}.
 *
 * ```php
 * use SugarCraft\Mouse\Zones\Zones;
 *
 * // mark / scan with the package-level default manager.
 * $rendered = Zones::mark('header', $header)
 *           . "\n"
 *           . Zones::mark('footer', $footer);
 * $cleaned  = Zones::scan($rendered);
 * if (Zones::get('header')?->inBounds($mouse)) { … }
 * ```
 *
 * Prefer an injected {@see ZoneRegistry} (or an explicit
 * `Manager::newUnprefixed()`) per program when you want isolation between
 * sub-trees (e.g. tests, library composition). The facade is convenient for
 * app code that has only one UI tree.
 *
 * The facade's default manager lives in ONE {@see ZoneRegistry} instance
 * ({@see registry()}), and {@see setRegistry()} swaps or resets it
 * wholesale. The slot holding it and the process-wide auto prefix counter
 * every {@see ZoneRegistry::new()} registry shares are the only static
 * state in the Zones layer.
 *
 * **Phase-5 decision (2026-12-17, sugar-mouse-012): deprecated with a
 * sunset, not adopted.** The fleet audit found zero consumers of this
 * facade outside this package, and the global-state hazard stands
 * unsolved: one process-wide registry slot plus the shared auto-prefix
 * counter means two programs living in one process interfere through
 * `mark()` / `scan()` / `get()`. New code owns its scope — build a
 * {@see ZoneRegistry} (or an explicit {@see Manager::newUnprefixed()})
 * per program and pass it around, as the note above already advises.
 * The class ships behavior-unchanged for existing callers until the
 * sunset ledger removes it; {@see newPrefix()} below names the one door
 * that sunset must relocate first.
 *
 * @deprecated Since 2026-12-17 (sugar-mouse-012). Not a rename — there is
 *             no single replacement symbol; the replacement is the
 *             discipline of owning a {@see ZoneRegistry} per program.
 *             Removal is a gated BC decision tracked by the sunset
 *             ledger, not an accident.
 */
final class Zones
{
    private static ?ZoneRegistry $registry = null;

    private function __construct()
    {
    }

    /**
     * The process registry the facade and the static
     * {@see Manager::newPrefix()} route through, built lazily on first use.
     */
    public static function registry(): ZoneRegistry
    {
        return self::$registry ??= ZoneRegistry::new();
    }

    /**
     * Replace the process registry; null resets it to an empty default
     * manager while auto prefixes keep counting up, so no process-registry
     * prefix is ever issued twice ({@see ZoneRegistry::successor()}). A
     * {@see ZoneRegistry::new()} registry draws from the same process-wide
     * counter, so injecting one keeps that guarantee; an injected
     * {@see ZoneRegistry::isolated()} registry keeps its own counter, and its
     * managers may share a prefix with another registry's and must not scan
     * each other's frames.
     */
    public static function setRegistry(?ZoneRegistry $registry): void
    {
        self::$registry = $registry ?? self::$registry?->successor();
    }

    /**
     * The shared default {@see Manager} of the process registry. Lazily
     * constructed on first access; survives between calls so zone state
     * persists across `mark() → scan() → get()` cycles.
     */
    public static function defaultManager(): Manager
    {
        return self::registry()->defaultManager();
    }

    /**
     * Replace the shared default manager. Mostly useful in tests
     * (`tearDown(): Zones::setDefaultManager(null)` flushes state)
     * or when you want every package-level call to route through a
     * pre-configured prefixed manager.
     */
    public static function setDefaultManager(?Manager $m): void
    {
        self::registry()->setDefaultManager($m);
    }

    /** Mirrors bubblezone's package-level `Mark`. */
    public static function mark(string $id, string $content): string
    {
        return self::defaultManager()->mark($id, $content);
    }

    /** Mirrors bubblezone's `Scan`. `$width` clamps zone columns into [1, $width]. */
    public static function scan(string $rendered, ?int $width = null): string
    {
        return self::defaultManager()->scan($rendered, $width);
    }

    /** Mirrors bubblezone's `Get`. */
    public static function get(string $id): ?Zone
    {
        return self::defaultManager()->get($id);
    }

    /**
     * Mirrors bubblezone's `Clear`. Pass an id to drop a single zone; omit to wipe
     * every zone tracked by the default manager.
     */
    public static function clear(?string $id = null): void
    {
        self::defaultManager()->clear($id);
    }

    /**
     * Mirrors bubblezone's `Close`. After calling this the default manager
     * is disabled (mark / scan become pass-through) and its registry is
     * dropped — Idempotent. WARNING: subsequent package-level calls
     * (`Zones::mark` / `Zones::scan` / `Zones::get` …) then pass through
     * silently and hit-tests resolve nothing, i.e. a whole dead UI with no
     * error. Re-arm with `Zones::setDefaultManager(null)`, which lazily
     * builds a fresh enabled default on the next access.
     */
    public static function close(): void
    {
        self::defaultManager()->close();
    }

    /** Mirrors bubblezone's `SetEnabled`. */
    public static function setEnabled(bool $on): void
    {
        self::defaultManager()->setEnabled($on);
    }

    /** Mirrors bubblezone's `Enabled`. */
    public static function isEnabled(): bool
    {
        return self::defaultManager()->isEnabled();
    }

    /**
     * Mirrors bubblezone's `NewPrefix` — but unlike upstream (reported to
     * return a string prefix scoped to the default manager; that shape is a
     * could-not-verify entry in the research note, no upstream clone check
     * as of 2026-12-17), this returns a
     * **fresh prefixed Manager**. Compose multiple components by
     * giving each its own prefixed manager rather than sharing the
     * default. Draws from the process registry's counter, with the same
     * {@see ZoneRegistry::isolated()} injection caveat as
     * {@see Manager::newPrefix()}.
     *
     * Routing note for the facade's sunset: the static
     * {@see Manager::newPrefix()} door routes through {@see registry()}
     * on this class, so removing the facade wholesale first requires
     * relocating that registry slot (and the process-wide counter behind
     * it) onto {@see ZoneRegistry} itself.
     */
    public static function newPrefix(string $prefix = ''): Manager
    {
        return self::registry()->newPrefix($prefix);
    }

    /** Mirrors bubblezone's `AnyInBounds`. */
    public static function anyInBounds(Msg $mouse): ?Zone
    {
        return self::defaultManager()->anyInBounds($mouse);
    }

    /** Mirrors bubblezone's `AnyInBoundsAndUpdate`. */
    public static function anyInBoundsAndUpdate(Model $model, Msg $mouse): array
    {
        return self::defaultManager()->anyInBoundsAndUpdate($model, $mouse);
    }
}
