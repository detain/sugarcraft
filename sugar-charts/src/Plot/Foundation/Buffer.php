<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Plot\Foundation;

use SugarCraft\Charts\Buffer\BufferHelper;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;

/**
 * Sugar-dash immutable ANSI renderer Buffer (Sizer/Drawable pattern).
 * Intentionally distinct from \SugarCraft\Vterm\Buffer\Buffer, which is
 * a mutable VT-output grid (resize/cell/put/each). Different role:
 * this composes layout output for inline-termui; the VT version
 * stores terminal state during emulation.
 *
 * See sugar-dashboard/CALIBER_LEARNINGS.md entry [pattern:dual-buffer-roles].
 *
 * Verb law (finding sugar-charts-003): the string door is
 * {@see self::withString()} — a wither per the house `with*` law; the
 * historical `setString()` spelling stays as a deprecated forwarder for
 * the CH-43 window (REMOVED-IN: 2.0.0). `setCell()`/`fill()` carry the
 * sugar-dash heritage naming and are withers too: calling any of them
 * and ignoring the return value writes nothing.
 */
final class Buffer implements Drawable, SizedItem
{
    /**
     * @var list<list<Cell|null>>
     */
    public array $grid;

    private int $width;
    private int $height;

    /**
     * @param int $width  Fixed width of the buffer
     * @param int $height Fixed height of the buffer
     */
    public function __construct(int $width, int $height)
    {
        $this->width = $width;
        $this->height = $height;
        $this->grid = array_fill(0, $height, array_fill(0, $width, null));
    }

    /**
     * Create a new buffer with the given dimensions.
     */
    public static function new(int $width, int $height): self
    {
        return new self($width, $height);
    }

    /**
     * Get the Cell at the given coordinates.
     *
     * Returns a Cell with a space rune and default style if the cell
     * was never written to (null).
     *
     * @param int $x X coordinate
     * @param int $y Y coordinate
     * @return Cell The cell at the coordinates
     * @throws \OutOfBoundsException If coordinates are out of bounds
     */
    public function cell(int $x, int $y): Cell
    {
        if ($x < 0 || $y < 0 || $x >= $this->width || $y >= $this->height) {
            throw new \OutOfBoundsException("Coordinates ($x, $y) are out of bounds");
        }

        return $this->grid[$y][$x] ?? new Cell(' ', new Style());
    }

    /**
     * Set a cell at the given coordinates (wither).
     *
     * @param int  $x   X coordinate
     * @param int  $y   Y coordinate
     * @param Cell $cell The cell to set
     * @return self A new Buffer with the cell set
     * @throws \OutOfBoundsException If coordinates are out of bounds
     */
    public function setCell(int $x, int $y, Cell $cell): self
    {
        if ($x < 0 || $y < 0 || $x >= $this->width || $y >= $this->height) {
            throw new \OutOfBoundsException("Coordinates ($x, $y) are out of bounds");
        }

        $clone = clone $this;
        $clone->grid = array_map(fn(array $row) => [...$row], $this->grid);
        $clone->grid[$y][$x] = $cell;

        return $clone;
    }

    /**
     * Fill a rectangular region with a cell (wither).
     *
     * @param Rect  $rect The rectangle to fill
     * @param Cell  $cell The cell to fill with
     * @return self A new Buffer with the region filled
     */
    public function fill(Rect $rect, Cell $cell): self
    {
        $clone = clone $this;
        $clone->grid = array_map(fn(array $row) => [...$row], $this->grid);

        for ($y = $rect->minY; $y <= $rect->maxY; $y++) {
            for ($x = $rect->minX; $x <= $rect->maxX; $x++) {
                if ($x >= 0 && $x < $this->width && $y >= 0 && $y < $this->height) {
                    $clone->grid[$y][$x] = $cell;
                }
            }
        }

        return $clone;
    }

    /**
     * Lay a string along row `$y` starting at column `$x` (wither).
     *
     * The string is split into display clusters via
     * {@see BufferHelper::clusters()} and the cursor advances by
     * {@see Width::of()} per cluster, so a wide glyph consumes its two
     * columns instead of nudging the rest of the row one cell left of
     * where the terminal paints it (finding sugar-charts-003 — the old
     * `mb_str_split` leg laid one cell per codepoint). Each consumed
     * column is parked with an empty-rune continuation marker — the
     * Donut `paintCenterLine` idiom — so the row still emits exactly one
     * slot per grid column whatever the glyph mix. A zero-width mark
     * merges into the base cell just written (the Canvas::setRunes law)
     * and a mark arriving before any base is dropped: a combining or ZWJ
     * sequence never re-emits an isolated cell. A wide glyph that would
     * straddle the right edge is dropped whole, as in the hole window.
     *
     * The wither contract is the door, not an accident: `set*` names are
     * the house law for in-place writes, and this one mints a clone and
     * leaves the receiver untouched — calling it and ignoring the return
     * value writes nothing. {@see self::setString()} is the deprecated
     * spelling of this method.
     *
     * @param int    $x     X coordinate
     * @param int    $y     Y coordinate
     * @param string $str   The string to lay
     * @param Style  $style The style to apply to each cluster
     * @return self A new Buffer with the string laid
     */
    public function withString(int $x, int $y, string $str, ?Style $style = null): self
    {
        $style ??= new Style();

        if ($x < 0 || $y < 0 || $x >= $this->width || $y >= $this->height) {
            return $this;
        }

        $clone = clone $this;
        $clone->grid = array_map(fn(array $row) => [...$row], $this->grid);

        $col = $x;
        $baseCol = null;
        foreach (BufferHelper::clusters($str) as $cluster) {
            $cells = Width::of($cluster);
            if ($cells === 0) {
                $base = $baseCol === null ? null : $clone->grid[$y][$baseCol];
                if ($base !== null) {
                    $clone->grid[$y][$baseCol] = new Cell($base->rune . $cluster, $base->style);
                }
                continue;
            }
            if ($col + $cells > $this->width) {
                break; // the run stops at the frame edge; a wide glyph never straddles it
            }
            $clone->grid[$y][$col] = new Cell($cluster, $style);
            for ($c = 1; $c < $cells; $c++) {
                $clone->grid[$y][$col + $c] = new Cell('', $style);
            }
            $baseCol = $col;
            $col += $cells;
        }

        return $clone;
    }

    /**
     * @deprecated The clone-write trap named it wrong: this door mints a
     *             new Buffer while the `set*` spelling is the house law
     *             for in-place writes. Use {@see self::withString()} —
     *             same behaviour, honest verb. REMOVED-IN: 2.0.0 (the
     *             CH-43 in-lib window: docblock-only, no runtime
     *             E_USER_DEPRECATED).
     */
    public function setString(int $x, int $y, string $str, ?Style $style = null): self
    {
        return $this->withString($x, $y, $str, $style);
    }

    /**
     * Set the rectangle this buffer should fill (from Drawable).
     *
     * @param Rect $rect The rectangle to fill
     * @return $this
     */
    public function setRect(Rect $rect): self
    {
        $clone = clone $this;
        $clone->width = $rect->dx();
        $clone->height = $rect->dy();
        return $clone;
    }

    /**
     * Get the rectangle this buffer occupies (from Drawable).
     *
     * @return Rect The rectangle
     */
    public function rect(): Rect
    {
        return new Rect(0, 0, $this->width - 1, $this->height - 1);
    }

    /**
     * Draw this buffer's content into the target buffer (from Drawable).
     *
     * Renders this buffer's content into the target buffer at this buffer's
     * Rect position (top-left corner).
     *
     * @param Buffer $buffer The target buffer to draw into
     * @throws \OutOfBoundsException If drawing would exceed target bounds
     */
    public function draw(Buffer $buffer): void
    {
        $rect = $this->rect();

        for ($y = 0; $y < $this->height; $y++) {
            for ($x = 0; $x < $this->width; $x++) {
                $cell = $this->grid[$y][$x] ?? null;
                if ($cell === null) {
                    continue;
                }

                $targetX = $rect->minX + $x;
                $targetY = $rect->minY + $y;

                if ($targetX >= $buffer->width || $targetY >= $buffer->height) {
                    continue;
                }

                $buffer->grid[$targetY][$targetX] = $cell;
            }
        }
    }

    /**
     * Render the buffer as an ANSI string.
     *
     * @return string The rendered buffer with ANSI style sequences
     */
    public function render(): string
    {
        $output = '';

        for ($y = 0; $y < $this->height; $y++) {
            $inStyle = false;
            $currentStyle = null;

            for ($x = 0; $x < $this->width; $x++) {
                $cell = $this->grid[$y][$x] ?? null;

                if ($cell === null) {
                    $rune = ' ';
                    $style = new Style();
                } else {
                    $rune = $cell->rune;
                    $style = $cell->style;
                }

                // Close style if it changed
                if ($inStyle && $style != $currentStyle) {
                    $output .= Ansi::reset();
                    $inStyle = false;
                }

                // Open new style if needed
                if (!$inStyle && ($style->foreground !== null || $style->background !== null
                        || $style->bold || $style->dim || $style->italic
                        || $style->underline || $style->reverse || $style->strike)) {
                    $output .= $style->toAnsi(ColorMode::profile());
                    $inStyle = true;
                    $currentStyle = $style;
                }

                $output .= $rune;
            }

            // Close any open style at end of line
            if ($inStyle) {
                $output .= Ansi::reset();
            }

            if ($y < $this->height - 1) {
                $output .= "\n";
            }
        }

        return $output;
    }

    /**
     * Get the inner dimensions of this buffer.
     *
     * @return array{0:int, 1:int} [width, height]
     */
    public function innerSize(): array
    {
        return [$this->width, $this->height];
    }

    /**
     * Clear the buffer (wither).
     *
     * @return self A new Buffer with all cells set to null
     */
    public function clear(): self
    {
        $clone = clone $this;
        $clone->grid = array_fill(0, $this->height, array_fill(0, $this->width, null));
        return $clone;
    }

    /**
     * Set the allocated dimensions for this buffer.
     *
     * @param int $width  Allocated width
     * @param int $height Allocated height
     * @return Sizer
     */
    public function setSize(int $width, int $height): Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Buffers are passive drawing surfaces — theme application is a pass-through.
     */
    public function withTheme(Theme $theme): self
    {
        return $this;
    }
}
