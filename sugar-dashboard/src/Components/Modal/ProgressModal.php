<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Modal;

use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\Item;
use SugarCraft\Charts\Plot\Foundation\SizedItem;

/**
 * A modal dialog that shows a progress bar.
 */
final class ProgressModal implements Item, SizedItem
{
    /**
     * Bar cells painted when the host allocated no width at all: this
     * dialog's OWN natural length. Finding sugar-dashboard-254 retired the
     * always-30 stub — with an allocation the bar tracks it in both
     * directions (see barCells()), so this is a fit-mode default and never a
     * ceiling a wide host has to settle for.
     */
    private const NATURAL_BAR_CELLS = 30;

    /**
     * The narrowest bar that still reads as a bar: below it the row is two
     * brackets around nothing, which is decoration, not a track.
     */
    private const MIN_BAR_CELLS = 1;

    /**
     * Shading cell standing for "amount unknown" in the indeterminate bar,
     * from the same DEC block family as the determinate █ / ░ pair.
     */
    private const INDETERMINATE_CELL = '▒';

    public function __construct(
        private readonly int $current,
        private readonly int $total,
        private readonly ?string $label = null,
    ) {}

    private ?int $width = null;
    private ?int $height = null;

    /**
     * Finding sugar-dashboard-182 (D-70 design leg): the modal answers the
     * SizedItem channel; the painted row is clipped to the allocation. The
     * crash leg (negative bar paint) landed already via D-66; there is no
     * with* surface on this class - factories stay the plain builders.
     */
    public function setSize(int $width, int $height): static
    {
        $clone = clone $this;
        if ($width > 0) {
            $clone->width = $width;
        }
        if ($height > 0) {
            $clone->height = $height;
        }
        return $clone;
    }

    /**
     * @return array{0:int,1:int}
     */
    public function innerSize(): array
    {
        return [$this->width ?? Width::string($this->paintLine()), $this->height ?? 1];
    }

    private function paintLine(): string
    {
        return $this->paintLineBody();
    }

    public static function new(int $current, int $total, ?string $label = null): self
    {
        return new self(current: $current, total: $total, label: $label);
    }

    /**
     * Paint the readout and hand back every row the host reserved.
     *
     * Finding sugar-dashboard-254's height leg: innerSize() reported the
     * allocated rows while render() emitted one, so a grid that had already
     * spent the vertical space got a single line and the leftovers went to
     * whatever was laid out next. The bar keeps the top row and the filler
     * hangs below it.
     */
    public function render(): string
    {
        $row = $this->paintLine();
        if ($this->width !== null) {
            $row = Width::truncateAnsi($row, $this->width);
        }

        $lines = [$row];
        $rows = $this->height ?? 1;
        while (count($lines) < $rows) {
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    private function paintLineBody(): string
    {
        // Finding sugar-dashboard-254: total <= 0 used to fall through to the
        // determinate branch and paint "0%" — indistinguishable from a job
        // that genuinely has made no progress (and with a negative total, a
        // FULL bar next to that 0%). No total means no ratio to report, so it
        // is its own state: a shaded track and an em-dash readout.
        $indeterminate = $this->total <= 0;
        $readout = $indeterminate ? '--%' : (int) (($this->current / $this->total) * 100) . '%';
        $chrome = 2 + 1 + Width::string($readout);

        $label = $this->label === null ? '' : ' ' . $this->label;
        $cells = $this->barCells($chrome + Width::string($label));
        if ($label !== '' && $cells < self::MIN_BAR_CELLS) {
            // The label is decoration; the bar and its percentage are not. A
            // host that allocated less than both need loses the label before
            // it loses the readout — the old code lost the readout instead,
            // by truncating the tail off a fixed-width bar.
            $label = '';
            $cells = $this->barCells($chrome);
        }
        $cells = max(self::MIN_BAR_CELLS, $cells);

        if ($indeterminate) {
            $bar = '[' . str_repeat(self::INDETERMINATE_CELL, $cells) . ']';

            return $bar . ' ' . $readout . $label;
        }

        $filled = (int) ($cells * $this->current / $this->total);
        // Finding sugar-dashboard-182 crash leg (D-66): current > total (or
        // a negative current) made a str_repeat count negative - ValueError.
        // The bar holds its width honestly; the percentage still reports the
        // raw ratio, so an over-total job reads >100%.
        $filled = max(0, min($cells, $filled));
        $bar = '[' . str_repeat('█', $filled) . str_repeat('░', $cells - $filled) . ']';

        return $bar . ' ' . $readout . $label;
    }

    /**
     * Bar cells the allocation leaves over after the chrome (the two
     * brackets, the gap and the percentage) and the label. Unallocated, the
     * bar paints its natural length; allocated, it paints what fits — so it
     * grows as well as shrinks. May come back below MIN_BAR_CELLS: the
     * caller decides which decoration to drop before it floors the bar.
     */
    private function barCells(int $overhead): int
    {
        if ($this->width === null) {
            return self::NATURAL_BAR_CELLS;
        }

        return $this->width - $overhead;
    }
}
