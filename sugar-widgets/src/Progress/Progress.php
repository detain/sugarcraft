<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Progress;

use SugarCraft\Widgets\Lang;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Core\Util\Width;

/**
 * Static progress bar.
 *
 * ```php
 * echo Progress::new()->withWidth(40)->withPercent(0.42)->view();
 * // ████████████████░░░░░░░░░░░░░░░░░░░░░░  42%
 * ```
 *
 * Each setter returns a new instance; the {@see view()} output adapts to
 * the configured width and runes. A solid {@see $fillColor} renders both
 * the filled and empty cells with the same foreground SGR (downsampled
 * via the supplied {@see ColorProfile}); set it to `null` for plain text.
 *
 * For spring-physics interpolated fills (sugar-spring powered), see
 * {@see AnimatedProgress} — shipped alongside this component.
 *
 * Parity, era-rechecked 2026-12-21 against bubbles tip
 * e209d47ae15d0c36428dbcff20cd39c95d018267: upstream `progress` carries no
 * byte-size display, no beside-bar title, no explicit block height and no
 * unknown-progress state — none of those ever existed at any tag or branch,
 * so the "undocumented subset" hedge is unfounded (sugar-widgets-032). The
 * one real knob delta is upstream `WithScaled` (v2; v1 `WithScaledGradient`),
 * which scales the colour blend to the FILLED portion only — exactly what
 * {@see withGradient()} does unconditionally here. Upstream's default
 * (blend spans the full bar width, revealed as it fills) is ruled not to
 * port: a fourth colour axis on a setting that already has three.
 */
final class Progress
{
    public readonly float $percent;
    public readonly int $width;
    public readonly string $fullChar;
    public readonly string $emptyChar;
    public readonly bool $showPercent;
    public readonly ?Color $fillColor;
    public readonly ?Color $emptyColor;
    public readonly ColorProfile $profile;
    public readonly ?Color $gradientStart;
    public readonly ?Color $gradientEnd;
    public readonly string $percentFormat;
    public readonly bool $showValue;
    public readonly string $showValueFormat;
    public readonly ProgressRenderMode $renderMode;

    /** @var list<Color> */
    public readonly array $gradientStops;

    /** @var ?\Closure(int, int, float): Color */
    private readonly ?\Closure $colorFunc;

    /**
     * Private on purpose (W-09): the sixteen flat positional slots share
     * types, so `new Progress(50, 20, 'x', 'y', …)` silently mis-assigned.
     * A direct `new Progress(...)` now fails with PHP's "Call to private
     * Progress::__construct()" Error; the only door is {@see self::new()}
     * plus `with*()`, e.g. `Progress::new(0.5)->withWidth(20)->withRunes('#', '.')`.
     */
    private function __construct(
        float $percent = 0.0,
        int $width = 40,
        string $fullChar = '█',
        string $emptyChar = '░',
        bool $showPercent = true,
        ?Color $fillColor = null,
        ?Color $emptyColor = null,
        ColorProfile $profile = ColorProfile::TrueColor,
        ?Color $gradientStart = null,
        ?Color $gradientEnd = null,
        string $percentFormat = '%3d%%',
        bool $showValue = false,
        string $showValueFormat = '%d/%d',
        ProgressRenderMode $renderMode = ProgressRenderMode::Block,
        array $gradientStops = [],
        ?\Closure $colorFunc = null,
    ) {
        if ($width < 0) {
            throw new \InvalidArgumentException(Lang::t('progress.width_nonneg'));
        }
        $this->percent = self::checkPercent($percent);
        $this->width = $width;
        $this->fullChar = self::checkRune(self::sanitizeRune($fullChar));
        $this->emptyChar = self::checkRune(self::sanitizeRune($emptyChar));
        $this->showPercent = $showPercent;
        $this->fillColor = $fillColor;
        $this->emptyColor = $emptyColor;
        $this->profile = $profile;
        $this->gradientStart = $gradientStart;
        $this->gradientEnd = $gradientEnd;
        $this->percentFormat = self::checkFormat($percentFormat, 1, Lang::t('progress.bad_percent_format'));
        $this->showValue = $showValue;
        $this->showValueFormat = self::checkFormat($showValueFormat, 2, Lang::t('progress.bad_value_format'));
        $this->renderMode = $renderMode;
        $this->gradientStops = array_values($gradientStops);
        $this->colorFunc = $colorFunc;
    }

    /**
     * Construct a fresh instance, optionally pre-filled to `$percent`
     * (0..1). The site once advertised `Progress::new(0.42)` before this
     * factory took any argument (C2) — it now does, matching the docs.
     *
     * @throws \InvalidArgumentException when `$percent` is above 1.0 — the
     *         ctor is the single ingress, so the factory carries the same
     *         scale gate as {@see withPercent()} (sugar-widgets-028).
     */
    public static function new(float $percent = 0.0): self
    {
        return new self($percent);
    }

    /**
     * Fold a ratio into 0..1. NaN is treated as 0.0, not 1.0: the raw
     * max/min ladder would leave NaN untouched by min() and render the
     * full bar for a corrupted measurement (m1).
     */
    private static function clampPercent(float $v): float
    {
        return is_nan($v) ? 0.0 : max(0.0, min(1.0, $v));
    }

    /**
     * The percent gate at ctor ingress (sugar-widgets-028): a value above
     * 1.0 is almost always the 0-100 scale mistake — `withPercent(42.0)`
     * where 42% means `withPercent(0.42)` — and used to fold silently into
     * a full bar. It throws now, naming both spellings. Below zero still
     * folds through clampPercent: a rounding overshoot under 0 is not a
     * scale mistake, and NaN keeps its m1 law.
     */
    private static function checkPercent(float $v): float
    {
        if ($v > 1.0) {
            throw new \InvalidArgumentException(Lang::t('progress.percent_scale', [
                'value'    => var_export($v, true),
                'fraction' => var_export($v / 100, true),
            ]));
        }
        return self::clampPercent($v);
    }

    /**
     * Bar runes ride inside host frames that may carry mouse zones, so
     * forged U+E000/U+E001 sentinels and 8-bit C1 introducers must not
     * survive the ingress (fleet marked-frames policy, C3/M20).
     */
    private static function sanitizeRune(string $rune): string
    {
        return Sanitize::untrustedForMarkedFrames(Sanitize::controlChars($rune));
    }

    /**
     * The bar geometry counts one cell per rune (filledCells × rune), so a
     * wide glyph silently doubles the frame past the configured width.
     * Rejected at the ctor — the single ingress every `with*()` funnels
     * through — so `view()` can trust the stored rune (M59).
     */
    private static function checkRune(string $rune): string
    {
        if (Width::string($rune) !== 1) {
            throw new \InvalidArgumentException(Lang::t('progress.rune_cell_width'));
        }
        return $rune;
    }

    /**
     * Stored formats are parsed at the boundary: a trial sprintf with the
     * exact arity `view()` feeds (one int at :298, two ints at :365), so a
     * bad specifier raises a typed error here — never a ValueError or
     * ArgumentCountError mid-frame at render time (the lib's own M21
     * Paginator::withArabicFormat pattern).
     */
    private static function checkFormat(string $fmt, int $argc, string $message): string
    {
        try {
            vsprintf($fmt, array_fill(0, $argc, 0));
        } catch (\ValueError | \ArgumentCountError) {
            throw new \InvalidArgumentException($message);
        }
        return $fmt;
    }

    /**
     * New bar at `$p` — a ratio on the 0..1 scale, not a 0-100 percent.
     *
     * @throws \InvalidArgumentException when `$p` is above 1.0: the value
     *         reads as the 0-100 scale mistake (withPercent(42.0) where
     *         42% means withPercent(0.42)) and used to render a silent
     *         full bar (sugar-widgets-028).
     */
    public function withPercent(float $p): self
    {
        return $this->mutate(percent: $p);
    }

    /**
     * Increase percent by delta, SATURATING at 1.0 — the bubbles clamp,
     * folded here rather than through withPercent() so a nudge on a full
     * bar never trips the scale gate: an arithmetic overshoot is not the
     * 0-100 scale mistake (sugar-widgets-028).
     *
     * Mirrors charmbracelet/bubbles `IncrPercent`.
     */
    public function incrPercent(float $delta): self
    {
        return $this->mutate(percent: self::clampPercent($this->percent + $delta));
    }

    /**
     * Decrease percent by delta, saturating at 0.0 — see
     * {@see incrPercent()} for why the delta verbs fold instead of throwing.
     *
     * Mirrors charmbracelet/bubbles `DecrPercent`.
     */
    public function decrPercent(float $delta): self
    {
        return $this->mutate(percent: self::clampPercent($this->percent - $delta));
    }

    /**
     * Bar width in cells; 0 collapses the bar to its label (N3). The
     * promise is BAR GEOMETRY only: a percent/value suffix is priced
     * on top (sugar-widgets-054, bubbles parity) — Block reserves cells
     * for the bare percent but a value suffix always extends the row
     * past `n`, and Slim yields only while the percent fits. Use
     * {@see viewWidth()} for the honest total measurement, or budget
     * `width >= n + 6` when a suffix is on.
     */
    public function withWidth(int $w): self        { return $this->mutate(width: $w); }

    /**
     * Fill/empty bar runes. Honoured by `Block` renders only — Line and
     * Slim carry fixed glyphs (see the {@see withRenderMode()} feature
     * matrix).
     *
     * @throws \InvalidArgumentException when either rune is not exactly
     *         one display cell wide (rejected at ingress).
     */
    public function withRunes(string $full, string $empty): self
    {
        return $this->mutate(
            fullChar: self::sanitizeRune($full),
            emptyChar: self::sanitizeRune($empty),
        );
    }
    public function withShowPercent(bool $show): self { return $this->mutate(showPercent: $show); }
    public function withShowValue(bool $show, ?string $format = null): self
    {
        return $this->mutate(showValue: $show, showValueFormat: $format ?? $this->showValueFormat);
    }
    public function withFillColor(?Color $c): self    { return $this->mutate(fillColor: $c, fillColorSet: true); }
    public function withEmptyColor(?Color $c): self   { return $this->mutate(emptyColor: $c, emptyColorSet: true); }
    public function withColorProfile(ColorProfile $p): self { return $this->mutate(profile: $p); }

    /**
     * Render a smooth gradient across the filled cells from `$start`
     * to `$end`. Mirrors charmbracelet/bubbles `WithGradient`. Overrides any flat
     * `fillColor` set previously. Pass either side as null to clear
     * the gradient and revert to the flat fill colour.
     */
    public function withGradient(?Color $start, ?Color $end): self
    {
        return $this->mutate(
            gradientStart: $start, gradientStartSet: true,
            gradientEnd: $end, gradientEndSet: true,
        );
    }

    /**
     * Disable gradient rendering and fall back to a flat `$color`.
     * Mirrors charmbracelet/bubbles `WithSolidFill`.
     */
    public function withSolidFill(Color $color): self
    {
        return $this->mutate(
            fillColor: $color, fillColorSet: true,
            gradientStart: null, gradientStartSet: true,
            gradientEnd: null, gradientEndSet: true,
        );
    }

    /**
     * Default rainbow gradient (cyan → magenta) — quick way to get a
     * playful look without picking colours by hand.
     */
    public function withDefaultGradient(): self
    {
        return $this->withGradient(Color::hex('#5fafff'), Color::hex('#ff5fd2'));
    }

    /**
     * Multi-stop colour gradient. Two or more {@see Color}s are evenly
     * distributed across the bar's filled cells; pairs of adjacent
     * stops drive linear blends. Mirrors charmbracelet/bubbles
     * `WithColors(...colors)`. Honoured by `Block` renders only — see
     * the {@see withRenderMode()} feature matrix.
     *
     * Passing a single colour acts like {@see withSolidFill()};
     * passing zero clears every gradient setting.
     */
    public function withColors(Color ...$colors): self
    {
        if ($colors === []) {
            return $this->mutate(
                gradientStops: [], gradientStopsSet: true,
                gradientStart: null, gradientStartSet: true,
                gradientEnd: null, gradientEndSet: true,
            );
        }
        if (count($colors) === 1) {
            return $this->withSolidFill($colors[0]);
        }
        return $this->mutate(
            gradientStops: array_values($colors), gradientStopsSet: true,
            // Mirror the first/last stops onto the legacy fields for
            // back-compat — callers that read $gradientStart/End get
            // sensible values.
            gradientStart: $colors[0],                 gradientStartSet: true,
            gradientEnd:   $colors[count($colors) - 1], gradientEndSet: true,
        );
    }

    /**
     * Closure invoked per filled cell to produce a {@see Color}:
     * `fn(int $cell, int $filledCells, float $percent, int $barWidth): Color`.
     * Wins over every other colour setting when set. Mirrors charmbracelet/bubbles
     * upstream `WithColorFunc`.
     *
     * `$filledCells` is the FILLED count, not the bar width — so the
     * fourth arg carries the bar's true cell width (filled + empty,
     * after any percent suffix is reserved). That gives btop's
     * position COLOURING — cell `$i` at `round(($i + 1) * 100 / $barWidth)`
     * through a 101-stop ramp — but not its fill count (Progress fills
     * `round(percent * width)` cells); for exact btop fill use sugar-dashboard
     * `Meter::withGradient(..., positionWise: true)`. The arg is appended, so existing three-param closures keep
     * working (PHP drops surplus args to user closures).
     *
     * Pass `null` to clear. Honoured by `Block` renders only — see the
     * {@see withRenderMode()} feature matrix.
     */
    public function withColorFunc(?\Closure $fn): self
    {
        return $this->mutate(colorFunc: $fn, colorFuncSet: true);
    }

    /**
     * Custom format string for the percent suffix. Receives the
     * 0-100 integer via printf, e.g. `'%3d%%'` (default), `'%5.1f%%'`,
     * or `'(%d%%)'`. Mirrors charmbracelet/bubbles `PercentFormat`.
     *
     * @throws \InvalidArgumentException when the format is not a valid
     *         sprintf consuming one integer — checked at store time so
     *         `view()` never throws mid-frame.
     */
    public function withPercentFormat(string $fmt): self
    {
        return $this->mutate(percentFormat: $fmt);
    }

    /**
     * Set the render mode for the progress bar.
     * Mirrors charmbracelet/bubbles `ProgressBar` render modes +
     * ratatui's LineGauge variants.
     *
     * Feature matrix (sugar-widgets-041 announced; per-cell colouring
     * in Line/Slim is a future ruling, NOT silently withheld):
     * - `Block` — honours everything: custom {@see withRunes()},
     *   {@see withGradient()}/{@see withColorFunc()}, solid colours,
     *   percent and value suffixes.
     * - `Line`  — fixed ━/─ (U+2501/U+2500) glyphs; solid
     *   fill/empty colours honoured, NO percent text and the gradient,
     *   colorFunc and custom runes are ignored.
     * - `Slim`  — fixed ▌/▒ (U+258C/U+2592) glyphs; solid colours and
     *   the percent suffix honoured; custom runes, gradient and
     *   colorFunc are ignored.
     */
    public function withRenderMode(ProgressRenderMode $mode): self
    {
        return $this->mutate(renderMode: $mode);
    }

    /**
     * Render the bar at an explicit percent (0..1) without mutating state
     * — the call funnels through withPercent(), so it carries the same
     * 0-100 scale gate (sugar-widgets-028).
     *
     * Mirrors charmbracelet/bubbles `ViewAs` — the hedge that this symbol
     * was "not found in the upstream API" is disproved by the 2026-12-21
     * era recheck against bubbles tip e209d47ae15d0c36428dbcff20cd39c95d018267:
     * `Model.ViewAs(percent)` is live upstream (v1.0.1 and v2.x alike), so
     * the cite stands (sugar-widgets-052).
     */
    public function viewAs(float $percent): string
    {
        return $this->withPercent($percent)->view();
    }

    /**
     * Shared bar-layout geometry for the Line/Slim/Block branches of
     * {@see view()} (E743): the formatted percent suffix, whether it
     * fits inside the configured width, and the filled/empty cell split
     * of the bar. One compute site so the rounding and fit rules can
     * never drift between the render modes.
     *
     * `$withPercentSuffix` gates the suffix formatting itself — Line
     * mode never renders percent text, so it never formats the suffix
     * (stored `percentFormat` is validated at ingress either way).
     * `$reserveSuffix` decides
     * whether the bar yields cells to the suffix: Slim always does
     * when it fits; Block only when the suffix is the bare percent
     * (value suffixes deliberately overflow past the configured width).
     *
     * @return array{pctText:string,percentFits:bool,filledCells:int,emptyCells:int}
     */
    private function computeBarLayout(bool $withPercentSuffix, bool $reserveSuffix): array
    {
        $pctText = '';
        $suffixCells = 0;
        $percentFits = false;
        if ($withPercentSuffix && $this->showPercent) {
            // The suffix " 100%" claims ~5+ cells; rather than guess its
            // length, format it once and use its measured width.
            $pctText = sprintf($this->percentFormat, (int) round($this->percent * 100));
            $suffixCells = Width::string($pctText) + 1;
            $percentFits = $this->width > $suffixCells;
        }
        $barWidth = $reserveSuffix && $percentFits
            ? $this->width - $suffixCells
            : $this->width;
        $filledCells = (int) round($this->percent * $barWidth);
        return [
            'pctText'     => $pctText,
            'percentFits' => $percentFits,
            'filledCells' => $filledCells,
            'emptyCells'  => $barWidth - $filledCells,
        ];
    }

    /** Render the component as a multi-line ANSI string. */
    public function view(): string
    {
        // Handle Line render mode: filled ━ (U+2501), empty ─ (U+2500), no percent text.
        if ($this->renderMode === ProgressRenderMode::Line) {
            $layout = $this->computeBarLayout(withPercentSuffix: false, reserveSuffix: false);
            $full = str_repeat("\xe2\x94\x81", $layout['filledCells']); // ━ U+2501
            $empty = str_repeat("\xe2\x94\x80", $layout['emptyCells']); // ─ U+2500
            if ($this->fillColor !== null) {
                $full = $this->fillColor->toFg($this->profile) . $full . Ansi::reset();
            }
            if ($this->emptyColor !== null) {
                $empty = $this->emptyColor->toFg($this->profile) . $empty . Ansi::reset();
            }
            return $full . $empty;
        }

        // Handle Slim render mode: filled ▌, empty ▒, with percent text.
        if ($this->renderMode === ProgressRenderMode::Slim) {
            $layout = $this->computeBarLayout(withPercentSuffix: true, reserveSuffix: true);
            $full = str_repeat("\xe2\x96\x8c", $layout['filledCells']); // ▌ U+258C
            $empty = str_repeat("\xe2\x96\x92", $layout['emptyCells']); // ▒ U+2592
            if ($this->fillColor !== null) {
                $full = $this->fillColor->toFg($this->profile) . $full . Ansi::reset();
            }
            if ($this->emptyColor !== null) {
                $empty = $this->emptyColor->toFg($this->profile) . $empty . Ansi::reset();
            }

            $bar = $full . $empty;
            if (!$layout['percentFits']) {
                return $bar;
            }
            return $bar . ' ' . $layout['pctText'];
        }

        // Block mode: the bar yields cells to the percent suffix only when
        // the suffix is the bare percent. When showValue is on, the bar
        // stays at full width and the value suffix (with optional percent
        // in parentheses) overflows past the configured width by design.
        $layout = $this->computeBarLayout(
            withPercentSuffix: true,
            reserveSuffix: $this->showPercent && !$this->showValue,
        );
        $pctText = $layout['pctText'];
        $showSuffix = $layout['percentFits'];

        // Calculate value text (current/total) when showValue is enabled.
        $valueText = '';
        if ($this->showValue) {
            $current = (int) round($this->percent * $this->width);
            $valueText = sprintf($this->showValueFormat, $current, $this->width);
        }

        // Build the full suffix text to display.
        $fullSuffixText = '';
        if ($this->showPercent && $this->showValue) {
            // Both shown: percent first, value in parentheses after.
            $fullSuffixText = $pctText . ' (' . $valueText . ')';
        } elseif ($this->showPercent) {
            $fullSuffixText = $pctText;
        } elseif ($this->showValue) {
            // Value only: bar stays at full width, suffix appends after.
            $fullSuffixText = $valueText;
            $showSuffix = true;
        }

        $filledCells = $layout['filledCells'];
        $emptyCells  = $layout['emptyCells'];

        // Precedence (highest first): colorFunc > multi-stop gradient
        // > 2-stop gradient > flat fillColor > no colour.
        if ($this->colorFunc !== null && $filledCells > 0) {
            $full = $this->renderColorFunc($filledCells, $filledCells + $emptyCells);
        } elseif (count($this->gradientStops) >= 2 && $filledCells > 0) {
            $full = $this->renderMultiStopGradient($filledCells);
        } elseif ($this->gradientStart !== null && $this->gradientEnd !== null && $filledCells > 0) {
            $full = $this->renderGradient($filledCells);
        } else {
            $full = str_repeat($this->fullChar, $filledCells);
            if ($this->fillColor !== null) {
                $full = $this->fillColor->toFg($this->profile) . $full . Ansi::reset();
            }
        }

        $empty = str_repeat($this->emptyChar, $emptyCells);
        if ($this->emptyColor !== null) {
            $empty = $this->emptyColor->toFg($this->profile) . $empty . Ansi::reset();
        }

        $bar = $full . $empty;
        if (!$showSuffix) {
            return $bar;
        }
        return $bar . ' ' . $fullSuffixText;
    }

    /**
     * Paint `$cells` filled glyphs with per-cell colour blended from
     * `$gradientStart` (cell 0) to `$gradientEnd` (cell N-1).
     */
    private function renderGradient(int $cells): string
    {
        if ($cells <= 0 || $this->gradientStart === null || $this->gradientEnd === null) {
            return '';
        }
        $out = '';
        for ($i = 0; $i < $cells; $i++) {
            $t = $cells === 1 ? 0.0 : $i / ($cells - 1);
            $c = $this->gradientStart->blend($this->gradientEnd, $t);
            $out .= $c->toFg($this->profile) . $this->fullChar . Ansi::reset();
        }
        return $out;
    }

    /**
     * Render `$cells` filled glyphs across N evenly-spaced colour
     * stops. Each cell's colour is the linear blend of its bracketing
     * pair of stops.
     */
    private function renderMultiStopGradient(int $cells): string
    {
        $stops = $this->gradientStops;
        $n = count($stops);
        if ($cells <= 0 || $n < 2) {
            return '';
        }
        $out = '';
        $segments = $n - 1;
        for ($i = 0; $i < $cells; $i++) {
            $t = $cells === 1 ? 0.0 : $i / ($cells - 1);
            $segPos = $t * $segments;
            $segIdx = (int) floor($segPos);
            if ($segIdx >= $segments) {
                $segIdx = $segments - 1;
            }
            $localT = $segPos - $segIdx;
            $c = $stops[$segIdx]->blend($stops[$segIdx + 1], $localT);
            $out .= $c->toFg($this->profile) . $this->fullChar . Ansi::reset();
        }
        return $out;
    }

    /**
     * Render `$cells` filled glyphs by invoking the user's colour
     * closure for each. Closure shape:
     * `fn(int $cell, int $filledCells, float $percent, int $barWidth): Color`.
     */
    private function renderColorFunc(int $cells, int $barWidth): string
    {
        if ($cells <= 0 || $this->colorFunc === null) {
            return '';
        }
        $out = '';
        for ($i = 0; $i < $cells; $i++) {
            /** @var Color $c */
            $c = ($this->colorFunc)($i, $cells, $this->percent, $barWidth);
            if (!$c instanceof Color) {
                // A closure returning anything else dies here with a named,
                // typed error — not as a cryptic `toFg() on string` fatal
                // mid-frame (M62).
                throw new \InvalidArgumentException(Lang::t('progress.color_func_type'));
            }
            $out .= $c->toFg($this->profile) . $this->fullChar . Ansi::reset();
        }
        return $out;
    }

    private function mutate(
        ?float $percent = null,
        ?int $width = null,
        ?string $fullChar = null,
        ?string $emptyChar = null,
        ?bool $showPercent = null,
        ?Color $fillColor = null, bool $fillColorSet = false,
        ?Color $emptyColor = null, bool $emptyColorSet = false,
        ?ColorProfile $profile = null,
        ?Color $gradientStart = null, bool $gradientStartSet = false,
        ?Color $gradientEnd = null, bool $gradientEndSet = false,
        ?string $percentFormat = null,
        ?bool $showValue = null,
        ?string $showValueFormat = null,
        ?ProgressRenderMode $renderMode = null,
        ?array $gradientStops = null, bool $gradientStopsSet = false,
        ?\Closure $colorFunc = null, bool $colorFuncSet = false,
    ): self {
        return new self(
            percent:        $percent       ?? $this->percent,
            width:          $width         ?? $this->width,
            fullChar:       $fullChar      ?? $this->fullChar,
            emptyChar:      $emptyChar     ?? $this->emptyChar,
            showPercent:    $showPercent   ?? $this->showPercent,
            fillColor:      $fillColorSet  ? $fillColor      : $this->fillColor,
            emptyColor:     $emptyColorSet ? $emptyColor     : $this->emptyColor,
            profile:        $profile       ?? $this->profile,
            gradientStart:  $gradientStartSet ? $gradientStart : $this->gradientStart,
            gradientEnd:    $gradientEndSet   ? $gradientEnd   : $this->gradientEnd,
            percentFormat:  $percentFormat ?? $this->percentFormat,
            showValue:      $showValue     ?? $this->showValue,
            showValueFormat: $showValueFormat ?? $this->showValueFormat,
            renderMode:     $renderMode    ?? $this->renderMode,
            gradientStops:  $gradientStopsSet ? ($gradientStops ?? []) : $this->gradientStops,
            colorFunc:      $colorFuncSet  ? $colorFunc       : $this->colorFunc,
        );
    }

    public function __toString(): string
    {
        return $this->view();
    }

    /** Reported visible cell width of the rendered view (handy for layout). */
    public function viewWidth(): int
    {
        return Width::string($this->view());
    }
}
