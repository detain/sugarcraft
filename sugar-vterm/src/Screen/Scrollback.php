<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Screen;

use SugarCraft\Vterm\Cell;

/**
 * Ring buffer that stores rows scrolled off the top of the screen.
 *
 * Each slot holds a complete row: `array<int, Cell>` — matching the
 * representation used internally by Buffer's grid.
 *
 * Capacity is fixed at construction; slot storage is NOT. The ring grows
 * lazily as rows are pushed, so the cost of a ring scales with what it has
 * actually held, never with the configured cap. Once full, new pushes
 * overwrite the oldest entry. Iteration yields rows from oldest to newest.
 */
final class Scrollback
{
    /**
     * Slot storage is sparse: keys exist only for slots written since
     * construction (or the last `clear()`), so the array's cost tracks
     * occupancy, never the configured cap. Reads inside the count bounds
     * always hit populated keys; the `?? null` fallbacks keep a missed
     * invariant loud-safe instead of warning-shaped.
     *
     * @var array<int, array<int, Cell>>
     */
    private array $rows = [];

    /** Next write position (0-indexed into $rows). */
    private int $head = 0;

    /** Oldest valid entry position (0-indexed into $rows). */
    private int $tail = 0;

    /** Number of valid entries currently in the buffer. */
    private int $count = 0;

    /**
     * @param int $maxSize ring capacity; MUST be >= 1.
     *
     * @throws \InvalidArgumentException when $maxSize < 1.
     *
     * The invariant lives here because every ring index is computed
     * `% $this->maxSize` (push/all/at) — a zero capacity is a latent
     * DivisionByZeroError on first push, a negative one silently corrupts
     * the modulo walk (PHP's % keeps the sign of the dividend) so rows
     * would never be read back. Throw rather than clamp: this is a
     * programmer error with no coherent fallback, and the sibling entry
     * point `Terminal::withScrollbackSize()` (src/Terminal/Terminal.php) already
     * rejects the same input with InvalidArgumentException — clamping
     * here would make the two paths contradict each other. No upstream
     * Go counterpart: port-side guard.
     */
    public function __construct(
        private readonly int $maxSize = 1000,
    ) {
        if ($maxSize < 1) {
            throw new \InvalidArgumentException('maxSize must be >= 1');
        }
    }

    /**
     * Append a row to the buffer.
     *
     * If the buffer is not yet full, rows are appended in insertion order.
     * If full, the oldest row is silently overwritten.
     *
     * @param array<int, Cell> $row
     */
    public function push(array $row): void
    {
        if ($this->count < $this->maxSize) {
            $this->rows[$this->head] = $row;
            $this->head = ($this->head + 1) % $this->maxSize;
            $this->count++;
        } else {
            // Full: overwrite at head, then advance both head and tail
            $this->rows[$this->head] = $row;
            $this->head = ($this->head + 1) % $this->maxSize;
            $this->tail = ($this->tail + 1) % $this->maxSize;
        }
    }

    /**
     * Iterate the ring from oldest to newest, one row at a time.
     *
     * The scan is lazy: a consumer that reads ten lines pays ten slot
     * reads, not a whole-ring materialization per call (the previous
     * array return copied every row on every snapshot).  The returned
     * Generator is one-shot and unrewindable once started — for a
     * reusable array use `iterator_to_array()`, and for indexing use
     * O(1) `at()`.  The loop bound re-reads the live `count`, so rows
     * pushed *during* iteration are yielded too; frozen-snapshot
     * semantics belong to Screen's cloned ring, never to this method.
     *
     * @return \Generator<int, array<int, Cell>>
     */
    public function all(): \Generator
    {
        // When full, entries run from tail around to head-1.
        // When not full, entries run from 0 to head-1.
        $start = $this->count < $this->maxSize ? 0 : $this->tail;

        for ($i = 0; $i < $this->count; $i++) {
            $row = $this->rows[($start + $i) % $this->maxSize] ?? null;
            // The count bounds only populated (array) slots; the `?? null`
            // and the check together keep a sparse-slot invariant miss
            // loud-safe — push() only ever stores arrays, so this can
            // never fire.
            if ($row !== null) {
                yield $row;
            }
        }
    }

    /**
     * Return the row at the given offset from the oldest entry (0 = oldest).
     *
     * @return array<int, Cell>|null
     */
    public function at(int $offset): ?array
    {
        if ($offset < 0 || $offset >= $this->count) {
            return null;
        }

        // When not full, entries start at 0. When full, entries start at tail.
        $start = $this->count < $this->maxSize ? 0 : $this->tail;
        $idx = ($start + $offset) % $this->maxSize;

        return $this->rows[$idx] ?? null;
    }

    public function count(): int
    {
        return $this->count;
    }

    /**
     * Drop every stored row (ED 3 — "clear scrollback", xterm ctlseqs
     * CSI 3 J). The ring keeps its capacity; head/tail/count rewind to a
     * pristine state so subsequent pushes append from the start again.
     *
     * Slot storage is sparse, so discarding it is proportional to what is
     * actually held (the occupied span) — never to the configured cap.
     * A fresh bounded `[]` also drops any wrap-around tail rows in O(1)
     * without walking the ring.
     */
    public function clear(): void
    {
        $this->rows = [];
        $this->head = 0;
        $this->tail = 0;
        $this->count = 0;
    }

    public function maxSize(): int
    {
        return $this->maxSize;
    }
}
