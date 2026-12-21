<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Plot\Chart;

use SugarCraft\Charts\Plot\RingBuffer;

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
 * Family 2 of the two same-named chart families: the sized-widget
 * `render()` door, `setSize()` first (README.md, "Which family?").
 *
 * @see \SugarCraft\Charts\Sparkline\Sparkline Same-named twin: the one-shot `view()`
 *      sparkline, which takes its DATA list at construction instead of a
 *      width.
 */
final class Sparkline implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;

    /**
     * Unicode block characters for 8-step vertical scaling.
     * ▁▂▃▄▅▆▇█ → indices 0..7 (lowest to highest)
     *
     * An array, not a string: indexing the UTF-8 literal by codepoint offset
     * hands back a single byte, so the old string form made render() emit
     * invalid UTF-8 fragments (e.g. "\xe2\x81\xe2" for two low samples).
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
        private bool $showDataPoints = false,
        private bool $fill = false,
        private bool $dimEdge = false,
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
            showDataPoints: false,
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
        $clone->height = max(1, $height);
        return $clone;
    }

    /**
     * Render the sparkline as a string.
     */
    public function render(): string
    {
        $displayWidth = $this->getWidth();

        if ($displayWidth <= 0 || $this->buffer->isEmpty()) {
            return '';
        }

        $columns = $this->columns($displayWidth);
        $lines = [$this->paintRows($columns)];

        if ($this->showDataPoints) {
            $lines[] = $this->paintPointRail($columns);
        }

        return implode("\n", $lines);
    }

    /**
     * The allocated row count the renderer paints (and innerSize() reports).
     */
    private function rows(): int
    {
        return max(1, $this->height);
    }

    /**
     * One entry per display column: the 0-7 block level of the sample that
     * lands there, or null for a column that carries no data. Dim-edge
     * padding columns are marked so the baseline row can paint them.
     *
     * @return list<array{level: ?int, dim: bool}>
     */
    private function columns(int $width): array
    {
        $values = $this->buffer->toArray();
        $count = count($values);

        if (!$this->dimEdge) {
            $columns = [];
            for ($i = 0; $i < $width; $i++) {
                $columns[] = $i < $count
                    ? ['level' => $this->valueToIndex((float) ($values[$i] ?? 0)), 'dim' => false]
                    : ['level' => null, 'dim' => false];
            }

            return $columns;
        }

        // Dim edge: left-pad so the newest sample lands on the right edge.
        $nonNullCount = 0;
        foreach ($values as $v) {
            if ($v !== null) {
                $nonNullCount++;
            }
        }
        $padding = max(0, $width - $nonNullCount);

        $columns = [];
        for ($i = 0; $i < $width; $i++) {
            if ($i < $padding) {
                $columns[] = ['level' => null, 'dim' => true];
                continue;
            }
            $source = $i - $padding;
            $columns[] = $source < $nonNullCount
                ? ['level' => $this->valueToIndex((float) ($values[$source] ?? 0)), 'dim' => false]
                : ['level' => null, 'dim' => false];
        }

        return $columns;
    }

    /**
     * Paint the series into the allocated rows.
     *
     * A column at level L is a bar filling (L+1)/8 of the box's height; the
     * boundary row is the topmost row the bar reaches and carries the
     * matching 8-step block glyph. Rows below the boundary are solid blocks
     * when $fill is on and blank when it is off. At the default height of one
     * row the boundary is the only row, so fill is byte-neutral there.
     *
     * @param list<array{level: ?int, dim: bool}> $columns
     */
    private function paintRows(array $columns): string
    {
        $rows = $this->rows();
        $lines = [];

        for ($r = 0; $r < $rows; $r++) {
            $line = '';
            foreach ($columns as $col) {
                if ($col['dim']) {
                    // The dim rail sits on the baseline row only.
                    $line .= $r === $rows - 1 ? self::DIM_CHAR : ' ';
                    continue;
                }
                if ($col['level'] === null) {
                    $line .= ' ';
                    continue;
                }
                $cellFill = (($col['level'] + 1) / 8) * $rows - ($rows - 1 - $r);
                if ($cellFill > 0 && $cellFill <= 1) {
                    $line .= $cellFill >= 1
                        ? self::BLOCK_CHARS[7]
                        : self::BLOCK_CHARS[max(0, min(7, ((int) floor($cellFill * 8)) - 1))];
                } elseif ($cellFill > 1 && $this->fill) {
                    $line .= self::BLOCK_CHARS[7];
                } else {
                    $line .= ' ';
                }
            }
            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    /**
     * The $showDataPoints rail: one marker cell under every column that
     * carries a sample, so the eye can tell where the series actually has
     * data inside its allocation. Off by default, and it adds a row the
     * measurement pass reports through innerSize().
     *
     * @param list<array{level: ?int, dim: bool}> $columns
     */
    private function paintPointRail(array $columns): string
    {
        $line = '';
        foreach ($columns as $col) {
            $line .= $col['level'] === null ? ' ' : '•';
        }

        return $line;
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
     * Calculate the natural dimensions of this sparkline.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $width = $this->getWidth();
        $height = $this->rows() + ($this->showDataPoints ? 1 : 0);

        if ($width <= 0 || $this->buffer->isEmpty()) {
            return [0, $height];
        }

        return [$width, $height];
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
     * Set the height.
     */
    public function withHeight(int $height): self
    {
        $clone = clone $this;
        $clone->height = max(1, $height);
        return $clone;
    }

    /**
     * Show or hide data point markers.
     */
    public function withDataPoints(bool $show): self
    {
        $clone = clone $this;
        $clone->showDataPoints = $show;
        return $clone;
    }

    /**
     * Enable or disable area fill.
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
