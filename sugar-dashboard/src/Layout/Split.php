<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Layout;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Charts\Plot\Foundation\ColorMode;
use SugarCraft\Charts\Plot\Foundation\Drawable;
use SugarCraft\Charts\Plot\Foundation\Theme;

/**
 * A container that splits the available space between multiple components.
 *
 * Features:
 * - Horizontal (side-by-side) or vertical (stacked) splits
 * - Configurable ratios for dividing space
 * - Optional divider line between panes
 * - Support for 2 or more panes
 *
 * Mirrors split-pane/container patterns adapted to PHP with wither-style
 * immutable setters.
 */
final class Split implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    public function __construct(
        /**
         * @param list<Sizer> $panes The components to display in each pane
         */
        private readonly array $panes,
        private readonly SplitDirection $direction = SplitDirection::Horizontal,
        /**
         * @param list<float> $ratios The ratio of space for each pane (sum should equal 1.0)
         */
        private readonly array $ratios = [],
        private readonly ?Color $dividerColor = null,
        private readonly bool $showDividers = true,
        private readonly int $dividerSize = 1,
    ) {}

    /**
     * Create a new horizontal split (side-by-side panes).
     *
     * @param list<Sizer> $panes
     */
    public static function horizontal(array $panes, array $ratios = []): self
    {
        return new self(
            panes: $panes,
            direction: SplitDirection::Horizontal,
            ratios: $ratios,
            dividerColor: Color::hex('#6C7086'),
            showDividers: true,
            dividerSize: 1,
        );
    }

    /**
     * Create a new vertical split (stacked panes).
     *
     * @param list<Sizer> $panes
     */
    public static function vertical(array $panes, array $ratios = []): self
    {
        return new self(
            panes: $panes,
            direction: SplitDirection::Vertical,
            ratios: $ratios,
            dividerColor: Color::hex('#6C7086'),
            showDividers: true,
            dividerSize: 1,
        );
    }

    /**
     * Set the allocated dimensions for this split.
     */
    public function setSize(int $width, int $height): static
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Calculate the natural dimensions of this split.
     *
     * The result honors the split direction: horizontal panes sit
     * side-by-side so their widths SUM (plus the divider columns between
     * them, which the renderer pays for out of the same box), while their
     * heights take the max. Vertical is the mirror. Taking the max of both
     * axes here (the historical shape) under-reported a horizontal Split
     * to its Layout parent by (N-1) panes' widths, and the parent clipped
     * everything past the widest pane (finding sugar-dashboard-024).
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        if ($this->panes === []) {
            return [0, 0];
        }

        $useWidth = $this->width ?? 80;
        $useHeight = $this->height ?? 24;

        // Propagate size to panes
        $paneSizes = $this->computePaneSizes($useWidth, $useHeight);

        $natural = [];
        foreach ($this->panes as $index => $pane) {
            [$pW, $pH] = $paneSizes[$index] ?? [$useWidth, $useHeight];
            $pane = $pane->setSize($pW, $pH);
            // A plain Sizer without an intrinsic-size contract keeps the
            // exact box it was just allocated (third-party-safe, E-audit #2).
            $natural[] = $pane instanceof \SugarCraft\Charts\Plot\Foundation\SizedItem
                ? $pane->innerSize()
                : [$pW, $pH];
        }

        // computePaneSizes subtracts the divider gutter from the pane
        // allocation, so the natural box must add it back or the rendered
        // frame never fits into what we promised our parent.
        $spacing = $this->showDividers
            ? (count($this->panes) - 1) * $this->dividerSize
            : 0;

        $width = 0;
        $height = 0;
        if ($this->direction === SplitDirection::Horizontal) {
            $width = $spacing;
            foreach ($natural as [$w, $h]) {
                $width += $w;
                $height = max($height, $h);
            }
        } else {
            $height = $spacing;
            foreach ($natural as [$w, $h]) {
                $width = max($width, $w);
                $height += $h;
            }
        }

        return [$width, $height];
    }

    /**
     * Render the split container.
     */
    public function render(): string
    {
        if ($this->panes === []) {
            return '';
        }

        $useWidth = $this->width ?? 80;
        $useHeight = $this->height ?? 24;

        $paneSizes = $this->computePaneSizes($useWidth, $useHeight);

        // Render each pane
        $renderedPanes = [];
        foreach ($this->panes as $index => $pane) {
            [$pW, $pH] = $paneSizes[$index] ?? [$useWidth, $useHeight];
            $renderedPanes[] = $pane->setSize($pW, $pH)->render();
        }

        // Combine panes based on direction
        if ($this->direction === SplitDirection::Horizontal) {
            return $this->joinHorizontal($renderedPanes, $paneSizes);
        }

        return $this->joinVertical($renderedPanes, $paneSizes);
    }

    /**
     * Compute the size for each pane based on ratios.
     *
     * @return array<int, array{0:int, 1:int}>
     */
    private function computePaneSizes(int $totalWidth, int $totalHeight): array
    {
        $count = count($this->panes);
        if ($count === 0) {
            return [];
        }

        // Compute equal ratios if not provided
        $ratios = $this->ratios;
        if ($count === 1) {
            $ratios = [1.0];
        } elseif (empty($ratios)) {
            $ratios = array_fill(0, $count, 1.0 / $count);
        } else {
            // Normalize ratios to sum to 1
            $totalRatio = array_sum($ratios);
            if (abs($totalRatio - 1.0) > 0.001) {
                $ratios = array_map(fn($r) => $r / $totalRatio, $ratios);
            }
        }

        $sizes = [];
        if ($this->direction === SplitDirection::Horizontal) {
            $dividerSpace = $this->showDividers ? ($count - 1) * $this->dividerSize : 0;
            $availableWidth = $totalWidth - $dividerSpace;

            $offset = 0;
            for ($i = 0; $i < $count; $i++) {
                $paneWidth = (int) floor($availableWidth * $ratios[$i]);
                $sizes[$i] = [$paneWidth, $totalHeight];
                $offset += $paneWidth;
            }
        } else {
            $dividerSpace = $this->showDividers ? ($count - 1) * $this->dividerSize : 0;
            $availableHeight = $totalHeight - $dividerSpace;

            $offset = 0;
            for ($i = 0; $i < $count; $i++) {
                $paneHeight = (int) floor($availableHeight * $ratios[$i]);
                $sizes[$i] = [$totalWidth, $paneHeight];
                $offset += $paneHeight;
            }
        }

        return $sizes;
    }

    /**
     * Join panes horizontally with dividers.
     *
     * @param list<string> $panes
     * @param array<int, array{0:int, 1:int}> $paneSizes
     */
    private function joinHorizontal(array $panes, array $paneSizes): string
    {
        if (empty($panes)) {
            return '';
        }

        // Split each pane into lines
        $paneLines = [];
        $maxHeight = 0;
        foreach ($panes as $index => $pane) {
            $lines = explode("\n", $pane);
            $paneLines[] = $lines;
            $maxHeight = max($maxHeight, count($lines));
        }

        // Pad each pane to same height
        foreach ($paneLines as $index => $lines) {
            [$width] = $paneSizes[$index] ?? [80];
            $lineCount = count($lines);
            while ($lineCount < $maxHeight) {
                $lines[] = str_repeat(' ', $width);
                $lineCount++;
            }
            $paneLines[$index] = $lines;
        }

        // Build result row by row
        $result = [];
        $paneLineCount = count($paneLines);
        for ($row = 0; $row < $maxHeight; $row++) {
            $rowParts = [];
            for ($col = 0; $col < $paneLineCount; $col++) {
                $line = $paneLines[$col][$row] ?? '';
                [$width] = $paneSizes[$col] ?? [80];
                // Truncate or pad line to pane width
                if (mb_strlen($line, 'UTF-8') > $width) {
                    $line = mb_substr($line, 0, $width, 'UTF-8');
                } elseif (mb_strlen($line, 'UTF-8') < $width) {
                    $line = str_pad($line, $width, ' ');
                }
                $rowParts[] = $line;

                // Add divider
                if ($col < $paneLineCount - 1 && $this->showDividers) {
                    $divider = $this->renderVerticalDivider($width, $row, $maxHeight);
                    $rowParts[] = $divider;
                }
            }
            $result[] = implode('', $rowParts);
        }

        return Layout::clipToHeight(implode("\n", $result), $this->height ?? 0);
    }

    /**
     * Join panes vertically with dividers.
     *
     * @param list<string> $panes
     * @param array<int, array{0:int, 1:int}> $paneSizes
     */
    private function joinVertical(array $panes, array $paneSizes): string
    {
        if (empty($panes)) {
            return '';
        }

        $result = [];
        $totalWidth = $this->width ?? 80;

        $paneCount = count($panes);
        for ($i = 0; $i < $paneCount; $i++) {
            $paneLines = explode("\n", $panes[$i]);

            // Pad/truncate each line to total width
            foreach ($paneLines as $line) {
                if (mb_strlen($line, 'UTF-8') > $totalWidth) {
                    $line = mb_substr($line, 0, $totalWidth, 'UTF-8');
                } elseif (mb_strlen($line, 'UTF-8') < $totalWidth) {
                    $line = str_pad($line, $totalWidth, ' ');
                }
                $result[] = $line;
            }

            // Add horizontal divider (except after last pane)
            if ($i < count($panes) - 1 && $this->showDividers) {
                $divider = $this->renderHorizontalDivider($totalWidth);
                $result[] = $divider;
            }
        }

        return Layout::clipToHeight(implode("\n", $result), $this->height ?? 0);
    }

    /**
     * Render a vertical divider between horizontal panes.
     */
    private function renderVerticalDivider(int $paneWidth, int $row, int $maxHeight): string
    {
        return $this->paintDivider(str_repeat('│', $this->dividerSize));
    }

    /**
     * Render a horizontal divider between vertical panes.
     */
    private function renderHorizontalDivider(int $width): string
    {
        return $this->paintDivider(str_repeat('─', $width));
    }

    /**
     * Apply the configured divider color (finding sugar-dashboard-023: the
     * knob was accepted everywhere and consulted nowhere — a no-op public
     * surface on the flagship two-pane widget). Under a profile that cannot
     * express color the sequences collapse to nothing and bytes stay plain.
     */
    private function paintDivider(string $divider): string
    {
        if ($this->dividerColor === null) {
            return $divider;
        }

        return $this->dividerColor->toFg(ColorMode::profile()) . $divider . Ansi::reset();
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * D-16 (finding sugar-dashboard-012): the box is owned by setSize(), not
     * by the constructor, so every rebuild in the wither family has to put it
     * back — otherwise ->setSize(80,24)->with*() renders at natural size
     * while ->with*()->setSize(80,24) does not, and the composition order
     * decides whether the allocation survives. The GridLayout/TileLayout
     * in-lib exemplar, factored into one call because the family carries
     * eighty-odd wither sites.
     */
    private function carried(self $built): static
    {
        if ($this->width !== null && $this->height !== null) {
            return $built->setSize($this->width, $this->height);
        }

        return $built;
    }

    /**
     * Set the split direction.
     */
    public function withDirection(SplitDirection $direction): static
    {
        return $this->carried(new self(
            panes: $this->panes,
            direction: $direction,
            ratios: $this->ratios,
            dividerColor: $this->dividerColor,
            showDividers: $this->showDividers,
            dividerSize: $this->dividerSize,
        ));
    }

    /**
     * Set the pane ratios.
     *
     * @param list<float> $ratios
     */
    public function withRatios(array $ratios): static
    {
        return $this->carried(new self(
            panes: $this->panes,
            direction: $this->direction,
            ratios: $ratios,
            dividerColor: $this->dividerColor,
            showDividers: $this->showDividers,
            dividerSize: $this->dividerSize,
        ));
    }

    /**
     * Show or hide dividers between panes.
     */
    public function withShowDividers(bool $show): static
    {
        return $this->carried(new self(
            panes: $this->panes,
            direction: $this->direction,
            ratios: $this->ratios,
            dividerColor: $this->dividerColor,
            showDividers: $show,
            dividerSize: $this->dividerSize,
        ));
    }

    /**
     * Set the divider color.
     */
    public function withDividerColor(?Color $color): static
    {
        return $this->carried(new self(
            panes: $this->panes,
            direction: $this->direction,
            ratios: $this->ratios,
            dividerColor: $color,
            showDividers: $this->showDividers,
            dividerSize: $this->dividerSize,
        ));
    }

    /**
     * Apply a theme, fanning it down to any theme-aware children.
     */
    public function withTheme(Theme $theme): static
    {
        $themedPanes = [];
        foreach ($this->panes as $pane) {
            if ($pane instanceof Drawable) {
                $themedPanes[] = $pane->withTheme($theme);
            } else {
                $themedPanes[] = $pane;
            }
        }

        return $this->carried(new self(
            panes: $themedPanes,
            direction: $this->direction,
            ratios: $this->ratios,
            dividerColor: $this->dividerColor,
            showDividers: $this->showDividers,
            dividerSize: $this->dividerSize,
        ));
    }
}
