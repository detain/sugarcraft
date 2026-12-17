<?php

declare(strict_types=1);

namespace SugarCraft\Gallery;

use InvalidArgumentException;

/**
 * The typed form of the library's inclusive [start, end] index window.
 *
 * Every seam that talks about "what is on screen" — {@see PosterGrid::visibleRange()},
 * {@see PosterGrid::withoutItemsOutside()}, {@see PosterGrid::needsFetch()} —
 * has passed that range as a raw [int, int] pair, re-gated at each ingress by
 * the shared pair law (sugar-gallery-004). SparseWindow lifts the pair into a
 * value object so a host can hand a window around, widen it for overscan, and
 * test its bounds without destructuring arrays or re-deriving endpoints by
 * hand — the fetch-side arithmetic {@see PagedPosterGrid} needs.
 *
 * Admission coercion happens ONCE, in {@see new()}: a negative start clamps
 * to 0 (the sparse items map has no negative indices), and an end below the
 * start is KEPT as the grid's own empty-window shape [start, start-1] rather
 * than rejected or swapped — visibleRange() already answers a zero-total grid
 * with [0, -1], so a window that round-trips through {@see toPair()} keeps
 * the typed and raw seams saying exactly the same thing.
 *
 * Immutable (sugar-gallery-006 vocabulary, P3-13b): a verb that changes the
 * bounds returns a new instance; the receiver is never touched.
 */
final readonly class SparseWindow
{
    private function __construct(
        private int $start,
        private int $end,
    ) {
    }

    /**
     * The inclusive window [start, end]; end below start is the empty window.
     * start clamps ≥ 0, and an inverted pair collapses to [start, start-1].
     */
    public static function new(int $start, int $end): self
    {
        $start = max(0, $start);

        return new self($start, max($end, $start - 1));
    }

    /** The empty window at $start — the [0, -1] shape visibleRange() answers. */
    public static function empty(int $start = 0): self
    {
        $start = max(0, $start);

        return new self($start, $start - 1);
    }

    /**
     * Parse a raw inclusive pair — the legacy seam shape — into a window.
     *
     * The shared pair law (sugar-gallery-004): exactly [int $start, int $end].
     * An associative ['start' => …, 'end' => …] is refused LOUDLY, the same
     * way withoutItemsOutside() and needsFetch() refuse it; null passes
     * through as null so "nothing fetched yet" call sites keep one branch.
     *
     * @param array<array-key, mixed>|null $pair
     */
    public static function fromPair(?array $pair, string $entryMethod = 'SparseWindow::fromPair'): ?self
    {
        if ($pair === null) {
            return null;
        }
        if (count($pair) !== 2 || !array_key_exists(0, $pair) || !array_key_exists(1, $pair)
            || !is_int($pair[0]) || !is_int($pair[1])) {
            throw new InvalidArgumentException(
                sprintf('%s expects an inclusive [int $start, int $end] pair', $entryMethod),
            );
        }

        return self::new($pair[0], $pair[1]);
    }

    /** First index inside the window (never negative). */
    public function start(): int
    {
        return $this->start;
    }

    /** Last index inside the window; below start() on an empty window. */
    public function end(): int
    {
        return $this->end;
    }

    /** Whether the window carries no indices (the [start, start-1] shape). */
    public function isEmpty(): bool
    {
        return $this->end < $this->start;
    }

    /** How many indices the window covers (0 when empty). */
    public function count(): int
    {
        return max(0, $this->end - $this->start + 1);
    }

    /** Whether $index lies inside the inclusive bounds. */
    public function contains(int $index): bool
    {
        return $index >= $this->start && $index <= $this->end;
    }

    /** Whether two windows share at least one index (empty never overlaps). */
    public function overlaps(self $other): bool
    {
        return !$this->isEmpty() && !$other->isEmpty()
            && $this->start <= $other->end && $other->start <= $this->end;
    }

    /**
     * Grow the window by $margin indices on each side (overscan), clamping
     * the new start at 0; a negative margin shrinks symmetrically. An empty
     * window widens to nothing and returns the widened window unchanged —
     * re-deriving bounds around a gap would invent a range the grid never
     * showed.
     *
     * The window to widen is the receiver by default (sugar-gallery-022):
     * pass $window as a VO or as the legacy raw [int $start, int $end] pair —
     * coerced through {@see fromPair()}, so the pair law gates it the same
     * way — and both spellings answer identically, letting a host that holds
     * a raw `visibleRange()` pair widen it without hand-wrapping first.
     *
     * @param self|array<array-key, mixed>|null $window
     */
    public function widen(int $margin, self|array|null $window = null): self
    {
        $target = match (true) {
            $window === null => $this,
            $window instanceof self => $window,
            default => self::fromPair($window, 'SparseWindow::widen') ?? SparseWindow::empty(),
        };

        if ($target->isEmpty()) {
            return $target;
        }

        // sugar-gallery-007: saturate BOTH edges before the arithmetic,
        // mirroring forward()/visibleRange()'s clamp-before-add law. A
        // near-ceiling window widened past PHP_INT_MAX overflowed int into
        // float, and the int-typed door in new() TypeErrored instead of
        // answering a clamped window; the negative-margin growth of the
        // start edge carries the same overflow at the ceiling.
        $start = $target->start;
        $end = $target->end;

        if ($margin >= 0) {
            $end = $end > PHP_INT_MAX - $margin ? PHP_INT_MAX : $end + $margin;
            $start = $start < $margin ? 0 : $start - $margin;
        } else {
            $start = $start > PHP_INT_MAX + $margin ? PHP_INT_MAX : $start - $margin;
            $end = $end + $margin;
        }

        return self::new($start, $end);
    }

    /** The legacy raw-pair spelling, for the grid's array seams. */
    public function toPair(): array
    {
        return [$this->start, $this->end];
    }
}
