<?php

declare(strict_types=1);

namespace SugarCraft\NavStack;

/**
 * The painted-frame ledger of a {@see Breadcrumb} (P2-5 typed frames).
 *
 * Before this step the per-render geometry lived as loose fields on the
 * breadcrumb — a bare `list<int>`, a bool, two ints and a nullable, each
 * written from a different method. A Frame collects exactly those facts
 * about ONE rendered frame into a single immutable value object: which
 * stack indices the render made visible, whether the output has been
 * scanned since, the cell cost of the left-elision marker (NS-21), the
 * row a scan recorded, and the focus the render reflected (NS-16).
 *
 * Transitions (`paint()`, `recordScan()`, `invalidateScan()`,
 * `reflectFocus()`) each return a NEW Frame; the receiver is never
 * touched. {@see Breadcrumb} swaps its own reference, which is what lets
 * the legacy in-place `set*` flow keep byte-identical observable behavior
 * while the stored state becomes typed.
 *
 * The render stamp (NS-08) deliberately does NOT live here: stack object
 * identity and generation counter are not per-frame geometry, and moving
 * them would widen this step's contract surface for zero gain.
 *
 * Mirrors nothing upstream — bubbleo has no frame ledger; this is the
 * SugarCraft internal-typing shape for "what did the last render show".
 */
final class Frame
{
    /**
     * @param list<int> $visibleIndices
     */
    private function __construct(
        public readonly array $visibleIndices,
        public readonly bool $scanned,
        public readonly int $elidedPrefixCells,
        public readonly int $scanRowOffset,
        public readonly ?int $focusedVisible,
    ) {}

    /**
     * @param list<int> $visibleIndices
     *
     * @throws \InvalidArgumentException On a negative elision width or row offset
     */
    public static function new(
        array $visibleIndices = [],
        bool $scanned = false,
        int $elidedPrefixCells = 0,
        int $scanRowOffset = 0,
        ?int $focusedVisible = null,
    ): self {
        if ($elidedPrefixCells < 0) {
            throw new \InvalidArgumentException('Frame elidedPrefixCells must be >= 0');
        }
        if ($scanRowOffset < 0) {
            throw new \InvalidArgumentException('Frame scanRowOffset must be >= 0');
        }

        return new self(
            \array_values($visibleIndices),
            $scanned,
            $elidedPrefixCells,
            $scanRowOffset,
            $focusedVisible,
        );
    }

    /** The blank frame: nothing painted, nothing scanned, no focus. */
    public static function empty(): self
    {
        return new self([], false, 0, 0, null);
    }

    /** Stack indices the frame made visible. */
    public function visibleIndices(): array
    {
        return $this->visibleIndices;
    }

    /** True between a scan() of this frame's output and its next paint. */
    public function isScanned(): bool
    {
        return $this->scanned;
    }

    /** Width in cells of the left-elision marker (NS-21); 0 when no marker. */
    public function elidedPrefixCells(): int
    {
        return $this->elidedPrefixCells;
    }

    /** Row offset the last scan() recorded (0-based; the row is 1-based). */
    public function scanRowOffset(): int
    {
        return $this->scanRowOffset;
    }

    /** The focus this frame reflected (NS-16); null when intent fell off-view. */
    public function focusedVisibleIndex(): ?int
    {
        return $this->focusedVisible;
    }

    /**
     * The freshly painted successor of this frame: survivors and marker
     * cost recorded, scan state dropped (a new paint invalidates the old
     * geometry — the NS-20 rule table), row offset and focus carried
     * forward until the render reflects a new focus.
     *
     * @param list<int> $visibleIndices
     */
    public function paint(array $visibleIndices, int $elidedPrefixCells): self
    {
        return $this->mutate(
            visibleIndices: \array_values($visibleIndices),
            scanned: false,
            elidedPrefixCells: $elidedPrefixCells,
            scanRowOffset: $this->scanRowOffset,
            focusedVisible: $this->focusedVisible,
        );
    }

    /** The successor with scan geometry recorded for row offset $rowOffset. */
    public function recordScan(int $rowOffset): self
    {
        if ($rowOffset < 0) {
            throw new \InvalidArgumentException('Frame scanRowOffset must be >= 0');
        }

        return $this->mutate(
            visibleIndices: $this->visibleIndices,
            scanned: true,
            elidedPrefixCells: $this->elidedPrefixCells,
            scanRowOffset: $rowOffset,
            focusedVisible: $this->focusedVisible,
        );
    }

    /** The successor with the scanned flag dropped (a render is starting). */
    public function invalidateScan(): self
    {
        return $this->mutate(
            visibleIndices: $this->visibleIndices,
            scanned: false,
            elidedPrefixCells: $this->elidedPrefixCells,
            scanRowOffset: $this->scanRowOffset,
            focusedVisible: $this->focusedVisible,
        );
    }

    /** The successor reflecting a resolved focus (NS-16). */
    public function reflectFocus(?int $focusedVisible): self
    {
        return $this->mutate(
            visibleIndices: $this->visibleIndices,
            scanned: $this->scanned,
            elidedPrefixCells: $this->elidedPrefixCells,
            scanRowOffset: $this->scanRowOffset,
            focusedVisible: $focusedVisible,
        );
    }

    /**
     * The single construction point for every derived frame (house
     * immutable-setter pattern; a frame already validated at `new()`
     * needs no re-validation — transitions only ever carry values this
     * class produced or its callers rendered).
     *
     * @param list<int> $visibleIndices
     */
    private function mutate(
        array $visibleIndices,
        bool $scanned,
        int $elidedPrefixCells,
        int $scanRowOffset,
        ?int $focusedVisible,
    ): self {
        return new self($visibleIndices, $scanned, $elidedPrefixCells, $scanRowOffset, $focusedVisible);
    }
}
