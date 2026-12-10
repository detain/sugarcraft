<?php

declare(strict_types=1);

namespace SugarCraft\Top\Panel\Ipmi;

use SugarCraft\Charts\Plot\Braille\DualSampleGraph;
use SugarCraft\Top\Panel\Gfx\TintedGraph;
use SugarCraft\Top\View\Ink;

/**
 * The draw over time under the power gauge: a braille area chart, two
 * samples per cell (newest at the right edge), filled up to each sample,
 * each row coloured by its height along a theme gradient (the top rows
 * are the hot end), with a dotted graph_bg baseline where no sample is
 * yet.
 *
 * P3-11c (2026-12-09): rebuilt on the canonical sugar-charts
 * {@see DualSampleGraph} engine through {@see TintedGraph} instead of a
 * local dot-stack. The engine's btop quantization (single-precision
 * scaling with the +0.3 floor bias) and raw-pair cell colouring replace
 * the hand-rolled round(f*4) levels and quantised-step colours; empty
 * cells keep btop's graph_bg underlay law (inactive_fg), which is what
 * the rest of the app's graphs already paint.
 */
final class PowerHistory
{
    private function __construct()
    {
    }

    /**
     * A one-row braille sparkline, two samples per cell, newest at the
     * right; each cell coloured along `$gradient` by its higher sample's
     * place between `$low` and `$high`.
     *
     * @param list<float> $values oldest first
     */
    public static function spark(Ink $ink, int $width, array $values, float $low, float $high, string $gradient): string
    {
        if ($width < 1) {
            return '';
        }

        return TintedGraph::lines(self::graph($ink, $width, 1, $values, $high - $low, $low, $gradient), $ink, $gradient, true)[0];
    }

    /**
     * `$height` SGR rows of exactly `$width` cells.
     *
     * @param list<float> $values oldest first
     * @return list<string>
     */
    public static function render(Ink $ink, int $width, int $height, array $values, float $scale, string $gradient = 'cpu'): array
    {
        if ($width < 1 || $height < 1) {
            return [];
        }

        return \array_slice(
            TintedGraph::lines(self::graph($ink, $width, $height, $values, $scale, 0.0, $gradient), $ink, $gradient, true),
            0,
            $height
        );
    }

    /**
     * The canonical engine armed with percent-scaled samples: values are
     * windowed to the newest 2*width columns, mapped to integer percents
     * over `$span` from `$base`, and pre-padded with one zero on an odd
     * count so the newest sample keeps btop's right-edge half-cell
     * cadence (the engine drops the leading half-pair of an odd run
     * through its swap buffer instead).
     *
     * @param list<float> $values oldest first
     */
    private static function graph(Ink $ink, int $width, int $height, array $values, float $span, float $base, string $gradient): DualSampleGraph
    {
        $window = \array_slice($values, -2 * $width);
        $scale = max(1e-9, $span);
        $samples = [];
        foreach ($window as $v) {
            $f = max(0.0, min(1.0, ($v - $base) / $scale));
            $samples[] = (int) round($f * 100);
        }

        return DualSampleGraph::new($width, $height, DualSampleGraph::FAMILY_BRAILLE, false, true, 100, 0)
            ->withData(...$samples);
    }
}
