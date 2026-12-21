<?php

declare(strict_types=1);

namespace SugarCraft\Overlay;

use SugarCraft\CellBuffer\Buffer;
use SugarCraft\CellBuffer\Cell;
use SugarCraft\CellBuffer\Diff\DiffEncoder;

/**
 * Mutable render-session state for diff-based frame emission.
 *
 * Holds the frame-cache fields that Veil::composite() mutates on
 * subsequent same-dimension calls. This object is intentionally mutable —
 * it is the mutable companion to the immutable Veil, allowing Veil itself
 * to remain truly readonly while still preserving diff state across frames.
 *
 * A Veil carries its own session; programs normally interact through
 * Veil's methods rather than handling this object directly. It is
 * public API, documented in the README's "Buffer Diffing and
 * RenderSession" section.
 */
final class RenderSession
{
    /** @var Buffer|null Lazily-built previous frame buffer for diff-based emission */
    private ?Buffer $previousFrame = null;

    /** @var string|null Previous full composite output (string), kept so the diff buffer can be built lazily on frame 2 */
    private ?string $previousOutput = null;

    /** @var int|null Previous output width for resize detection */
    private ?int $prevWidth = null;

    /** @var int|null Previous output height for resize detection */
    private ?int $prevHeight = null;

    /**
     * The painted rect of the most recent composite()/place() through this
     * session (sugar-overlay-004), or null when that composite painted no
     * cells on the canvas. The placement-introspection door: a host reads
     * WHERE the overlay landed without re-deriving the anchor arithmetic.
     * 0-based paint cells, the same space as Veil::coveredCells().
     *
     * @var null|array{x: int, y: int, w: int, h: int}
     */
    private ?array $lastCompositeRect = null;

    /**
     * Flag set to true by rememberFull() (which clears previousFrame) so that
     * the next full-frame decision answers true even when dimensions match —
     * the diff buffer was just invalidated and the next composite must emit
     * full. Consumed exactly once: by beginFullFrame() (or the deprecated
     * shouldEmitFull() alias), or by diff() answering the Full case.
     */
    private bool $justClearedFrame = false;

    /** @var bool Tracks whether diff() was called since last rememberFull() */
    private bool $diffWasCalled = false;

    /**
     * One encoder per session instead of one per frame. encode() resets all
     * cursor/style/link state at entry (sugar-cellbuffer DiffEncoder), so a
     * reused instance emits byte-identical output while skipping a fresh
     * allocation on every diff.
     */
    private DiffEncoder $encoder;

    public function __construct()
    {
        $this->encoder = new DiffEncoder();
    }

    /**
     * Pure probe: would the full-frame gate answer true right now?
     *
     * True when there is no prior output or the dimensions differ (or a
     * rememberFull() grant is armed) — meaning the next composite must emit
     * a full frame. Calling this mutates nothing: probing twice always
     * returns the same answer, and a debug/log probe can never burn the
     * one-shot grant the way the old consuming predicate did
     * (sugar-overlay-018). To take the answer (and consume the grant) call
     * {@see self::beginFullFrame()} once per frame.
     */
    public function isFullPending(int $width, int $height): bool
    {
        if ($this->previousOutput === null) {
            return true;
        }

        return $this->justClearedFrame
            || $this->prevWidth !== $width
            || $this->prevHeight !== $height;
    }

    /**
     * Consuming gate: answers the same question as
     * {@see self::isFullPending()} and TAKES the answer — a true here
     * consumes the one-shot rememberFull() grant, and a dimension change
     * clears diffWasCalled because the full path is about to be taken.
     * Call it exactly once per frame, immediately before choosing the full
     * emission; for a non-mutating look use isFullPending().
     */
    public function beginFullFrame(int $width, int $height): bool
    {
        // justClearedFrame: rememberFull() cleared the diff buffer → next call must be full
        if ($this->justClearedFrame && $this->previousOutput !== null) {
            $this->justClearedFrame = false;

            return true;
        }

        // If returning true due to dimension change, clear diffWasCalled since we
        // took the full path and diff state is no longer relevant.
        if ($this->previousOutput !== null
            && ($this->prevWidth !== $width || $this->prevHeight !== $height)
        ) {
            $this->diffWasCalled = false;

            return true;
        }

        return $this->previousOutput === null
            || $this->prevWidth !== $width
            || $this->prevHeight !== $height;
    }

    /**
     * @deprecated Consuming alias of {@see self::beginFullFrame()}, kept for
     *             callers of the pre-SO-29 contract. It is the side-effecting
     *             predicate sugar-overlay-018 names: the call consumes the
     *             one-shot grant and can change the next call's answer.
     *             Query with {@see self::isFullPending()}, consume with
     *             {@see self::beginFullFrame()}.
     */
    public function shouldEmitFull(int $width, int $height): bool
    {
        \trigger_error(
            'SugarCraft\Overlay\RenderSession::shouldEmitFull() is deprecated; use isFullPending() to query and beginFullFrame() to consume the full-frame gate.',
            E_USER_DEPRECATED,
        );

        return $this->beginFullFrame($width, $height);
    }

    /**
     * Remember a full-frame output string and clear the diff buffer
     * (used when emitting a full frame or after a resize).
     */
    public function rememberFull(string $output, int $width, int $height): void
    {
        // Only set justClearedFrame if dimensions MATCH and diff was called since
        // last rememberFull. When dimensions changed, the gate answers true
        // due to dimension check (no need for justClearedFrame). When
        // dimensions match, justClearedFrame forces full emission to clear
        // diff state.
        // Compared BEFORE the new dimensions overwrite the remembered ones —
        // afterwards the comparison is trivially true.
        //
        // Veil::composite() never arms this: it reaches rememberFull() only
        // after beginFullFrame() said true, and each of those paths has
        // already cleared diffWasCalled. The grant is for direct session
        // drivers that interleave diff() with their own full-frame emission.
        $sameDimensions = ($this->prevWidth === $width && $this->prevHeight === $height);
        $this->previousOutput = $output;
        $this->prevWidth = $width;
        $this->prevHeight = $height;
        $this->previousFrame = null;
        $this->justClearedFrame = $this->diffWasCalled && $sameDimensions;
        $this->diffWasCalled = false;
    }

    /**
     * The FULL frame behind the most recent emission, or null if nothing
     * has been painted through this session yet.
     *
     * Whether the last composite() returned a full frame or a delta, this
     * is the complete frame it was derived from — the only string whose
     * zone markers a scanner can read. Deltas carry no envelopes, so
     * hit-testing must scan THIS, not the returned delta (see
     * {@see Veil::lastFullFrame()}).
     */
    public function lastFullFrame(): ?string
    {
        return $this->previousOutput;
    }

    /**
     * Record the rect the compositor is about to paint for this frame
     * (sugar-overlay-004). Veil::place() folds the painted extent from the
     * same resolvePlacement() arithmetic it paints with and hands it here,
     * so {@see self::lastCompositeRect()} answers exactly where composite()
     * drew the overlay — no re-derived splitLines/centering on the host.
     *
     * @param null|array{x: int, y: int, w: int, h: int} $rect 0-based paint
     *        cells; null when the overlay painted no cell on the canvas.
     */
    public function rememberCompositeRect(?array $rect): void
    {
        $this->lastCompositeRect = $rect;
    }

    /**
     * The painted rect of the most recent composite()/place() through this
     * session, or null when it painted nothing (or nothing has been painted
     * yet). 0-based paint cells — the same space as
     * {@see Veil::coveredCells()}; add one per axis to meet the 1-based
     * zone family (see {@see Veil::zoneRects()}'s afterMasking arm).
     *
     * @return null|array{x: int, y: int, w: int, h: int}
     */
    public function lastCompositeRect(): ?array
    {
        return $this->lastCompositeRect;
    }

    /**
     * Diff the given full output against the remembered frame and return
     * the typed emission contract (sugar-overlay-018).
     *
     * SO-28 (sugar-overlay-006): when $rowFactory is given, rows whose bytes
     * are unchanged between the remembered frame and $output reuse the
     * previous Buffer's cells instead of re-tokenizing them — the row
     * tokenizer is pure in the row string and Cell is immutable, so the
     * previous row's cells ARE the current frame's cells. That skips the
     * per-cluster substr/Width::of walk for every unchanged row, and
     * Buffer::diff skips the per-cell compare for those rows too (shared
     * instances give matching row digests). A frame whose painted rows are
     * ALL unchanged reuses the previous Buffer wholesale; a byte-identical
     * whole frame never calls either factory.
     *
     * @param string        $output        Current full-frame output string
     * @param int           $width         Frame width in cells
     * @param int           $height        Frame height in rows
     * @param callable      $bufferFactory Factory to build a Buffer from (output, width, height)
     * @param callable|null $rowFactory    Optional row tokenizer (line, width) returning
     *                                     exactly $width Cells; passing it attests that
     *                                     $bufferFactory lays rows out with the same pure
     *                                     per-row walk, which is what makes row reuse safe
     * @return DiffResult The typed emission (see {@see DiffOutcome}):
     *                    {@see DiffOutcome::ColdPrime} when the session has no
     *                    baseline — the call mutates NOTHING, the frame is
     *                    neither painted nor remembered, and the driver must
     *                    prime via rememberFull() (or take the
     *                    beginFullFrame() gate) and print its own initial
     *                    full frame; {@see DiffOutcome::Full} when a
     *                    rememberFull() grant was still armed — the bytes are
     *                    the whole frame, now remembered;
     *                    {@see DiffOutcome::Delta} otherwise — the encoded
     *                    diff bytes, where a no-change diff encodes to the
     *                    empty string per the sugar-cellbuffer DiffEncoder
     *                    MM03 contract (an empty op list emits zero bytes;
     *                    the home anchor rides NON-EMPTY streams only)
     */
    public function diff(string $output, int $width, int $height, callable $bufferFactory, ?callable $rowFactory = null): DiffResult
    {
        // COLD PRIME, MADE VISIBLE (sugar-overlay-018): a fresh session has
        // no baseline, so there is nothing to diff against. The pre-step
        // contract primed the frame silently and returned '' — a value
        // indistinguishable from a no-change delta, so a driver could paint
        // it blind and desync the screen. ColdPrime mutates nothing (not
        // even diffWasCalled): the session stays fresh, the answer is
        // idempotent, and priming is the driver's explicit act —
        // rememberFull() or the beginFullFrame() gate. The ghost-paint
        // guard of sugar-overlay-001 survives as a consequence: no diff is
        // ever computed against a blank the caller never painted.
        if ($this->previousOutput === null) {
            return DiffResult::coldPrime();
        }

        $this->diffWasCalled = true;

        // The rememberFull() grant says the next composite must emit full.
        // A driver that skipped beginFullFrame() and came straight here
        // still gets that law — the whole frame, remembered, under the Full
        // case. This also closes the post-rememberFull dimension change:
        // previousFrame is null there, so the lazy rebuild below would
        // otherwise reinterpret the old bytes at the new dimensions and
        // diff against a frame that was never painted at this shape.
        if ($this->justClearedFrame) {
            $this->justClearedFrame = false;
            $this->previousOutput = $output;
            $this->prevWidth = $width;
            $this->prevHeight = $height;
            $this->previousFrame = null;
            $this->diffWasCalled = false;

            return DiffResult::full($output);
        }

        $prev = $this->previousFrame ??= $bufferFactory($this->previousOutput, $width, $height);

        // Row reuse is only sound against a previous Buffer built at these
        // exact dimensions. A direct driver that changed dimensions without
        // the beginFullFrame() gate must fall through to the whole-frame
        // build and take the SAME InvalidArgumentException from Buffer::diff
        // it took before this seam existed — the fast paths must not swallow
        // that contract.
        if ($prev->width() !== $width || $prev->height() !== $height) {
            $current = $bufferFactory($output, $width, $height);
        } elseif ($output === $this->previousOutput) {
            // Whole frame byte-identical: the deterministic factory output
            // for these bytes IS $prev, so the diff is empty without
            // touching either factory.
            $current = $prev;
        } elseif ($rowFactory !== null) {
            $current = $this->reuseRows($output, $width, $height, $prev, $rowFactory);
        } else {
            $current = $bufferFactory($output, $width, $height);
        }

        $ops = $current->diff($prev);
        $this->previousFrame = $current;
        $this->previousOutput = $output;

        return DiffResult::delta($this->encoder->encode($ops));
    }

    /**
     * Assemble the current frame's Buffer reusing the previous Buffer's cells
     * for rows whose bytes did not change.
     *
     * Row indexing mirrors the whole-frame tokenizer: a raw explode("\n")
     * against $height, so a missing tail line reads as '' exactly as it does
     * there. When every PAINTED row is unchanged (the strings differ only in
     * rows past the frame's height), the frame is the previous frame and the
     * whole Buffer is reused.
     */
    private function reuseRows(string $output, int $width, int $height, Buffer $prev, callable $rowFactory): Buffer
    {
        $curLines  = \explode("\n", $output);
        $prevLines = \explode("\n", (string) $this->previousOutput);

        /** @var list<Cell> $grid */
        $grid    = [];
        $changed = false;

        for ($row = 0; $row < $height; $row++) {
            $line = $curLines[$row] ?? '';
            if ($line === ($prevLines[$row] ?? '')) {
                for ($col = 0; $col < $width; $col++) {
                    $grid[] = $prev->cellAt($col, $row);
                }
                continue;
            }

            $changed = true;
            foreach ($rowFactory($line, $width) as $cell) {
                $grid[] = $cell;
            }
        }

        return $changed ? Buffer::fromGrid($width, $height, $grid) : $prev;
    }

    /**
     * Reset all session state, forcing the next composite to emit a full frame.
     */
    public function reset(): void
    {
        $this->previousFrame = null;
        $this->previousOutput = null;
        $this->prevWidth = null;
        $this->prevHeight = null;
        $this->lastCompositeRect = null;
        // Clear the transient flags too: a session reset must not leave a
        // one-shot justClearedFrame grant or a stale diffWasCalled armed for
        // the next frame (both are masked today by previousOutput !== null
        // conjuncts, but that coupling is latent — reset means reset).
        $this->justClearedFrame = false;
        $this->diffWasCalled = false;
    }
}
