<?php

declare(strict_types=1);

namespace SugarCraft\Charts\BarChart;

use SugarCraft\Charts\Support\ColorLadder;
use SugarCraft\Charts\Support\MemoizesRender;
use SugarCraft\Charts\Chart\ChartExtras;
use SugarCraft\Charts\Chart\ChromeAccessors;
use SugarCraft\Charts\Chart\Position;
use SugarCraft\Charts\Lang;
use SugarCraft\Charts\Support\Range;
use SugarCraft\Charts\Support\Rune;
use SugarCraft\Charts\Support\UntrustedText;
use SugarCraft\Charts\Legend\Legend;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Style;

/**
 * Vertical bar chart. Mirrors ntcharts' `barchart` package — bars drawn
 * with `█` blocks. Bars are spaced one column
 * apart and labels are written underneath, truncated to fit when too
 * long. Y-axis range is computed from the data unless explicit
 * {@see withMin()} / {@see withMax()} are provided.
 *
 * Honesty under pressure (sugar-charts-005, -006): when the width/height
 * budget cannot fit every bar, the sliced tail is disclosed — a `+N more`
 * corner note in `view()` and {@see hiddenBars()} for callers that own
 * their own chrome — rather than dropped silently. A data label too wide
 * for its column degrades to the compact SI form (`1.2M`) and then to
 * `…`, never to an unmarked numeric prefix.
 *
 * Bar colors come from `withBarColor()` / `withBarColorFn()` only;
 * the legend palette rotation is independent styling for the key.
 *
 * ```php
 * echo BarChart::new([['cpu', 0.7], ['mem', 0.4], ['disk', 0.9]], width: 12, height: 5)->view();
 * ```
 *
 * Axis labels and legend are supported:
 *
 * ```php
 * echo BarChart::new([['cpu', 0.7], ['mem', 0.4]], width: 20, height: 6)
 *     ->withXLabel('Resource')
 *     ->withYLabel('Usage %')
 *     ->withLegend(true)
 *     ->withLegendPosition(Position::Bottom)
 *     ->view();
 * ```
 *
 * Layout posture (sugar-charts-047): the track glyphs (`█`, the
 * U+2581… eighth-block caps, the U+2589… right blocks and the `┤└─` box
 * frame) are East_Asian_Width=Ambiguous, and BarChart composes its rows
 * as cell-indexed RAW strings. This lib therefore assumes the fleet
 * width canon — Ambiguous = 1 (sugar-core Width policy: PHP mb_strwidth,
 * every terminal in this fleet and every golden agree). On a host
 * configured to paint Ambiguous slots 2 cells (GNU wcwidth / legacy CJK
 * wcwidth tables) each bar row overruns its declared width and wraps;
 * that host is out of the fleet matrix by policy, and
 * {@see \SugarCraft\Charts\Tests\BarChartWideHostTest} holds a tripwire
 * that reddens the moment the canon moves, so the assumption can never
 * rot silently. An ASCII line-set fallback (TUI-07) stays deferred with
 * a CALIBER_LEARNINGS note.
 */
final class BarChart implements ChromeAccessors
{
    use MemoizesRender;
    use ChartExtras;
    /**
     * @param list<Bar>                        $bars
     * @param list<array{label: string, color: string}> $legendItems
     * @param ?\Closure                        $barColorFn  per-bar color resolver, see {@see withBarColor()}
     */
    private function __construct(
        public readonly array $bars,
        public readonly int $width,
        public readonly int $height,
        public readonly ?float $min,
        public readonly ?float $max,
        public readonly bool $showLabels,
        public readonly bool $horizontal = false,
        public readonly bool $showAxis   = false,
        public readonly bool $fractionalHeights = false,
        public readonly ?int $barWidth   = null,
        public readonly ?int $barGap     = null,
        public readonly bool $showLegend = false,
        public readonly Position $legendPosition = Position::Right,
        public readonly ?string $legendIndicatorChar = null,
        public readonly ?string $title = null,
        public readonly Position $titlePosition = Position::Top,
        public readonly ?string $xLabel = null,
        public readonly ?string $yLabel = null,
        private readonly array $legendItems = [],
        public readonly ?\Closure $barColorFn = null,
        public readonly bool $autoBarWidth = true,
        public readonly bool $showDataLabels = false,
        public readonly ?\Closure $dataLabelFormatter = null,
    ) {
        if ($width < 0 || $height < 0) {
            throw new \InvalidArgumentException(Lang::t('barchart.dim_nonneg'));
        }
        if ($barWidth !== null && $barWidth < 1) {
            throw new \InvalidArgumentException(Lang::t('barchart.bar_width_min'));
        }
        if ($barGap !== null && $barGap < 0) {
            throw new \InvalidArgumentException(Lang::t('barchart.bar_gap_nonneg'));
        }
        if ($titlePosition === Position::Left || $titlePosition === Position::Right) {
            throw new \InvalidArgumentException(Lang::t('chart.title_side', ['side' => strtolower($titlePosition->name)]));
        }
        // pinned value range must be finite and ordered.
        Range::pin($min, $max, 'value');
    }

    /**
     * Construct from either an array of `[label, value]` tuples, an array
     * keyed `label => value`, or a list of {@see Bar} instances.
     *
     * @param iterable<mixed> $bars
     */
    public static function new(iterable $bars = [], int $width = 40, int $height = 8): self
    {
        return new self(self::coerceBars($bars), $width, $height, null, null, true);
    }

    /** @param iterable<mixed> $bars */
    public function withBars(iterable $bars): self
    {
        return $this->copy(bars: self::coerceBars($bars));
    }

    /**
     * Append a single bar to the chart. Accepts a {@see Bar} instance,
     * a `[label, value]` tuple, or a `label => value` pair (when called
     * via `push(['Apple', 12])` or `push(new Bar('Apple', 12))`).
     * Mirrors ntcharts' `BarChart::Push(BarData)`. Immutable.
     *
     * Building by repeated push() is O(n²) (each call clones state) — batch with pushAll().
     */
    public function push(Bar|array $bar): self
    {
        return $this->copy(bars: [...$this->bars, ...self::coerceBars([$bar])]);
    }

    /**
     * Append every bar in `$bars` to the chart, in order. Accepts the
     * same shapes as {@see new()}. Mirrors ntcharts' `BarChart::PushAll`.
     *
     * @param iterable<mixed> $bars
     */
    public function pushAll(iterable $bars): self
    {
        $appended = self::coerceBars($bars);
        if ($appended === []) {
            return $this;
        }
        return $this->copy(bars: [...$this->bars, ...$appended]);
    }

    /** Drop every bar. Mirrors ntcharts' `Clear`. */
    public function clear(): self
    {
        return $this->copy(bars: []);
    }

    public function withSize(int $w, int $h): self
    {
        if ($w < 0 || $h < 0) {
            throw new \InvalidArgumentException(Lang::t('barchart.dim_nonneg'));
        }
        return $this->copy(width: $w, height: $h);
    }

    public function withMin(?float $m): self       { return $this->copy(min: $m, minSet: true); }
    public function withMax(?float $m): self       { return $this->copy(max: $m, maxSet: true); }
    /**
     * Show the CATEGORY labels under each bar (vertical) or left of each
     * row (horizontal) — the axis text, not the values. For values on the
     * bars use {@see withDataLabels()}.
     */
    public function withShowLabels(bool $on): self { return $this->copy(showLabels: $on); }

    /**
     * Render bars left-to-right instead of bottom-to-top. Each bar
     * occupies one row and grows horizontally; the label sits in the
     * leftmost column. Mirrors ntcharts' `SetHorizontal`.
     */
    public function withHorizontal(bool $on = true): self
    {
        return $this->copy(horizontal: $on);
    }

    /**
     * Draw an axis line along the chart edge: vertical (┤) on the
     * left in vertical mode, vertical (├) on the left of each bar row
     * in horizontal mode. Canonical spelling shared with LineChart::withAxes()
     * (sugar-charts-008 naming split converged here). Mirrors ntcharts'
     * `SetShowAxis`.
     */
    public function withAxes(bool $on = true): self
    {
        return $this->copy(showAxis: $on);
    }

    /**
     * Render the sub-cell remainder of each bar as an eighth-block cap
     * instead of snapping the whole bar to full `█` cells. Low-height
     * charts otherwise make 0.9 and 0.51 indistinguishable once they
     * round to the same cell count; the ramp keeps the residual visible
     * while whole cells stay `█` byte-for-byte as before. Vertical bars
     * get a bottom-eighths cap (`▁`…`▇`) on the partial top row; horizontal
     * bars get a left-flush cap (`▏`…`▉`) so the fill stays contiguous with
     * the `█` body — a right-flush glyph would open a gap at the cap.
     * Residuals rounding to 0/8 eighths render blank/full respectively
     * (no `▁` ghost from float noise). Default off — legacy output is
     * preserved for existing consumers. Concept ported from the
     * eighth-block ramp used by sugar-dashboard `RenderBar`.
     */
    public function withFractionalHeights(bool $on = true): self
    {
        return $this->copy(fractionalHeights: $on);
    }

    /**
     * Pin every bar to a fixed cell width. Default null means
     * "distribute available width across bars" (the prior behavior).
     * Mirrors ntcharts' `WithBarWidth`. `null` re-enables auto.
     */
    public function withBarWidth(?int $width): self
    {
        return $this->copy(
            barWidth:      $width,
            barWidthSet:   true,
            autoBarWidth:  $width === null,
        );
    }

    /**
     * Pin the gap between bars. Default null means "1-cell gap when
     * width allows". `0` packs bars edge-to-edge. `null` re-enables the
     * auto gap (same explicit-null sentinel as {@see withBarWidth()}).
     * Mirrors ntcharts' `WithBarGap`.
     */
    public function withBarGap(?int $gap): self
    {
        return $this->copy(barGap: $gap, barGapSet: true);
    }

    /**
     * Disable auto-fit of bar width (vertical mode; horizontal bars grow
     * across the width and never auto-fit). With a pinned
     * {@see withBarWidth()} this is equivalent to that pin alone; without
     * one, each bar renders exactly 1 cell wide instead of distributing
     * the available width — the ntcharts `WithNoAutoBarWidth` shape.
     * `false` re-enables auto-fit and clears any width pin.
     */
    public function withNoAutoBarWidth(bool $on = true): self
    {
        if (!$on) {
            return $this->copy(autoBarWidth: true, barWidth: null, barWidthSet: true);
        }
        return $this->copy(autoBarWidth: false);
    }

    /**
     * Per-bar color resolver: `fn(Bar $bar, int $i): ?Color`, `$i` being
     * the bar's index in {@see $bars}. A returned Color paints that bar's
     * `█` body and eighth-block cap; null leaves the bar unstyled. Gaps,
     * labels and the axis are never colored. WHY: a single-color bar set
     * cannot express per-bar heat (btop tints each meter by its value
     * through the theme gradient). Mirrors btop's per-value
     * `Theme::g(...).at(value)` lookup (btop_draw.cpp Meter::operator()).
     *
     * Passing null restores the default path, which renders
     * byte-identically to a chart that never set a resolver.
     *
     * @throws \UnexpectedValueException at render time when the resolver
     *         returns anything other than a Color or null
     */
    public function withBarColor(?\Closure $fn): self
    {
        return $this->copy(barColorFn: $fn, barColorFnSet: true);
    }

    /** Renderers that answer false refuse `withDataLabels(true)` (sugar-charts-024). */
    public function supportsDataLabels(): bool
    {
        return true;
    }

    /** No progress-driven frame path exists on this renderer. */
    public function supportsAnimation(): bool
    {
        return false;
    }

    /**
     * Render each bar's VALUE as a text label: a centered row above the
     * bars (vertical mode, one cell-run per bar column) or a suffix
     * trailing each row's bar (horizontal mode, only where the width
     * budget fits). The category labels under the bars are the separate
     * `showLabels` axis. Labels are plain text (never colored). Mirrors
     * ntcharts' `SetShowDataLabels`.
     */
    public function withDataLabels(bool $show = true): self
    {
        return $this->copy(showDataLabels: $show);
    }

    /**
     * Custom value formatter: `fn(Bar $bar, int $index): string`. Default
     * prints integral values bare and trims trailing zeros of a
     * 2-decimal rendering (12 → "12", 2.5 → "2.5", 2.25 → "2.25").
     */
    public function withDataLabelFormatter(?\Closure $formatter = null): self
    {
        return $this->copy(dataLabelFormatter: $formatter, dataLabelFormatterSet: true);
    }

    // ─── Legend & Label Configuration ──────────────────────────────────

    /** Enable or disable the legend. */
    /**
     * Toggle the legend. When switched on with no explicit items, one entry
     * per bar is derived (bar label + palette color by index) so the
     * switch is never a silent no-op.
     */
    public function withLegend(bool $show = true): self
    {
        if ($show && $this->legendItems === [] && $this->bars !== []) {
            $items = [];
            foreach (array_values($this->bars) as $i => $bar) {
                $items[] = ['label' => $bar->label, 'color' => self::LEGEND_COLORS[$i % count(self::LEGEND_COLORS)]];
            }
            return $this->copy(showLegend: $show, legendItems: UntrustedText::guardItems($items));
        }
        return $this->copy(showLegend: $show);
    }

    /** Set the legend position. */
    public function withLegendPosition(Position $position): self
    {
        return $this->copy(legendPosition: $position);
    }

    /**
     * Customize the legend indicator glyph (one cell-wide rune). Passing
     * null clears it back to the default bullet.
     */
    public function withLegendIndicator(?string $indicatorChar = null): self
    {
        return $this->copy(legendIndicatorChar: $indicatorChar === null ? null : Rune::cell($indicatorChar, 'legend indicator'), legendIndicatorCharSet: true);
    }

    /** Set the chart title. */
    public function withTitle(?string $title = null, Position $position = Position::Top): self
    {
        return $this->copy(title: $title === null ? null : UntrustedText::guard($title), titleSet: true, titlePosition: $position);
    }

    /** Set the title position separately. */
    public function withTitlePosition(Position $position): self
    {
        return $this->copy(titlePosition: $position);
    }

    /** Set the X-axis label (rendered at bottom). */
    public function withXLabel(?string $label = null): self
    {
        return $this->copy(xLabel: $label === null ? null : UntrustedText::guard($label), xLabelSet: true);
    }

    /** Set the Y-axis label (prepended to each line). */
    public function withYLabel(?string $label = null): self
    {
        return $this->copy(yLabel: $label === null ? null : UntrustedText::guard($label), yLabelSet: true);
    }

    /**
     * Set legend items directly (label + color pairs).
     *
     * @param list<array{label: string, color: string}> $items
     */
    public function withLegendItems(array $items): self
    {
        return $this->copy(legendItems: UntrustedText::guardItems($items));
    }

    // ─── Short-form Aliases ─────────────────────────────────────────────

    /** @param iterable<Bar|array{string,float|int}> $bars */
    public function bars(iterable $bars): self        { return $this->withBars($bars); }
    public function size(int $w, int $h): self        { return $this->withSize($w, $h); }
    public function min(?float $m): self              { return $this->withMin($m); }
    public function max(?float $m): self              { return $this->withMax($m); }
    public function showLabels(bool $on = true): self { return $this->withShowLabels($on); }
    public function horizontal(bool $on = true): self { return $this->withHorizontal($on); }
    public function axes(bool $on = true): self       { return $this->withAxes($on); }
    /** Short-form alias for {@see withFractionalHeights()}. */
    public function fractional(bool $on = true): self { return $this->withFractionalHeights($on); }
    public function barWidth(?int $width): self       { return $this->withBarWidth($width); }
    public function dataLabels(bool $on = true): self { return $this->withDataLabels($on); }
    public function dataLabelFormat(?\Closure $fn = null): self { return $this->withDataLabelFormatter($fn); }
    public function barGap(?int $gap): self           { return $this->withBarGap($gap); }
    /** Short-form alias for {@see withNoAutoBarWidth()}. */
    public function noAutoBarWidth(bool $on = true): self { return $this->withNoAutoBarWidth($on); }
    /** Short-form alias for {@see withBarColor()}. */
    public function barColor(?\Closure $fn): self    { return $this->withBarColor($fn); }
    public function legend(bool $on = true): self     { return $this->withLegend($on); }
    public function legendPos(Position $pos): self    { return $this->withLegendPosition($pos); }
    /**
     * Dual-form knob: bare `legendIndicator()` reads the rune, an argument
     * (null clears) sets it via {@see withLegendIndicator()}.
     */
    public function legendIndicator(?string $char = null): string|self|null
    {
        return func_num_args() === 0 ? $this->legendIndicatorChar : $this->withLegendIndicator($char);
    }

    public function title(?string $t = null, Position $p = Position::Top): self { return $this->withTitle($t, $p); }
    /** Short-form alias for {@see withTitlePosition()} — Position-suffix deviates to `Pos`, mirroring `legendPos`. */
    public function titlePos(Position $pos): self     { return $this->withTitlePosition($pos); }
    public function xLabel(?string $label = null): self  { return $this->withXLabel($label); }
    public function yLabel(?string $label = null): self  { return $this->withYLabel($label); }
    /** @param list<array{label: string, color: string}> $items */
    public function legendItems(array $items): self   { return $this->withLegendItems($items); }

    // ─── ChartExtras Getters ────────────────────────────────────────────

    public function chartExtrasGetWidth(): int   { return $this->width; }
    public function chartExtrasShowLegend(): bool { return $this->showLegend; }
    /** @return list<array{label: string, color: string}> */
    public function chartExtrasGetLegendItems(): array { return $this->legendItems; }
    public function chartExtrasGetLegendPosition(): Position { return $this->legendPosition; }
    public function chartExtrasGetLegendIndicatorChar(): ?string { return $this->legendIndicatorChar; }
    public function chartExtrasGetTitle(): ?string { return $this->title; }
    public function chartExtrasGetTitlePosition(): Position { return $this->titlePosition; }
    public function chartExtrasGetXLabel(): ?string { return $this->xLabel; }
    public function chartExtrasGetYLabel(): ?string { return $this->yLabel; }

    // ─── Capacity disclosure ────────────────────────────────────────────

    /**
     * How many trailing bars the width/height budget slices away, or
     * null when every bar renders (sugar-charts-005).
     *
     * Before this accessor existed the drop was silent: a 10-bar series
     * in an 8-cell chart painted 8 bars and the reader had no way to
     * tell six from forty had been thrown away. `view()` now prints the
     * same figure as a `+N more` corner note, and this is the
     * machine-readable side of that honesty — callers that would rather
     * disclose in their own chrome (a status line, a tooltip) read it
     * here instead of parsing output.
     *
     * The count is capacity math, not render state: it holds for the
     * chart as configured, whether or not `view()` has run.
     */
    public function hiddenBars(): ?int
    {
        $total = count($this->bars);
        if ($total === 0) {
            return null;
        }
        if ($this->width === 0 || $this->height === 0) {
            return $total;
        }
        // Horizontal charts spend one row per bar, so the height is the
        // capacity; vertical charts share the renderer's own budget math.
        $capacity = $this->horizontal
            ? min($total, $this->height)
            : $this->verticalGeometry()['count'];

        return $capacity < $total ? $total - $capacity : null;
    }

    // ─── Rendering ──────────────────────────────────────────────────────

    /**
     * Empty-data contract: returns '' (no canvas at all) when there are
     * no bars or the dimensions collapse. LineChart instead renders a
     * blank width×height canvas and Sparkline renders spaces — the
     * per-class shapes are pinned by EmptyRenderContractTest.
     */
    public function view(): string
    {
        // CH-34 (sugar-charts-112): compose once, serve repeats from the
        // per-instance memo; mutate paths build new objects and start
        // empty. These renderers have no caller-owned canvas bridge.
        return ColorLadder::guard($this->memoizedRender(fn(): string => $this->composeView()));
    }

    private function composeView(): string
    {
        if ($this->bars === [] || $this->width === 0 || $this->height === 0) {
            return '';
        }

        $chart = $this->renderChart();

        if (!$this->showLegend && $this->title === null && $this->xLabel === null && $this->yLabel === null) {
            return $chart;
        }

        $parts = $this->buildChartWithExtras($chart);
        return implode("\n", $parts);
    }

    public function __toString(): string
    {
        return $this->view();
    }

    /**
     * Render the raw bar chart without legend, title, or labels.
     */
    private function renderChart(): string
    {
        if ($this->bars === [] || $this->width === 0 || $this->height === 0) {
            return '';
        }
        if ($this->horizontal) {
            return $this->renderHorizontal();
        }

        // Drop trailing bars that don't fit the width budget. The budget
        // math lives in {@see verticalGeometry()} so {@see hiddenBars()}
        // discloses exactly the tail the renderer slices away
        // (sugar-charts-005).
        // Resize asymmetry (documented): when the frame shrinks below
        // the bar count, BarChart keeps the FIRST bars while LineChart
        // keeps the LAST samples — bars are an ordered category list,
        // a line chart is usually a time series.
        $geom  = $this->verticalGeometry();
        $bars  = array_slice($this->bars, 0, $geom['count']);
        $count = $geom['count'];
        $gap   = $geom['gap'];
        $colW  = $geom['colW'];

        $values = array_map(static fn(Bar $b): float => $b->value, $bars);
        if ($values === []) {
            return '';
        }

        [$min, $max] = Range::resolve($this->min, $this->max, min(min($values), 0.0), max($values), 'value');
        // sugar-charts-098: all-equal NEGATIVE data made the synthesized
        // v..v+1 range normalize every bar to 0 — an invisible plot of
        // existing data. Adopt Sparkline's steady mid-bar honesty for the
        // constant case. All-equal zero keeps height 0: there, zero is the
        // truth, not a swallowed range.
        $flat = $max === $min && $min < 0.0;
        if ($max === $min) {
            $max = $min + 1.0;
        }

        $renderLabels = $this->showLabels && $this->height >= 2;
        $bodyHeight   = $renderLabels ? $this->height - 1 : $this->height;
        $heights = [];
        $caps    = [];
        foreach ($values as $v) {
            $norm = $flat ? 0.5 : ($v - $min) / ($max - $min);
            $norm = max(0.0, min(1.0, $norm));
            if (!$this->fractionalHeights) {
                $heights[] = (int) round($norm * $bodyHeight);
                $caps[]    = '';
                continue;
            }
            $exact     = $norm * $bodyHeight;
            $whole     = (int) floor($exact);
            $heights[] = $whole;
            $caps[]    = self::topCapRune($exact - $whole);
        }
        $styles = $this->barStyles($bars);

        // Per-column repeat runs are row-invariant — hoist them
        // out of the per-bar loop (lib-reviews-1103 perf m1; the render
        // bytes are identical).
        $fullRun  = str_repeat('█', $colW);
        $blankRun = str_repeat(' ', $colW);
        $gapRun   = $gap > 0 ? str_repeat(' ', $gap) : '';

        $rows = [];
        for ($row = $bodyHeight; $row >= 1; $row--) {
            $line = $this->showAxis ? '┤' : '';
            foreach ($heights as $i => $h) {
                $fill = null;
                if ($h >= $row) {
                    $fill = $fullRun;
                } elseif ($caps[$i] !== '' && $h + 1 === $row) {
                    $fill = str_repeat($caps[$i], $colW);
                }
                // Blank cells stay unstyled so rtrim() still strips them.
                $line .= match (true) {
                    $fill === null => $blankRun,
                    $styles[$i] === null => $fill,
                    default => $styles[$i]->render($fill),
                };
                if ($i !== $count - 1 && $gap > 0) {
                    $line .= $gapRun;
                }
            }
            $rows[] = rtrim($line);
        }
        if ($this->showAxis) {
            $axisLine = '└' . str_repeat('─', max(0, $this->width - 1));
            $rows[] = $axisLine;
        }

        if ($renderLabels) {
            // sugar-charts-017: body rows start with the '┤' gutter and the
            // data-label row pads a matching space — the category row must
            // too, or every bar label sits one column LEFT of its bar.
            $labelRow = $this->showAxis ? ' ' : '';
            foreach ($bars as $i => $bar) {
                $label = self::truncate($bar->label, $colW);
                $label = str_pad($label, $colW, ' ', STR_PAD_RIGHT);
                $labelRow .= $label;
                if ($i !== $count - 1 && $gap > 0) {
                    $labelRow .= str_repeat(' ', $gap);
                }
            }
            $rows[] = rtrim($labelRow);
        }

        // Value labels ride their own top row (the bar grid has no room
        // beside a bar): one cell-run per bar, centered over its column.
        if ($this->showDataLabels) {
            $valueRow = $this->showAxis ? ' ' : '';
            foreach ($bars as $i => $bar) {
                $text  = $this->dataLabelFit($bar, $i, $colW);
                $cell  = Width::padCenter($text, $colW, ' ');
                $valueRow .= $i === 0 ? $cell : str_repeat(' ', $gap) . $cell;
            }
            array_unshift($rows, rtrim($valueRow));
        }

        // sugar-charts-005: the tail the budget sliced away is disclosed,
        // not swallowed — a `+N more` note right-aligned on its own row
        // below the plot (the corner the chart never paints into).
        $note = self::capacityNote(count($this->bars) - $count, $this->width);
        if ($note !== null) {
            $rows[] = $note;
        }

        return implode("\n", $rows);
    }

    /**
     * Bars run left-to-right; one row per bar.
     */
    private function renderHorizontal(): string
    {
        $bars   = $this->bars;
        $count  = min(count($bars), $this->height);
        if ($count === 0) {
            return '';
        }
        $bars   = array_slice($bars, 0, $count);
        $values = array_map(static fn(Bar $b): float => $b->value, $bars);

        [$min, $max] = Range::resolve($this->min, $this->max, min(min($values), 0.0), max($values), 'value');
        // sugar-charts-098 family parity: same steady-mid posture as the
        // vertical path for all-equal negative data.
        $flat = $max === $min && $min < 0.0;
        if ($max === $min) {
            $max = $min + 1.0;
        }

        $labelGutter = 0;
        if ($this->showLabels) {
            foreach ($bars as $b) {
                $labelGutter = max($labelGutter, Width::string($b->label));
            }
            $labelGutter = min($labelGutter, max(1, intdiv($this->width, 3)));
        }
        $axisCol = $this->showAxis ? 1 : 0;
        $barWidth = max(0, $this->width - $labelGutter - ($this->showLabels ? 1 : 0) - $axisCol);

        $styles = $this->barStyles($bars);
        $rows = [];
        foreach ($bars as $i => $bar) {
            $norm = $flat ? 0.5 : ($bar->value - $min) / ($max - $min);
            $norm = max(0.0, min(1.0, $norm));
            $cap  = '';
            if ($this->fractionalHeights) {
                $exact  = $norm * $barWidth;
                $filled = (int) floor($exact);
                $cap    = self::rightCapRune($exact - $filled);
            } else {
                $filled = (int) round($norm * $barWidth);
            }
            $row = '';
            if ($this->showLabels) {
                $label = self::truncate($bar->label, $labelGutter);
                $row .= Width::padRight($label, $labelGutter, ' ') . ' ';
            }
            if ($this->showAxis) {
                $row .= '├';
            }
            $body = str_repeat('█', $filled) . $cap;
            $row .= $body !== '' && $styles[$i] !== null ? $styles[$i]->render($body) : $body;
            // Value labels trail the bar when the width budget allows
            // (the cell geometry is known without re-measuring the
            // styled run): gutter + separator + axis + bar cells.
            if ($this->showDataLabels) {
                $printed = $labelGutter + ($this->showLabels ? 1 : 0) + $axisCol + $filled + ($cap !== '' ? 1 : 0);
                $room    = $this->width - $printed - 1;
                if ($room >= 1) {
                    $row .= ' ' . $this->dataLabelFit($bar, $i, $room);
                }
            }
            $rows[] = rtrim($row);
        }
        // sugar-charts-005: same disclosure law on the horizontal path —
        // rows are the capacity, so a chart taller than its bar budget
        // says how many bars the frame ate.
        $note = self::capacityNote(count($this->bars) - $count, $this->width);
        if ($note !== null) {
            $rows[] = $note;
        }
        return implode("\n", $rows);
    }

    // ─── Helpers ────────────────────────────────────────────────────────

    /**
     * Render a bar's value as its data label text: through
     * {@see $dataLabelFormatter} when set, else the default
     * integral-or-trimmed-2dp form.
     */
    private function dataLabel(Bar $bar, int $i): string
    {
        if ($this->dataLabelFormatter !== null) {
            // CH-1 (M15): guard-then-budget — truncate alone left bidi
            // overrides and the U+E000/E001 sentinels intact.
            return UntrustedText::guard((string) ($this->dataLabelFormatter)($bar, $i));
        }
        return self::defaultDataLabel($bar->value);
    }

    /**
     * Default value text: whole numbers print bare (12, not 12.00);
     * fractional values print up to 2dp with trailing zeros trimmed.
     * `number_format` with an explicit dot separator (sugar-charts-045) —
     * `sprintf('%.2f')` honours LC_NUMERIC, so a de_DE host would render
     * `3,14` and the zero-strip would mis-fire. Same cure as
     * Heatmap.php's formatter; note rounding is half-away-from-zero, a
     * hair from %f's half-even on exact binary halves (0.125 → `0.13`).
     */
    private static function defaultDataLabel(float $value): string
    {
        if ($value === floor($value) && abs($value) < 1.0e15) {
            return (string) (int) $value;
        }
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /**
     * Resolve each rendered bar's style through {@see $barColorFn}; all
     * null when no resolver is set (the byte-identical default path).
     *
     * @param list<Bar> $bars
     * @return list<?Style>
     */
    private function barStyles(array $bars): array
    {
        if ($this->barColorFn === null) {
            return array_fill(0, count($bars), null);
        }
        $styles = [];
        foreach ($bars as $i => $bar) {
            $color = ($this->barColorFn)($bar, $i);
            if ($color !== null && !$color instanceof Color) {
                throw new \UnexpectedValueException(Lang::t('barchart.color_return', [
                    'expected' => Color::class,
                    'given'    => get_debug_type($color),
                ]));
            }
            $styles[] = $color === null ? null : Style::new()->fg($color);
        }
        return $styles;
    }

    /**
     * @param iterable<mixed> $bars
     * @return list<Bar>
     */
    private static function coerceBars(iterable $bars): array
    {
        $out = [];
        foreach ($bars as $key => $value) {
            if ($value instanceof Bar) {
                $out[] = $value;
                continue;
            }
            if (is_array($value) && count($value) === 2 && isset($value[0], $value[1])) {
                self::assertNumericValue($value[1]);
                $out[] = new Bar((string) $value[0], (float) $value[1]);
                continue;
            }
            self::assertNumericValue($value);
            if (is_string($key)) {
                $out[] = new Bar($key, (float) $value);
                continue;
            }
            $out[] = new Bar((string) $key, (float) $value);
        }
        return $out;
    }

    /**
     * Ingestion door (sugar-charts-063): `(float) 'abc'` is 0.0 with a
     * warning only test runtimes escalate — a non-numeric bar value would
     * silently plot at the floor. Reject at the door with the same
     * exception family as the geometry guards. Booleans are non-numeric
     * here by design: data, not coercion bait.
     */
    private static function assertNumericValue(mixed $value): void
    {
        if (!is_numeric($value)) {
            throw new \InvalidArgumentException(Lang::t('barchart.value_numeric', [
                'given' => get_debug_type($value),
            ]));
        }
    }

    private static function truncate(string $s, int $max): string
    {
        if ($max <= 0) {
            return '';
        }
        // Cell-correct cut: codepoint counting desyncs columns on CJK
        // and emoji labels (each is 1 codepoint but 2 terminal cells).
        return Width::truncate($s, $max);
    }

    /**
     * The vertical render budget: how many bars fit, at what gap and
     * column width. Single source of truth for `renderChart()` and
     * `hiddenBars()` (sugar-charts-005) — geometry is computed from the
     * count BEFORE the configured-shape slice and carried out unchanged,
     * exactly as the inline code it replaced did, so pinning the
     * disclosure to this method cannot shift a byte of existing output.
     *
     * @return array{count: int, gap: int, colW: int}
     */
    private function verticalGeometry(): array
    {
        $count      = count($this->bars);
        $withGapMax = intdiv($this->width + 1, 2);
        if ($count > $withGapMax) {
            $maxCount = max(0, min($count, $this->width));
            if ($count > $maxCount) {
                $count = $maxCount;
            }
        }

        if ($this->barGap !== null) {
            $gap = $this->barGap;
        } else {
            $gap = $count > 1 && $this->width >= 2 * $count - 1 ? 1 : 0;
        }
        if ($this->barWidth !== null) {
            $colW = $this->barWidth;
        } elseif (!$this->autoBarWidth) {
            $colW = 1;
        } else {
            $avail = $this->width - ($count - 1) * $gap;
            $colW  = max(1, intdiv($avail, max(1, $count)));
        }

        // sugar-charts-032: the default-geometry guard above cannot see a
        // configured shape — with withBarWidth(2)/withBarGap(2) the run
        // `count*colW + (count-1)*gap` overran the declared width and bars
        // painted past the frame. With an explicit geometry configured,
        // recompute the max renderable count from the configured colW+gap
        // (same budget math, gutter column included) and drop the tail.
        if (($this->barWidth !== null || $this->barGap !== null) && $colW + $gap > 0) {
            $plotW    = max(0, $this->width - ($this->showAxis ? 1 : 0));
            $capacity = intdiv($plotW + $gap, $colW + $gap);
            $count    = min($count, $capacity);
        }

        return ['count' => $count, 'gap' => $gap, 'colW' => $colW];
    }

    /**
     * The `+N more` corner note for a capacity slice (sugar-charts-005),
     * right-aligned inside the declared width so it reads as a margin
     * annotation rather than a data row. Null when nothing is hidden;
     * the compact `+N` form stands in when `+N more` would overrun a
     * narrow frame, and null again when even that cannot fit — a note
     * wider than the chart is its own overflow.
     */
    private static function capacityNote(int $hidden, int $width): ?string
    {
        if ($hidden <= 0) {
            return null;
        }
        foreach (['+%d more', '+%d'] as $format) {
            $note = sprintf($format, $hidden);
            if (Width::of($note) <= $width) {
                return Width::padLeft($note, $width, ' ');
            }
        }

        return null;
    }

    /**
     * A bar's data label budgeted to `$max` cells (sugar-charts-006).
     *
     * The old posture was `Width::truncate()` — a hard cut that turned
     * `1234567` into `123`, a number that is neither the value nor
     * visibly marked as lost. Here: the label as rendered when it fits;
     * else, for the default numeric formatter only, the compact SI form
     * (`1.2M`) which keeps the order of magnitude honest; else the bare
     * ellipsis `…` alone — never an unmarked numeric prefix. A caller
     * that set {@see withDataLabelFormatter()} owns the text, so the
     * renderer never rewrites it to SI; it degrades to the marker.
     */
    private function dataLabelFit(Bar $bar, int $i, int $max): string
    {
        if ($max <= 0) {
            return '';
        }
        $text = $this->dataLabel($bar, $i);
        if (Width::of($text) <= $max) {
            return $text;
        }
        if ($this->dataLabelFormatter === null) {
            $compact = self::siCompact($bar->value);
            if ($compact !== '' && Width::of($compact) <= $max) {
                return $compact;
            }
        }

        return Width::ELLIPSIS;
    }

    /**
     * Compact SI rendering of a value (`1234567` → `1.2M`), or '' when
     * the magnitude has no SI decade to land on. One decimal, trailing
     * zero trimmed; a mantissa that rounds up to 1000 is rejected so the
     * compact form never carries a four-digit prefix into a three-digit
     * unit. `number_format` pins the dot separator against LC_NUMERIC,
     * the same posture as {@see defaultDataLabel()}.
     */
    private static function siCompact(float $value): string
    {
        $abs = abs($value);
        foreach ([[1.0e12, 'T'], [1.0e9, 'G'], [1.0e6, 'M'], [1.0e3, 'k']] as [$scale, $unit]) {
            if ($abs < $scale) {
                continue;
            }
            $text = rtrim(rtrim(number_format($value / $scale, 1, '.', ''), '0'), '.');
            if (abs((float) $text) >= 1000.0) {
                continue;
            }

            return $text . $unit;
        }

        return '';
    }

    /**
     * Eighth-block cap for the partial top cell of a vertical bar: the
     * bottom-eighths ramp U+2581…U+2587 so the fill hugs the bottom edge
     * against the `█` body. `$frac` is the fractional cell (0 ≤ frac < 1);
     * a residual under half an eighth yields '' (blank) to keep float
     * noise from drawing `▁` ghosts, and a residual rounding up to 8/8
     * falls out of the codepoint math as U+2588 (`█`) — a promoted full
     * row.
     */
    private static function topCapRune(float $frac): string
    {
        $eighths = (int) round($frac * 8);
        if ($eighths < 1) {
            return '';
        }
        return mb_chr(0x2581 + min($eighths, 8) - 1, 'UTF-8');
    }

    /**
     * Eighth-block cap for the partial right cell of a horizontal bar:
     * the LEFT-flush ramp U+258F…U+2589 (fill hugging the left edge) so
     * the cap stays contiguous with the `█` body — the right-flush
     * U+2590 family would open a gap. Same blank/promote rules as
     * {@see topCapRune()}.
     */
    private static function rightCapRune(float $frac): string
    {
        $eighths = (int) round($frac * 8);
        if ($eighths < 1) {
            return '';
        }
        return mb_chr(0x2590 - min($eighths, 8), 'UTF-8');
    }

    /**
     * Internal copy-with-overrides helper.
     * Uses flag parameters to distinguish "not passed" from "passed as null".
     *
     * @param list<Bar>                        $bars
     * @param list<array{label: string, color: string}> $legendItems
     */
    /**
     * Palette for legend entries derived from bars. Color-blind-safe
     * order, mirroring LineChart's dataset palette; the bars themselves are
     * colored by withBarColor(), so this rotation is legend-only.
     */
    private const LEGEND_COLORS = ['blue', 'orange', 'green', 'red', 'purple', 'cyan'];

    /**
     * House mutate(): positional copy-with-overrides feeding the constructor
     * (see CALIBER_LEARNINGS.md [convention:sugar-charts] — why not the core
     * Mutable trait). Null means "keep current"; behaviorally identical to a
     * with*-by-positional-args builder.
     */
    private function copy(
        ?array $bars = null,
        ?int $width = null,
        ?int $height = null,
        ?float $min = null,
        bool $minSet = false,
        ?float $max = null,
        bool $maxSet = false,
        ?bool $showLabels = null,
        ?bool $horizontal = null,
        ?bool $showAxis = null,
        ?bool $fractionalHeights = null,
        ?int $barWidth = null,
        bool $barWidthSet = false,
        ?int $barGap = null,
        bool $barGapSet = false,
        ?bool $showLegend = null,
        ?Position $legendPosition = null,
        ?string $legendIndicatorChar = null,
        bool $legendIndicatorCharSet = false,
        ?string $title = null,
        bool $titleSet = false,
        ?Position $titlePosition = null,
        ?string $xLabel = null,
        bool $xLabelSet = false,
        ?string $yLabel = null,
        bool $yLabelSet = false,
        ?array $legendItems = null,
        ?\Closure $barColorFn = null,
        bool $barColorFnSet = false,
        ?bool $autoBarWidth = null,
        ?bool $showDataLabels = null,
        ?\Closure $dataLabelFormatter = null,
        bool $dataLabelFormatterSet = false,
    ): self {
        return new self(
            bars:               $bars               ?? $this->bars,
            width:              $width              ?? $this->width,
            height:             $height             ?? $this->height,
            min:                $minSet ? $min : $this->min,
            max:                $maxSet ? $max : $this->max,
            showLabels:         $showLabels         ?? $this->showLabels,
            horizontal:         $horizontal         ?? $this->horizontal,
            showAxis:           $showAxis           ?? $this->showAxis,
            fractionalHeights:  $fractionalHeights  ?? $this->fractionalHeights,
            barWidth:           $barWidthSet ? $barWidth : ($barWidth ?? $this->barWidth),
            barGap:             $barGapSet ? $barGap : ($barGap ?? $this->barGap),
            showLegend:         $showLegend         ?? $this->showLegend,
            legendPosition:     $legendPosition     ?? $this->legendPosition,
            legendIndicatorChar: ($legendIndicatorCharSet || $legendIndicatorChar !== null) ? $legendIndicatorChar : $this->legendIndicatorChar,
            title:              ($titleSet || $title !== null) ? $title : $this->title,
            titlePosition:      $titlePosition      ?? $this->titlePosition,
            xLabel:             ($xLabelSet || $xLabel !== null) ? $xLabel : $this->xLabel,
            yLabel:             ($yLabelSet || $yLabel !== null) ? $yLabel : $this->yLabel,
            legendItems:        $legendItems        ?? $this->legendItems,
            barColorFn:         $barColorFnSet ? $barColorFn : $this->barColorFn,
            autoBarWidth:       $autoBarWidth       ?? $this->autoBarWidth,
            showDataLabels:     $showDataLabels     ?? $this->showDataLabels,
            dataLabelFormatter: ($dataLabelFormatterSet || $dataLabelFormatter !== null) ? $dataLabelFormatter : $this->dataLabelFormatter,
        );
    }
}
