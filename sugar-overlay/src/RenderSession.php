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
     * Flag set to true by rememberFull() (which clears previousFrame) so that
     * the NEXT shouldEmitFull call returns true even when dimensions match —
     * the diff buffer was just invalidated and the next composite must emit full.
     * Cleared by the next shouldEmitFull call so it only affects one call.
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
     * Returns true when there is no prior output or the dimensions differ,
     * meaning the next composite must emit a full frame.
     */
    public function shouldEmitFull(int $width, int $height): bool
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
     * Remember a full-frame output string and clear the diff buffer
     * (used when emitting a full frame or after a resize).
     */
    public function rememberFull(string $output, int $width, int $height): void
    {
        // Only set justClearedFrame if dimensions MATCH and diff was called since
        // last rememberFull. When dimensions changed, shouldEmitFull returns true
        // due to dimension check (no need for justClearedFrame). When dimensions
        // match, justClearedFrame forces full emission to clear diff state.
        // Compared BEFORE the new dimensions overwrite the remembered ones —
        // afterwards the comparison is trivially true.
        //
        // Veil::composite() never arms this: it reaches rememberFull() only
        // after shouldEmitFull() said true, and each of those paths has already
        // cleared diffWasCalled. The grant is for direct session drivers that
        // interleave diff() with their own full-frame emission.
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
     * Build diff delta between the given full output and the remembered previous output.
     *
     * SO-28 (sugar-overlay-006): when $rowFactory is given, rows whose bytes are
     * unchanged between the remembered frame and $output reuse the previous
     * Buffer's cells instead of re-tokenizing them — the row tokenizer is pure
     * in the row string and Cell is immutable, so the previous row's cells ARE
     * the current frame's cells. That skips the per-cluster substr/Width::of
     * walk for every unchanged row, and Buffer::diff skips the per-cell
     * compare for those rows too (shared instances give matching row
     * digests). A frame whose painted rows are ALL unchanged reuses the
     * previous Buffer wholesale; a byte-identical whole frame never calls
     * either factory.
     *
     * @param string        $output        Current full-frame output string
     * @param int           $width         Frame width in cells
     * @param int           $height        Frame height in rows
     * @param callable      $bufferFactory Factory to build a Buffer from (output, width, height)
     * @param callable|null $rowFactory    Optional row tokenizer (line, width) returning
     *                                     exactly $width Cells; passing it attests that
     *                                     $bufferFactory lays rows out with the same pure
     *                                     per-row walk, which is what makes row reuse safe
     * @return string Encoded diff bytes; a no-change diff encodes to the empty string,
     *                the sugar-cellbuffer DiffEncoder MM03 contract (an empty op list
     *                emits zero bytes; the home anchor rides NON-EMPTY streams only),
     *                same as the cold prime below
     */
    public function diff(string $output, int $width, int $height, callable $bufferFactory, ?callable $rowFactory = null): string
    {
        $this->diffWasCalled = true;

        // First diff call with no prior output: remember the frame and return
        // an empty diff — but leave previousFrame null so the NEXT call's
        // `??=` rebuilds THIS frame from previousOutput. Priming a blank
        // buffer here was the ghost-paint bug (sugar-overlay-001): a non-null
        // blank beat the `??=` and frame 1 could never be reconstructed, so
        // cells frame 1 painted and frame 2 left blank diffed blank->blank
        // and were never erased.
        //
        // TRUTH OF THE PRIME: the caller gets '' back, which paints nothing —
        // the frame is REMEMBERED (so later diffs measure against it) but not
        // emitted. Veil::composite() never hits this arm (its shouldEmitFull()
        // gate routes a cold session through the full path first); it exists
        // for direct session drivers, which must then print their own initial
        // full frame from lastFullFrame() or the screen desyncs silently.
        if ($this->previousOutput === null) {
            $this->previousOutput = $output;
            $this->prevWidth = $width;
            $this->prevHeight = $height;

            return '';
        }

        $prev = $this->previousFrame ??= $bufferFactory($this->previousOutput, $width, $height);

        // Row reuse is only sound against a previous Buffer built at these
        // exact dimensions. A direct driver that changed dimensions without
        // the shouldEmitFull() gate must fall through to the whole-frame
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

        return $this->encoder->encode($ops);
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
        // Clear the transient flags too: a session reset must not leave a
        // one-shot justClearedFrame grant or a stale diffWasCalled armed for
        // the next frame (both are masked today by previousOutput !== null
        // conjuncts, but that coupling is latent — reset means reset).
        $this->justClearedFrame = false;
        $this->diffWasCalled = false;
    }
}
