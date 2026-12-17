<?php

declare(strict_types=1);

namespace SugarCraft\Code\Context;

/**
 * A figure derived from a whole transcript, kept for the transcript it was
 * computed over.
 *
 * WHY. The status bar paints on every frame, and its context, pruned and
 * cache readouts each walked every history row to answer, several times a
 * frame. The per-row work was already cached, but the walks were not, so a
 * frame's cost grew with the session: measured on a 4,000-row session with a
 * context ledger, the bar alone took about 25 ms of every frame.
 *
 * THE KEY IS THE HISTORY ARRAY, compared with `===`. A history that did not
 * change between two frames is the same PHP array (an immutable Chat hands
 * the same array to every copy of itself), and `===` answers that in one
 * pointer comparison. A history that was rebuilt is compared row by row by
 * object identity, stopping at the first difference or at a different row
 * count. Every row is an immutable {@see \SugarCraft\Code\Message}, so the
 * same rows in the same order always give the same figure, and anything that
 * changes a row (an append, a replacement in place, a rewind, a compaction,
 * a session switch) hands over a different array and the figure is computed
 * again. No revision counter has to be kept in step with every writer.
 *
 * Each slot keeps ONE entry: the newest history asked about. A figure that
 * depends on an immutable object as well as on the history (a context ledger,
 * an anchor) is kept per that object, held weakly, so the entry goes when the
 * object does.
 */
final class HistoryMemo
{
    /** @var array<string, array{0: array<array-key, mixed>, 1: mixed}> */
    private static array $shared = [];

    /** @var \WeakMap<object, array<string, array{0: array<array-key, mixed>, 1: mixed}>>|null */
    private static ?\WeakMap $owned = null;

    /** How many times a figure was computed rather than read back. */
    private static int $computed = 0;

    private function __construct()
    {
    }

    /**
     * $compute()'s answer for $history, computed only when $history is not
     * the one this slot last answered for.
     *
     * @template T
     * @param object|null $owner the immutable object the figure also depends
     *        on, or null when it depends on the history alone
     * @param array<array-key, mixed> $history
     * @param \Closure(): T $compute
     * @return T
     */
    public static function remember(?object $owner, string $slot, array $history, \Closure $compute): mixed
    {
        if ($owner === null) {
            $entry = self::$shared[$slot] ?? null;
            if ($entry !== null && $entry[0] === $history) {
                return $entry[1];
            }
            $value = $compute();
            self::$computed++;
            self::$shared[$slot] = [$history, $value];

            return $value;
        }

        self::$owned ??= new \WeakMap();
        $slots = self::$owned[$owner] ?? [];
        $entry = $slots[$slot] ?? null;
        if ($entry !== null && $entry[0] === $history) {
            return $entry[1];
        }
        $value = $compute();
        self::$computed++;
        $slots[$slot] = [$history, $value];
        self::$owned[$owner] = $slots;

        return $value;
    }

    /**
     * How many figures were computed rather than read back since the process
     * started: the work counter a test reads to show that an unchanged
     * session costs no walk over its history.
     */
    public static function computed(): int
    {
        return self::$computed;
    }

    /** Drops every kept figure, so the next read of each one computes it. */
    public static function forget(): void
    {
        self::$shared = [];
        self::$owned = null;
    }
}
