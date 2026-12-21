<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Legend;

use SugarCraft\Charts\Chart\Position;
use SugarCraft\Charts\Lang;
use SugarCraft\Charts\Support\ColorLadder;
use SugarCraft\Charts\Support\Rune;
use SugarCraft\Charts\Support\UntrustedText;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Style;

/**
 * Renders a chart legend with colored indicators and series labels.
 * Mirrors ntcharts' legend composition (indicator + label rows at a
 * position around the chart).
 *
 * The legend displays each series as a colored indicator (block character)
 * followed by its label. It supports four positions: top, bottom, left,
 * and right relative to the chart area.
 *
 * ```php
 * $legend = Legend::new([
 *     ['label' => 'Series A', 'color' => 'red'],
 *     ['label' => 'Series B', 'color' => 'blue'],
 * ])->withPosition(Position::Bottom);
 *
 * echo $legend->view();
 * ```
 */
final class Legend
{
    /**
     * Indicator glyph as stored after the {@see \SugarCraft\Charts\Support\Rune}
     * ingress door (sugar-charts-013): declared and assigned in the
     * constructor body so only the guarded single-cell value can be stored.
     */
    public readonly string $indicatorChar;
    /** @param list<array{label: string, color: string}> $items */
    private function __construct(
        public readonly array $items,
        public readonly Position $position,
        string $indicatorChar,
        public readonly bool $showBorder,
        public readonly ?int $width,
        public readonly bool $strictColors,
    ) {
        $this->indicatorChar = Rune::cell($indicatorChar, 'legend indicator');
        if ($width !== null && $width < 1) {
            throw new \InvalidArgumentException(Lang::t('legend.width_positive', ['given' => (string) $width]));
        }
        if ($strictColors) {
            foreach ($this->items as $item) {
                if (!self::colorResolves($item['color'])) {
                    throw new \InvalidArgumentException(Lang::t('legend.strict_color', ['color' => $item['color']]));
                }
            }
        }
    }

    /**
     * @param list<array{label: string, color: string}> $items
     */
    public static function new(array $items = []): self
    {
        // sugar-charts-097: default Bottom + no border keeps a bare
        // Legend inside the fixed-width pane; the sidecar overshoot is
        // opt-in via withPosition(Position::Left|Right) / withShowBorder(true).
        return new self(UntrustedText::guardItems(self::assertItems($items)), Position::Bottom, '█', false, null, false);
    }

    /**
     * @param list<array{label: string, color: string}> $items
     */
    public function withItems(array $items): self
    {
        return new self(UntrustedText::guardItems(self::assertItems($items)), $this->position, $this->indicatorChar, $this->showBorder, $this->width, $this->strictColors);
    }

    public function withPosition(Position $position): self
    {
        return new self($this->items, $position, $this->indicatorChar, $this->showBorder, $this->width, $this->strictColors);
    }

    public function withIndicatorChar(string $char): self
    {
        return new self($this->items, $this->position, UntrustedText::guard($char), $this->showBorder, $this->width, $this->strictColors);
    }

    public function withShowBorder(bool $show): self
    {
        return new self($this->items, $this->position, $this->indicatorChar, $show, $this->width, $this->strictColors);
    }

    /**
     * Declare the render width (display cells) the legend must fit into.
     * Stacked (Top/Bottom) rows pack whole items first and drop the rest
     * behind a localized `+N more` disclosure; sidecar (Left/Right) rows
     * budget each item to the width. Null (the default) is unconstrained.
     * SC-HH06 (sugar-charts-013/-017).
     */
    public function withWidth(?int $width): self
    {
        return new self($this->items, $this->position, $this->indicatorChar, $this->showBorder, $width, $this->strictColors);
    }

    /**
     * CI-fixture mode: refuse unknown color names at the door instead of
     * letting the swatch silently degrade to the terminal default
     * foreground. The degradation stays observable without it through
     * {@see degradedItems()}.
     */
    public function withStrictColors(bool $strict = true): self
    {
        return new self($this->items, $this->position, $this->indicatorChar, $this->showBorder, $this->width, $strict);
    }

    /**
     * Item-shape door (sugar-charts-028): every entry must be an assoc row
     * carrying both string keys 'label' and 'color' — the render paths read
     * $item['color'] raw, so a missing key would surface as a PHP Warning
     * plus a coloredIndicator(): argument TypeError instead of one clear
     * domain error at the ingress point.
     *
     * @param array<array-key, mixed> $items
     * @return list<array<string, string>>
     */
    private static function assertItems(array $items): array
    {
        foreach ($items as $index => $item) {
            if (!is_array($item) || !isset($item['label'], $item['color'])
                || !is_string($item['label']) || !is_string($item['color'])) {
                throw new \InvalidArgumentException(Lang::t('legend.item_shape', [
                    'index' => (string) $index,
                    'given' => get_debug_type($item),
                ]));
            }
        }
        return array_values($items);
    }

    // Short-form aliases.
    /** @param list<array{label: string, color: string}> $items */
    public function items(array $items): self       { return $this->withItems($items); }
    /** Short-form alias for {@see withPosition()}. */
    public function position(Position $position): self { return $this->withPosition($position); }
    /** Short-form alias for {@see withIndicatorChar()}. */
    public function indicatorChar(string $char): self { return $this->withIndicatorChar($char); }
    /** Short-form alias for {@see withShowBorder()}. */
    public function showBorder(bool $show): self    { return $this->withShowBorder($show); }
    /** Short-form alias for {@see withWidth()}. */
    public function width(?int $width): self        { return $this->withWidth($width); }
    /** Short-form alias for {@see withStrictColors()}. */
    public function strictColors(bool $strict = true): self { return $this->withStrictColors($strict); }

    public function view(): string
    {
        if ($this->items === []) {
            return '';
        }

        return match ($this->position) {
            Position::Top    => $this->renderTop(),
            Position::Bottom => $this->renderBottom(),
            Position::Left   => $this->renderLeft(),
            Position::Right  => $this->renderRight(),
        };
    }

    public function __toString(): string
    {
        return $this->view();
    }

    private function renderTop(): string
    {
        $line = $this->stackedLine();
        if ($this->showBorder) {
            // borders sized by DISPLAY width — the line carries
            // SGR escapes whose bytes mb_strlen would count. The
            // corners occupy one cell at each end, so the dash run
            // spans the line width minus two and the whole frame is
            // column-aligned with its content row.
            $w = max(0, Width::string($line) - 2);
            return '┌' . str_repeat('─', $w) . '┐' . "\n" . $line . "\n" . '└' . str_repeat('─', $w) . '┘';
        }
        return $line;
    }

    private function renderBottom(): string
    {
        $line = $this->stackedLine();
        if ($this->showBorder) {
            // CH-35 (sugar-charts-014): the bottom position must mirror
            // renderTop's frame math — previously this emitted the TOP
            // corner pair ('┌…┐') at full line width, hanging two
            // columns past the content and lying about which edge was
            // drawn. Same -2 gutter rule as the top frame.
            $w = max(0, Width::string($line) - 2);
            return $line . "\n" . '└' . str_repeat('─', $w) . '┘';
        }
        return $line;
    }

    private function renderLeft(): string
    {
        if ($this->showBorder) {
            return $this->renderSideBox(false);
        }
        $lines = [];
        foreach ($this->items as $item) {
            $lines[] = $this->sideRow($item);
        }
        return implode("\n", $lines);
    }

    private function renderRight(): string
    {
        if ($this->showBorder) {
            return $this->renderSideBox(true);
        }
        $lines = [];
        foreach ($this->items as $item) {
            $lines[] = $this->sideRow($item);
        }
        return implode("\n", $lines);
    }

    /**
     * Bordered box for the Left/Right positions: every content row is
     * padded to the widest one so the closing border lands in a single
     * column, and the box opens with ┌┐ / closes with └┘ corners (the
     * earlier ├┤ tee spelling drew two "middle" joints with no frame
     * above or below them, and the shorter rows' borders came home
     * ragged).
     */
    private function renderSideBox(bool $padInside): string
    {
        $lines = [];
        foreach ($this->items as $item) {
            $content = $this->sideRow($item);
            // The Right gutter pads each row with one space on both sides
            // of the content; Left draws flush.
            $lines[] = $padInside ? ' ' . $content . ' ' : $content;
        }
        $width = max(array_map(fn(string $l): int => Width::string($l), $lines));
        // The dash run spans exactly the padded interior between the two
        // side bars, so corners land over the row ends and the whole box
        // is rectangular (an earlier +2 overhang sat two cells outside
        // every content row).
        $border = fn(string $cornerA, string $cornerB): string =>
            $cornerA . str_repeat('─', $width) . $cornerB;
        $framed = [];
        $framed[] = $border('┌', '┐');
        foreach ($lines as $line) {
            $framed[] = '│' . Width::padRight($line, $width) . '│';
        }
        $framed[] = $border('└', '┘');
        return implode("\n", $framed);
    }

    /**
     * The legend width law (SC-HH06): a declared width is honored with
     * WHOLE items first — items that do not fit are dropped behind a
     * localized `+N more` disclosure — and a per-item budget with a
     * marked (ellipsis) truncation applies only when not even one whole
     * item plus the disclosure fits. A silent mid-word hard clip is
     * never produced, and an item is never dropped without disclosure.
     */
    private function stackedLine(): string
    {
        $parts = [];
        $widths = [];
        foreach ($this->items as $item) {
            $parts[] = $this->coloredIndicator($item['color']) . ' ' . $item['label'];
            // The indicator is a guarded single cell (Rune::cell door)
            // plus the one-space gap — SGR bytes never count.
            $widths[] = 2 + Width::string($item['label']);
        }
        $sep = '  ';
        $n = count($parts);
        $total = array_sum($widths) + strlen($sep) * max(0, $n - 1);
        if ($this->width === null || $total <= $this->width) {
            return implode($sep, $parts);
        }
        // Whole-item packing: the longest prefix that still leaves room
        // for the disclosure of everything it drops.
        for ($k = $n - 1; $k >= 1; $k--) {
            $disclosure = Lang::t('legend.more', ['n' => (string) ($n - $k)]);
            $lineW = array_sum(array_slice($widths, 0, $k)) + strlen($sep) * $k + Width::string($disclosure);
            if ($lineW <= $this->width) {
                return implode($sep, array_slice($parts, 0, $k)) . $sep . $disclosure;
            }
        }
        // Per-item budget: the first item is ellipsis-fitted into what
        // remains after the disclosure; under three cells the gap cannot
        // carry both, so the disclosure steps out and the row alone is
        // budgeted.
        $disclosure = '';
        $budget = $this->width;
        if ($n > 1) {
            $cand = Lang::t('legend.more', ['n' => (string) ($n - 1)]);
            if ($this->width - strlen($sep) - Width::string($cand) >= 3) {
                $disclosure = $cand;
                $budget = $this->width - strlen($sep) - Width::string($cand);
            }
        }
        $first = $this->budgetedPart($this->items[0], $budget);
        return $disclosure === '' ? $first : $first . $sep . $disclosure;
    }

    /** One sidecar row, budgeted to the declared width when one is set. */
    private function sideRow(array $item): string
    {
        return $this->width === null
            ? $this->coloredIndicator($item['color']) . ' ' . $item['label']
            : $this->budgetedPart($item, $this->width);
    }

    /**
     * One item fitted into $budget display cells. The label takes the
     * ellipsis (marker counted in the budget) so the swatch SGR is
     * never clipped itself; under three cells even the gap is gone and
     * the whole item takes a marked head cut.
     *
     * @param array<string, string> $item
     */
    private function budgetedPart(array $item, int $budget): string
    {
        $indicator = $this->coloredIndicator($item['color']);
        if ($budget <= 2) {
            return Width::truncateEllipsis($indicator . ' ' . $item['label'], max(0, $budget), Width::ELLIPSIS);
        }
        return $indicator . ' ' . Width::truncateEllipsis($item['label'], $budget - 2, Width::ELLIPSIS);
    }

    /**
     * Labels of the items whose declared color resolves to neither a
     * known name nor a 3/6-digit hex — the degradation breadcrumb the
     * silent swatch fallback deliberately leaves behind (the swatch
     * still renders, in the terminal default foreground). Pair with
     * {@see withStrictColors()} to turn the same list into a hard
     * refusal for CI fixtures.
     *
     * @return list<string>
     */
    public function degradedItems(): array
    {
        $degraded = [];
        foreach ($this->items as $item) {
            if (!self::colorResolves($item['color'])) {
                $degraded[] = $item['label'];
            }
        }
        return $degraded;
    }

    /** Whether a declared swatch color resolves (name table or 3/6-digit hex). */
    private static function colorResolves(string $color): bool
    {
        return isset(self::COLOR_MAP[$color])
            || preg_match('/^#?[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/', $color) === 1;
    }

    /**
     * Named-color → SGR prefix table. A compile-time class constant (not a
     * method-local static) because the values are fixed ANSI CSI sequences,
     * identical to Ansi::fg16(n)/Ansi::sgr(39).
     */
    private const COLOR_MAP = [
        'red'     => Ansi::CSI . '31m',
        'green'   => Ansi::CSI . '32m',
        'yellow'  => Ansi::CSI . '33m',
        'blue'    => Ansi::CSI . '34m',
        'magenta' => Ansi::CSI . '35m',
        'cyan'    => Ansi::CSI . '36m',
        'white'   => Ansi::CSI . '37m',
        'default' => Ansi::CSI . '39m',
    ];

    /**
     * The swatch color contract as a Style: named colors from the
     * {@see self::COLOR_MAP} table emit their exact ANSI slot, 3/6-digit
     * hex (with or without `#`) goes truecolor, and anything else —
     * unknown names like 'orange', typos — resolves to null so the
     * consumer renders unstyled, EXACTLY like the swatch itself stays
     * default-foreground (sugar-charts-023: a stroke honoring legend
     * colors must be byte-identical to the promise the swatch makes,
     * in both directions). coloredIndicator keeps its own raw wrapping
     * (`3Xm…39m`) for pinned-byte reasons; the COLOR SGR prefixes of the
     * two surfaces match by construction (LegendSwatchContractTest).
     */
    public static function styleForSwatchColor(string $css): ?Style
    {
        $code = self::COLOR_MAP[$css] ?? null;
        if ($code !== null) {
            if ($code === Ansi::CSI . '39m') {
                return null;
            }
            if (preg_match('/(\d+)m$/', $code, $m) === 1) {
                return Style::new()->foreground(Color::ansi((int) $m[1] - 30));
            }
        }
        if (preg_match('/^#?[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/', $css) === 1) {
            return Style::new()->foreground(Color::hex(ltrim($css, '#')));
        }

        return null;
    }

    /**
     * Whether this render pass must emit no color at all — the ladder
     * lives in {@see ColorLadder::suppressed()} since CH-36 so every
     * emitter shares one decision (this class keeps the private seam
     * because coloredIndicator wraps raw CSI outside Style).
     */
    private static function colorSuppressed(): bool
    {
        return ColorLadder::suppressed();
    }

    /**
     * Wrap the indicator with ANSI color codes: named colors hit the
     * COLOR_MAP, 3- and 6-digit hex hits the truecolor path, and
     * anything else (typos, unknown names) renders in the terminal's
     * default foreground. The silent fallback is deliberate: a legend
     * swatch is decorative chrome, and a guessed color would lie harder
     * than the default one. It is no longer invisible: the affected
     * labels surface through {@see degradedItems()}, and
     * {@see withStrictColors()} turns the same finding into a refusal.
     */
    private function coloredIndicator(string $color): string
    {
        if (self::colorSuppressed()) {
            return $this->indicatorChar;
        }

        if (isset(self::COLOR_MAP[$color])) {
            $code = self::COLOR_MAP[$color];
            return $code . $this->indicatorChar . Ansi::sgr(39);
        }

        // shorthand 3-digit hex is a valid CSS color — Color::hex
        // expands 'rgb' → 'rrggbb' itself, so only the gate needed widening.
        if (preg_match('/^#?[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/', $color)) {
            $hex = ltrim($color, '#');
            return Style::new()
                ->foreground(Color::hex($hex))
                ->render($this->indicatorChar);
        }

        return Ansi::sgr(39) . $this->indicatorChar . Ansi::sgr(39);
    }
}
