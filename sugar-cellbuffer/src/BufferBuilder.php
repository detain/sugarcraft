<?php

declare(strict_types=1);

namespace SugarCraft\CellBuffer;

use SugarCraft\CellBuffer\Support\WidePairPlacement;
use SugarCraft\Core\Util\Width;

/**
 * Mutable scratch pad for BULK cell painting (CB-34).
 *
 * Buffer's fluent API is O(grid) per write — building a populated frame
 * through 5k chained withCellAt() calls is the O(n²) churn the finding
 * measured. The builder writes into one flat grid in place and freezes it
 * into the immutable VO with a single fromGrid() wrap. Every placement
 * rides the SAME WidePairPlacement law as Buffer's mutation paths —
 * degrade, partner sweep, stranded-lead clear — so builder output is
 * byte-identical to the withCellAt chain, not a second opinion on the
 * pair rules.
 *
 * Not a value object: setCellAt()/fillRect() mutate $this and return it
 * for chaining; the immutable snapshot arrives only at toBuffer(), which
 * can be called repeatedly (each call wraps the CURRENT grid — the
 * builder stays live for further painting).
 *
 * Get one via {@see Buffer::builder()}.
 */
final class BufferBuilder
{
    use WidePairPlacement;

    /** @var non-empty-array<int, Cell> */
    private array $grid;

    /**
     * A seed grid is validated BEFORE the canvas is allocated, so a
     * mismatched or hostile seed fails with InvalidArgumentException instead
     * of first building a blank grid of the requested size next to it.
     *
     * @param ?list<Cell> $seed flat grid of exactly width*height cells, index = $row*$width + $col; null paints a blank canvas
     *
     * @throws \InvalidArgumentException on non-positive dimensions, a product
     *         above {@see Buffer::MAX_GRID_CELLS}, a seed of the wrong size,
     *         a keyed array, or a seed entry that is not a Cell
     *         (the floor fromGrid() enforces at the wrap, so a giant build
     *         never discovers its canvas was void)
     */
    public function __construct(
        private readonly int $width,
        private readonly int $height,
        ?array $seed = null,
    ) {
        if ($width <= 0 || $height <= 0) {
            throw new \InvalidArgumentException(
                "BufferBuilder dimensions must be positive (got {$width}x{$height})"
            );
        }
        if ($seed === null) {
            self::assertWithinGridCap($width, $height);
            $this->grid = array_fill(0, $width * $height, Cell::blank());

            return;
        }

        $expected = $width * $height;
        if (count($seed) !== $expected) {
            throw new \InvalidArgumentException(
                "BufferBuilder grid must contain exactly {$expected} cells ({$width}x{$height}), got " . count($seed)
            );
        }
        self::assertWithinGridCap($width, $height);
        if (!array_is_list($seed)) {
            throw new \InvalidArgumentException(
                'BufferBuilder grid must be a list (row-major keys 0..width*height-1)'
            );
        }
        foreach ($seed as $idx => $cell) {
            if (!$cell instanceof Cell) {
                throw new \InvalidArgumentException(
                    'BufferBuilder grid entry ' . $idx . ' must be a Cell, got ' . get_debug_type($cell)
                );
            }
        }
        $this->grid = $seed;
    }

    /**
     * MM15 / sugar-cellbuffer-023: dimensions must not mint an unbounded
     * canvas. The refusal lands before every allocation of ours — the
     * blank fill on the seedless branch, the list/type walk on the seeded
     * one — while a mismatched seed keeps its own named size refusal
     * (the Codex P2 regression this door pins). Buffer::builder(),
     * toBuilder() and Buffer::fromStyledText() all route through here.
     */
    private static function assertWithinGridCap(int $width, int $height): void
    {
        if ($width * $height > Buffer::MAX_GRID_CELLS) {
            throw new \InvalidArgumentException(sprintf(
                'BufferBuilder::__construct() grid of %dx%d exceeds the %d-cell MAX_GRID_CELLS safety cap.',
                $width,
                $height,
                Buffer::MAX_GRID_CELLS,
            ));
        }
    }

    /**
     * Seed a builder with an existing flat grid, so a frame that already
     * exists can be repainted in place. {@see Buffer::toBuilder()} is the
     * in-tree caller; validation lives in the constructor.
     *
     * @param list<Cell> $grid flat grid of exactly width*height cells, index = $row*$width + $col
     *
     * @throws \InvalidArgumentException see the constructor
     */
    public static function fromGrid(int $width, int $height, array $grid): self
    {
        return new self($width, $height, $grid);
    }

    /**
     * Paint one cell with the full pair law applied in place. Bounds are
     * fatal (Out Of Range) exactly as withCellAt(), not silently clipped —
     * a bulk loop hitting the edge is a caller bug the builder refuses to
     * hide.
     *
     * @throws \OutOfRangeException when coordinates are outside the grid
     */
    public function setCellAt(int $col, int $row, Cell $cell): self
    {
        $this->assertInBounds($col, $row);
        $this->placeWithPair($this->grid, $col, $row, $cell);

        return $this;
    }

    /**
     * Paint $text at ($col, $row) as one run — the place-at-coordinates
     * primitive the fleet's hand-rolled string walkers each kept forking
     * (HH06). Every cell rides the SAME {@see WidePairPlacement} law as
     * {@see setCellAt()}, so a migrated consumer loses its private copy of
     * the degrade rules instead of adding a second opinion on them.
     *
     * The run walks GRAPHEME CLUSTERS through the package's one splitter
     * ({@see Buffer::clusters()}), the same tokenizer
     * {@see Buffer::fromStyledText()} lays a stream with:
     *
     *  - a cluster is placed at the display width the canonical sugar-core
     *    table gives it, so a width-2 glyph lands as lead + continuation and
     *    a straddle at the last column DEGRADES to a blank (the pair law,
     *    never a half-open span painted past the frame);
     *  - a cluster measuring zero columns (a bare combining mark) is dropped
     *    and consumes nothing — the total rune-vs-width contract cannot
     *    carry it, and advancing past it shifts the rest of the run right,
     *    which is the drift every consumer fork patched separately;
     *  - a stray C0/DEL byte is skipped exactly as {@see fromStyledText()}
     *    skips it (escape sequences belong to the parser, never a cell).
     *    The C1 band and every stricter hygiene question stay the caller's
     *    ingress duty — {@see Cell::swept()} is that door;
     *  - the run CLIPS at the last column and never wraps to the next row.
     *
     * $style and $link ride every cell the run paints (null keeps the
     * buffer default), which is what makes this the migration target for
     * label placement in sugar-charts and sugar-datepicker.
     *
     * @throws \OutOfRangeException when ($col, $row) is outside the grid —
     *         the same caller-bug refusal as {@see setCellAt()}
     */
    public function writeString(int $col, int $row, string $text, ?Style $style = null, ?Hyperlink $link = null): self
    {
        $this->assertInBounds($col, $row);

        foreach (Buffer::clusters($text) as $cluster) {
            if ($col >= $this->width) {
                break; // the run clips at the frame edge; it never wraps
            }
            if ($cluster[0] < "\x20" || $cluster[0] === "\x7f") {
                continue; // stray control byte — skipped, never a cell
            }
            $clusterWidth = Width::of($cluster);
            if ($clusterWidth === 0) {
                continue; // a zero-measuring cluster consumes no column
            }
            $this->placeWithPair($this->grid, $col, $row, Cell::new($cluster, $style, $link, $clusterWidth));
            $col += $clusterWidth;
        }

        return $this;
    }

    /**
     * Sweep a region with one cell, clipped to the builder extent (the
     * same intersect-then-sweep shape as Buffer::fill(), which likewise
     * never throws for out-of-frame regions).
     */
    public function fillRect(Region $region, Cell $cell): self
    {
        $clip = $region->intersect($this->region());

        if ($clip !== null) {
            $colEnd = $clip->right();
            $rowEnd = $clip->bottom();
            for ($row = $clip->origin()->row(); $row <= $rowEnd; $row++) {
                for ($col = $clip->origin()->col(); $col <= $colEnd; $col++) {
                    $this->placeWithPair($this->grid, $col, $row, $cell);
                }
            }
        }

        return $this;
    }

    /**
     * Read one cell back from the live grid, bounds-checked exactly as
     * {@see Buffer::cellAt()}. A scratch pad without a read door forces a
     * caller that must inspect what it has painted (sugar-charts' decoration
     * merge, HH06) to keep a parallel array and re-derive the placement law
     * — the fork this class exists to close.
     *
     * @throws \OutOfRangeException when coordinates are outside the grid
     */
    public function cellAt(int $col, int $row): Cell
    {
        $this->assertInBounds($col, $row);

        return $this->grid[$row * $this->width + $col];
    }

    /**
     * The CURRENT grid as a flat row-major list, index = $row * $width +
     * $col — the door for a caller whose own API is a grid (sugar-charts'
     * {@see \SugarCraft\Charts\Buffer\BufferHelper::placeString()}) rather
     * than a Buffer. PHP copies the array out, so later painting never
     * changes a grid already handed out, and {@see toBuffer()} stays the way
     * to freeze the scratch into the value object.
     *
     * @return list<Cell>
     */
    public function cells(): array
    {
        return $this->grid;
    }

    /** Width in cells. */
    public function width(): int
    {
        return $this->width;
    }

    /** Height in cells. */
    public function height(): int
    {
        return $this->height;
    }

    /** Bounding region of the entire canvas. */
    public function region(): Region
    {
        return new Region(Position::new(0, 0), $this->width, $this->height);
    }

    /**
     * Freeze the CURRENT grid into an immutable Buffer via the validated
     * fromGrid wrap. Repeat calls after further painting each snapshot the
     * grid as it stands.
     */
    public function toBuffer(): Buffer
    {
        return Buffer::fromGrid($this->width, $this->height, $this->grid);
    }
}
