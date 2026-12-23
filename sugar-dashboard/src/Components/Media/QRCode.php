<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Media;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A QR code display component.
 *
 * Renders a QR code as a grid of ANSI-colored cells.
 * Uses a simple encoding approach for demonstration -
 * production use should integrate a proper QR library.
 *
 * Mirrors QR code display concepts adapted to PHP with wither-style immutable setters.
 */
final class QRCode implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $sizerHeight = null;

    /**
     * Simple QR-like matrix pattern generator using modulo arithmetic.
     * This creates deterministic patterns based on the content.
     */
    private const CELL_FILLED = '██';
    private const CELL_EMPTY = '  ';

    /** Smallest usable grid: a finder pattern needs 5 modules per side. */
    private const MIN_SIZE = 5;

    /**
     * Largest usable grid. A real QR code tops out at 177 modules per side
     * (version 40), and this generator costs size² cells plus one SGR pair
     * per cell — an uncapped withSize(10000) asked for 100,000,000 cells and
     * ~400 MB of escapes per repaint (finding sugar-dashboard-132). The cap
     * clamps at the door, the same way the floor always has.
     */
    private const MAX_SIZE = 177;

    /** @var ?list<list<bool>> Pattern for $matrixMemoSize; null until first built. */
    private ?array $matrixMemo = null;

    private ?int $matrixMemoSize = null;

    /**
     * Memo for the last full render of THIS instance. Immutability makes it
     * safe: withers hand out fresh objects, so a stale memo cannot survive a
     * knob change; the key still pins content, grid size and both resolved
     * cell strings (the DotMatrix renderMemo idiom, finding sugar-dashboard-132).
     */
    private ?string $renderMemoKey = null;

    private ?string $renderMemo = null;

    /**
     * @internal test seam — counts real render builds, never production logic.
     */
    private static int $renderBuilds = 0;

    /**
     * @internal test seam — counts real matrix generations, never production logic.
     */
    private static int $matrixBuilds = 0;

    private readonly int $size;

    public function __construct(
        private readonly string $content,
        int $size = 8,
        private readonly bool $bordered = true,
        private readonly ?Color $filledColor = null,
        private readonly ?Color $emptyColor = null,
    ) {
        // Every door (new(), withSize(), direct construction) funnels through
        // this one clamp, so nothing downstream has to re-bound $size.
        $this->size = max(self::MIN_SIZE, min(self::MAX_SIZE, $size));
    }

    /**
     * Create a new QR code with default styling.
     */
    public static function new(string $content): self
    {
        return new self(
            content: $content,
            size: 8,
            bordered: true,
            filledColor: Color::hex('#000000'),
            emptyColor: null,
        );
    }

    /**
     * Set the allocated dimensions for this QR code.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->sizerHeight = $height;
        return $clone;
    }

    /**
     * Generate a simple matrix pattern from the content.
     *
     * Uses a hash-based approach to create a deterministic pattern
     * that resembles a QR code structure with finder patterns.
     */
    private function generateMatrix(int $size): array
    {
        if ($this->matrixMemo !== null && $this->matrixMemoSize === $size) {
            return $this->matrixMemo;
        }

        self::$matrixBuilds++;

        $matrix = [];
        $hash = crc32($this->content);

        // Create matrix with a simple pseudo-random pattern based on content
        for ($y = 0; $y < $size; $y++) {
            $row = [];
            for ($x = 0; $x < $size; $x++) {
                // Add finder patterns (corners) for realistic QR look
                if ($this->isFinderPosition($x, $y, $size)) {
                    $row[] = true;
                } elseif ($this->isFinderSeparator($x, $y, $size)) {
                    $row[] = false;
                } else {
                    // Use hash-based pseudo-random for data area
                    $seed = ($hash + $x * 31 + $y * 37) % 100;
                    $row[] = ($seed % 2) === 0;
                }
            }
            $matrix[] = $row;
        }

        $this->matrixMemo = $matrix;
        $this->matrixMemoSize = $size;

        return $matrix;
    }

    /**
     * Check if position is part of a finder pattern (QR corner markers).
     */
    private function isFinderPosition(int $x, int $y, int $size): bool
    {
        $finderSize = max(3, (int) floor($size / 5));

        // Top-left finder
        if ($x < $finderSize && $y < $finderSize) {
            return true;
        }
        // Top-right finder
        if ($x >= $size - $finderSize && $y < $finderSize) {
            return true;
        }
        // Bottom-left finder
        if ($x < $finderSize && $y >= $size - $finderSize) {
            return true;
        }

        return false;
    }

    /**
     * Check if position is in the finder separator zone.
     */
    private function isFinderSeparator(int $x, int $y, int $size): bool
    {
        $finderSize = max(3, (int) floor($size / 5));
        $separatorSize = 1;

        // Separator below/right of finder patterns
        if ($x === $finderSize && $y < $finderSize + $separatorSize) {
            return true;
        }
        if ($y === $finderSize && $x < $finderSize + $separatorSize) {
            return true;
        }
        if ($x === $size - $finderSize - 1 && $y < $finderSize + $separatorSize) {
            return true;
        }
        if ($y === $size - $finderSize - 1 && $x > $size - $finderSize - $separatorSize - 1) {
            return true;
        }
        if ($x === $finderSize && $y > $size - $finderSize - $separatorSize - 1) {
            return true;
        }

        return false;
    }

    /**
     * Render the QR code.
     */
    public function render(): string
    {
        $size = $this->size;

        // One resolved cell string per color per paint instead of one SGR pair
        // per cell: toFg() is a pure function of a readonly color, so the
        // hoist drops 2·size² escape emissions from the loop without moving a
        // byte (finding sugar-dashboard-132).
        $filledCell = self::CELL_FILLED;
        $emptyCell = self::CELL_EMPTY;
        if ($this->filledColor !== null) {
            $filledCell = $this->filledColor->toFg(ColorMode::profile()) . $filledCell . Ansi::reset();
        }
        if ($this->emptyColor !== null) {
            $emptyCell = $this->emptyColor->toFg(ColorMode::profile()) . $emptyCell . Ansi::reset();
        }

        $memoKey = $this->content . "\0" . $size . "\0" . $filledCell . "\0" . $emptyCell;
        if ($this->renderMemo !== null && $this->renderMemoKey === $memoKey) {
            return $this->renderMemo;
        }

        self::$renderBuilds++;

        $matrix = $this->generateMatrix($size);

        $result = '';
        foreach ($matrix as $row) {
            $rowStr = '';
            foreach ($row as $filled) {
                $rowStr .= $filled ? $filledCell : $emptyCell;
            }
            $result .= $rowStr . "\n";
        }

        $this->renderMemoKey = $memoKey;
        $this->renderMemo = rtrim($result, "\n");

        return $this->renderMemo;
    }

    /**
     * Calculate the natural dimensions of this QR code.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        // Each cell is 2 chars wide, rows are 1 char tall. $size needs no
        // re-clamping: the constructor owns both bounds.
        return [$this->size * 2, $this->size];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the QR code size (grid dimensions).
     *
     * Both bounds are the constructor's: anything below MIN_SIZE renders as a
     * 5×5 grid and anything above MAX_SIZE is refused down to it, so a
     * pathological request cannot reach the size² loop.
     */
    public function withSize(int $size): self
    {
        $next = new self(
            content: $this->content,
            size: $size,
            bordered: $this->bordered,
            filledColor: $this->filledColor,
            emptyColor: $this->emptyColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->sizerHeight = $this->sizerHeight;
        return $next;
    }

    /**
     * Show or hide the border.
     */
    public function withBordered(bool $bordered): self
    {
        $next = new self(
            content: $this->content,
            size: $this->size,
            bordered: $bordered,
            filledColor: $this->filledColor,
            emptyColor: $this->emptyColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->sizerHeight = $this->sizerHeight;
        return $next;
    }

    /**
     * Set the color for filled cells.
     */
    public function withFilledColor(?Color $color): self
    {
        $next = new self(
            content: $this->content,
            size: $this->size,
            bordered: $this->bordered,
            filledColor: $color,
            emptyColor: $this->emptyColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->sizerHeight = $this->sizerHeight;
        return $next;
    }

    /**
     * Set the color for empty cells.
     */
    public function withEmptyColor(?Color $color): self
    {
        $next = new self(
            content: $this->content,
            size: $this->size,
            bordered: $this->bordered,
            filledColor: $this->filledColor,
            emptyColor: $color,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->sizerHeight = $this->sizerHeight;
        return $next;
    }

    /**
     * Set new content.
     */
    public function withContent(string $content): self
    {
        $next = new self(
            content: $content,
            size: $this->size,
            bordered: $this->bordered,
            filledColor: $this->filledColor,
            emptyColor: $this->emptyColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->sizerHeight = $this->sizerHeight;
        return $next;
    }
}
