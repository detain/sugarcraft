<?php

declare(strict_types=1);

namespace SugarCraft\Core\Util\Tty;

/**
 * Platform-specific TTY backend contract.
 *
 * Each concrete backend (PosixBackend, WindowsBackend) wraps the native
 * TTY primitives for its platform.  The façade ({@see \SugarCraft\Core\Util\Tty})
 * delegates to the appropriate backend at construction time so that all
 * public API methods remain platform-agnostic.
 */
interface Backend
{
    /**
     * drainSignals() return: a Ctrl+C (or equivalent) interrupt was received.
     */
    public const SIGNAL_INTERRUPT = 1;

    /**
     * drainSignals() return: the terminal was resized.
     */
    public const SIGNAL_RESIZE = 2;

    /**
     * Returns true when the wrapped stream is a terminal device.
     */
    public function isTty(): bool;

    /**
     * Open the controlling terminal directly (`/dev/tty` on POSIX,
     * `CONIN$`/`CONOUT$` on Windows).  This allows a program to read
     * keys even when stdin is redirected from a file or another process.
     *
     * Returns `[input, output]` handles on success, or `null` when the
     * controlling terminal cannot be opened (sandboxed or non-existent) and,
     * on Windows, when neither stdout nor stderr is a console: the devices
     * open there for a console nobody sees as well.
     *
     * @return array{0:resource,1:resource}|null
     */
    public static function openTty(): ?array;

    /**
     * The single last-resort answer every backend returns from `size()` when
     * no detection arm reaches a real terminal.
     *
     * Historically the two backends disagreed under this one contract: POSIX
     * answered 200x60 while Windows answered 80x24, so consumers could not
     * predict the fallback from the interface alone (review finding m17 —
     * root cause of the fleet-wide "80x24 vs 60x200" puzzle). The unified
     * value is the POSIX answer because it is the shape already relied on by
     * the TUI consumers' own fallback pins.
     *
     * @var array{cols:int, rows:int}
     */
    public const LAST_RESORT_SIZE = ['cols' => 200, 'rows' => 60];

    /**
     * Returns the current terminal dimensions as `[cols, rows]`.
     *
     * When every detection arm fails, the answer is exactly
     * `self::LAST_RESORT_SIZE` — no backend may answer differently.
     *
     * @return array{cols:int, rows:int}
     */
    public function size(): array;

    /**
     * Put the terminal into raw mode (no line buffering, no echo).
     * Backends that do not support raw mode are no-ops.
     */
    public function enableRawMode(): void;

    /**
     * Restore the terminal to its pre-{@see enableRawMode()} state.
     * Safe to call even when raw mode was never enabled.
     */
    public function restore(): void;

    /**
     * Register a callback to be invoked whenever the terminal is resized.
     * Returns `true` when the handler was installed, `false` when the
     * platform does not support resize signalling.
     *
     * The callback receives `(int $cols, int $rows)`.
     */
    public static function onResize(\Closure $onResize): bool;

    /**
     * Drain any pending resize or interrupt signals.
     *
     * Call once per event-loop tick.  Returns a bitmask of the signals
     * that were dispatched (zero or more of SIGNAL_INTERRUPT |
     * SIGNAL_RESIZE), or `false` when the platform does not support
     * signal draining (should not happen on Windows or POSIX).
     *
     * @return int|false bitmask of dispatched signals, or false on error
     */
    public static function drainSignals(): int|false;

    /**
     * Restore the pre-raw snapshot when a raw session left one live,
     * and otherwise save the current state for the next call to restore.
     *
     * enableRawMode() seeds the shared snapshot first-writer-wins (POSIX
     * sugar-core-107, Windows sc-40), so the first call after a raw
     * session restores the true original and clears the slot.  Only with
     * no raw session in the process history does the classic two-call
     * shape apply: the first call saves the state, the second restores
     * it.  Used by
     * {@see \SugarCraft\Core\Util\Tty::restoreLast()} to implement a
     * panic-handler restore that works outside a Program instance.
     */
    public static function restoreLast(): void;
}
