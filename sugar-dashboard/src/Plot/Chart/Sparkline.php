<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Plot\Chart;
/**
 * Rematerialized per P4-era fusion reversal (owner ruling halt-4 2026-12-10):
 * was a class_alias shim to SugarCraft\Charts\Plot\Chart\Sparkline, now a real Dashboard type
 * mirroring the current canonical implementation, behavior-identical.
 */

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Charts\Plot\Foundation\ColorMode;
use SugarCraft\Dashboard\Plot\RingBuffer;

/**
 * An inline sparkline chart component using 8-block Unicode scaling.
 *
 * O(1) push via RingBuffer - appends value and overwrites oldest when full.
 * Supports dim-edge padding to keep right edge anchored on most recent data.
 *
 * Mirrors Homedash internal_ui_components_sparkline.go (8-block scaling).
 * Mirrors Homedash ring buffer but with O(1) push instead of O(n) slice-shift.
 *
 * Sibling sparkline shapes share a name prefix and DIFFERENT first-arg
 * semantics (finding sugar-dashboard-196) — route data through the matching
 * entry point:
 *   Sparkline      first ctor arg / new() arg = WIDTH (int); data arrives
 *                  via push()/pushAll(), there is NO withData()
 *   SparklineBar   first arg = DATA (list<float>); bar blocks, width via withWidth()
 *   SparklineArea  first arg = DATA (list<float>); line + fill
 *   SparkArea      first arg = VALUES (list<float>); minimal area, no width arg
 *
 * STEP-64 adjudication (findings sugar-dashboard-144/145, dated 2026-12-16):
 * this Dashboard copy DIVERGES from the canonical sugar-charts Sparkline,
 * which still carries the dead knobs below. Rulings made at the seat:
 *   - $sizerHeight / withHeight()/setSize() height: LIVE. render() now paints
 *     rows() lines (top row first, "\n"-joined); at the default height 1 the
 *     single-row bytes are the same block-gradient string as before.
 *   - $showDataPoints / withDataPoints(): REMOVED. The 8-block inline shape
 *     has no data-point marker concept (the class doc already warns there is
 *     no withData() either); nothing in the monorepo called the Dashboard
 *     copy's withDataPoints().
 *   - $fill / withFill(): LIVE. With height > 1 the rows under the boundary
 *     row fill with full blocks (area fill, the SparklineArea showFill
 *     in-group shape); at height 1 there is no "below", so on/off is
 *     byte-identical there by construction.
 *   - withMaxColor()/withMinColor(): NEW, emitting SGR or dying — the knobs
 *     only exist because they color the max/min columns through the S63
 *     per-run emitter (finding sugar-dashboard-280 shape), and the stripped
 *     bytes stay identical to the colorless render.
 *   - innerSize(): now the render-width truth — the width leg equals every
 *     stripped render row and the height leg equals the render row count.
 * The old render() also indexed the BLOCK_CHARS string by BYTES, so each
 * "cell" was one stray UTF-8 lead/continuation byte; the table is an array
 * now (the SparklineBar::BAR_BLOCKS shape) and cells are real runes.
 *
 * STEP-07 (finding sugar-dashboard-043, dated 2026-12-17): render() walks a
 * TRAILING window — the newest $displayWidth samples of the oldest-first
 * RingBuffer. Before this a buffer holding more samples than the display
 * width (capacity overflow, or a withWidth()/setSize() shrink) painted the
 * OLDEST ones, and the "right edge anchored on latest" claim held only
 * while dim-edge padding was on. The canonical sugar-charts twin still
 * walks oldest-first (dual-fix row rides the sugar-charts plan).
 */
final class Sparkline implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $sizerHeight = null;

    /**
     * Unicode block characters for 8-step vertical scaling.
     * ▁▂▃▄▅▆▇█ → indices 0..7 (lowest to highest).
     * An ARRAY, not a string: byte-indexing a UTF-8 string yields stray
     * bytes, not runes (STEP-64, the SparklineBar::BAR_BLOCKS shape).
     */
    private const BLOCK_CHARS = ['▁', '▂', '▃', '▄', '▅', '▆', '▇', '█'];

    /**
     * Dim block character for left padding when buffer has fewer samples than width.
     */
    private const DIM_CHAR = '░';

    private RingBuffer $buffer;

    public function __construct(
        private int $widthConstraint = 40,
        private int $height = 1,
        private bool $fill = false,
        private bool $dimEdge = false,
        private ?Color $maxColor = null,
        private ?Color $minColor = null,
    ) {
        // RingBuffer refuses size < 1 (finding sugar-dashboard-188);
        // width 0 keeps a latest-value slot here but still renders empty.
        $this->buffer = new RingBuffer(max(1, $this->widthConstraint));
    }

    /**
     * Create a new sparkline with default styling.
     */
    public static function new(int $width = 40): self
    {
        return new self(
            widthConstraint: $width,
            height: 1,
            fill: false,
            dimEdge: false,
        );
    }

    /**
     * Push a value onto the sparkline buffer.
     *
     * O(1) operation - uses RingBuffer internally.
     */
    public function push(float $value): self
    {
        $clone = $this->mutate();
        $clone->buffer->push($value);
        return $clone;
    }

    /**
     * Push multiple values onto the sparkline buffer.
     *
     * O(n) where n is the number of values.
     *
     * @param list<float> $values
     */
    public function pushAll(array $values): self
    {
        $clone = $this->mutate();
        foreach ($values as $value) {
            $clone->buffer->push($value);
        }
        return $clone;
    }

    /**
     * Set the allocated dimensions for this sparkline.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->sizerHeight = $height;
        return $clone;
    }

    /**
     * Render the sparkline as a string.
     *
     * rows() lines top to bottom (STEP-64: withHeight/setSize paint n rows).
     * Each column's block level (0..7) becomes a fill fraction (level+1)/8;
     * the topmost covered row ("boundary") carries the partial block rune,
     * rows under it are full blocks when fill is on and blank when off.
     * At the default height 1 this collapses to the historical one-row
     * gradient string. Max/min colors emit SGR per same-color run (the S63
     * finding-280 hoist), so the stripped bytes are color-invariant.
     *
     * The painted window is the NEWEST displayWidth samples (finding
     * sugar-dashboard-043): a buffer longer than the width is sliced from
     * the right, so a live view never freezes on the oldest pushes.
     */
    public function render(): string
    {
        $displayWidth = $this->getWidth();

        if ($displayWidth <= 0 || $this->buffer->isEmpty()) {
            return '';
        }

        // Trailing window (finding sugar-dashboard-043): RingBuffer::toArray
        // is oldest-first, so slice from the right — the live view is the
        // newest $displayWidth samples, right edge anchored on the latest
        // push whether or not dim-edge padding is on.
        $values = array_slice($this->buffer->toArray(), -$displayWidth);
        $count = count($values);
        $rows = $this->rows();

        $maxValue = null;
        $minValue = null;
        foreach ($values as $v) {
            if ($v === null) {
                continue;
            }
            if ($maxValue === null || $v > $maxValue) {
                $maxValue = $v;
            }
            if ($minValue === null || $v < $minValue) {
                $minValue = $v;
            }
        }

        // Dim-edge: left-pad so the newest sample lands on the right edge.
        $padding = $this->dimEdge ? max(0, $displayWidth - $count) : 0;

        /** @var list<array{level: ?int, dim: bool, sgr: string}> $columns */
        $columns = [];
        $maxClaimed = false;
        $minClaimed = false;
        for ($i = 0; $i < $displayWidth; $i++) {
            if ($this->dimEdge && $i < $padding) {
                $columns[] = ['level' => null, 'dim' => true, 'sgr' => ''];
                continue;
            }
            $source = $this->dimEdge ? $i - $padding : $i;
            if ($source >= $count) {
                $columns[] = ['level' => null, 'dim' => false, 'sgr' => ''];
                continue;
            }
            $value = (float) ($values[$source] ?? 0);
            $sgr = '';
            if (!$maxClaimed && $maxValue !== null && $value === $maxValue && $this->maxColor !== null) {
                $sgr = 'max';
                $maxClaimed = true;
            } elseif (!$minClaimed && $minValue !== null && $value === $minValue && $this->minColor !== null) {
                $sgr = 'min';
                $minClaimed = true;
            }
            $columns[] = ['level' => $this->valueToIndex($value), 'dim' => false, 'sgr' => $sgr];
        }

        $profile = ColorMode::profile();
        $maxStr = $this->maxColor !== null ? $this->maxColor->toFg($profile) : '';
        $minStr = $this->minColor !== null ? $this->minColor->toFg($profile) : '';

        $lines = [];
        for ($r = 0; $r < $rows; $r++) {
            $line = '';
            $open = '';
            foreach ($columns as $col) {
                $char = ' ';
                $sgr = '';
                if ($col['dim']) {
                    // The dim rail sits on the baseline row only.
                    if ($r === $rows - 1) {
                        $char = self::DIM_CHAR;
                    }
                } elseif ($col['level'] !== null) {
                    $cellFill = (($col['level'] + 1) / 8) * $rows - ($rows - 1 - $r);
                    if ($cellFill > 0 && $cellFill <= 1) {
                        // Boundary row: the topmost partially-or-exactly
                        // covered row. cellFill == 1 is a full block.
                        $char = $cellFill >= 1
                            ? self::BLOCK_CHARS[7]
                            : self::BLOCK_CHARS[max(0, min(7, ((int) floor($cellFill * 8)) - 1))];
                        $sgr = $this->sgrFor($col['sgr'], $maxStr, $minStr);
                    } elseif ($cellFill > 1 && $this->fill) {
                        $char = self::BLOCK_CHARS[7];
                        $sgr = $this->sgrFor($col['sgr'], $maxStr, $minStr);
                    }
                }

                if ($sgr !== $open) {
                    if ($open !== '') {
                        $line .= Ansi::reset();
                    }
                    $line .= $sgr;
                    $open = $sgr;
                }
                $line .= $char;
            }

            if ($open !== '') {
                $line .= Ansi::reset();
            }

            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    /**
     * Convert a 0-100 value to block index 0-7.
     */
    private function valueToIndex(float $value): int
    {
        $idx = intval(($value / 100) * 7);
        return max(0, min(7, $idx));
    }

    /**
     * Get the width to use for the sparkline.
     */
    private function getWidth(): int
    {
        if ($this->width !== null && $this->width > 0) {
            return $this->width;
        }
        return $this->widthConstraint;
    }

    /**
     * The painted row count: the mutable sizer/withHeight allocation when
     * set, else the constructor height (STEP-64: $sizerHeight is live).
     */
    private function rows(): int
    {
        return max(1, $this->sizerHeight ?? $this->height);
    }

    /**
     * Map a column's claimed marker slot to its pre-resolved SGR string
     * (the SparklineBar::sgrFor per-run-hoist shape, finding 280).
     */
    private function sgrFor(string $slot, string $max, string $min): string
    {
        return match ($slot) {
            'max' => $max,
            'min' => $min,
            default => '',
        };
    }

    /**
     * Calculate the natural dimensions of this sparkline.
     *
     * The render-width truth (STEP-64): with a non-empty buffer the width
     * leg equals the escape-stripped length of every render row and the
     * height leg equals the render row count.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $width = $this->getWidth();

        if ($width <= 0 || $this->buffer->isEmpty()) {
            return [0, $this->rows()];
        }

        return [$width, $this->rows()];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the width constraint.
     */
    public function withWidth(int $width): self
    {
        $clone = clone $this;
        $clone->width = $width;
        return $clone;
    }

    /**
     * Set the height: render() paints this many rows.
     */
    public function withHeight(int $height): self
    {
        $clone = clone $this;
        $clone->sizerHeight = max(1, $height);
        return $clone;
    }

    /**
     * Enable or disable area fill.
     *
     * When enabled and the height is more than one row, the rows under the
     * boundary row paint as full blocks (area fill). At height 1 there is
     * no row under the boundary, so the render is byte-identical either way.
     */
    public function withFill(bool $fill): self
    {
        $clone = clone $this;
        $clone->fill = $fill;
        return $clone;
    }

    /**
     * Enable or disable dim-edge padding.
     *
     * When enabled, pads left with dim blocks to keep right edge
     * anchored on most recent data.
     */
    public function withDimEdge(bool $dim): self
    {
        $clone = clone $this;
        $clone->dimEdge = $dim;
        return $clone;
    }

    /**
     * Set the color of the maximum-value column (SGR-emitting; null clears).
     */
    public function withMaxColor(?Color $color): self
    {
        $clone = clone $this;
        $clone->maxColor = $color;
        return $clone;
    }

    /**
     * Set the color of the minimum-value column (SGR-emitting; null clears).
     */
    public function withMinColor(?Color $color): self
    {
        $clone = clone $this;
        $clone->minColor = $color;
        return $clone;
    }

    // ─── Internal Helpers ─────────────────────────────────────────

    /**
     * Create a mutable clone for internal modifications.
     */
    private function mutate(): self
    {
        $clone = clone $this;
        $clone->buffer = new RingBuffer(max(1, $this->widthConstraint));
        foreach ($this->buffer->toArray() as $value) {
            $clone->buffer->push($value);
        }
        return $clone;
    }
}
