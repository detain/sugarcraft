<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Histogram;

use InvalidArgumentException;

use function array_map;
use function array_unique;
use function array_values;
use function ceil;
use function count;
use function implode;
use function max;
use function min;
use function sort;
use function sqrt;

use SugarCraft\Charts\Lang;
use SugarCraft\Charts\Support\Finite;
use SugarCraft\Charts\Support\UntrustedText;
use SugarCraft\Charts\Support\MemoizesRender;

/**
 * Histogram: bins a sample list into counts and paints them as bars.
 *
 * Original work (upstream charts ships no histogram). The binning contract
 * is the documented half of the surface:
 *
 *  - Explicit edges (`withBinEdges`) are NORMALISED (dedupe + sort), so a
 *    sloppy edge list still produces a deterministic chart; fewer than two
 *    usable edges falls back to auto binning.
 *  - Bins are half-open [a, b) EXCEPT the last bin, which is closed [a, b]:
 *    a sample equal to the final edge lands in the last bin.
 *  - Samples outside [first edge, last edge) clamp into the edge bins, so
 *    the counts always sum to the sample count.
 *  - With no explicit edges the bin count is deterministic:
 *    max(1, ceil(sqrt(n))) bins spanning [min, max]; a flat sample set
 *    (min == max) collapses to a single bin.
 *  - Empty input renders '' (or the bare title line when one is set).
 *
 * Standalone like the bar family (immutable with* clones, view() paints).
 * It carries no legend/axis chrome and touches no shared plumbing — so the
 * frozen digests and goldens of the existing renderers cannot drift here.
 */
final class HistogramChart
{
    use MemoizesRender;

    public readonly ?string $title;

    /** @param list<int|float> $samples */
    private function __construct(
        public readonly array $samples = [],
        public readonly ?int $binCount = null,
        /** @var list<int|float> */
        public readonly array $binEdges = [],
        public readonly int $width = 40,
        public readonly int $height = 10,
        ?string $title = null,
    ) {
        // SC-HH02: single choke — every wither rebuilds through `new self`.
        $this->title = $title === null ? null : UntrustedText::guard($title);
        if ($width < 0 || $height < 0) {
            throw new InvalidArgumentException(Lang::t('chart.dim_nonneg'));
        }
        // Non-finite samples would defeat the min==max collapse and poison
        // the edge maths silently — reject them at the ingestion door like
        // every other chart in the family (Finite::assertAll, no new keys).
        Finite::assertAll($this->samples);
        if ($this->binEdges !== []) {
            Finite::assertAll($this->binEdges);
        }
    }

    /** @param list<int|float> $samples */
    public static function new(array $samples = [], int $width = 40, int $height = 10): self
    {
        return new self(samples: array_values($samples), width: $width, height: $height);
    }

    /** @param list<int|float> $samples */
    public function withSamples(array $samples): self
    {
        return new self(
            samples: array_values($samples),
            binCount: $this->binCount,
            binEdges: $this->binEdges,
            width: $this->width,
            height: $this->height,
            title: $this->title,
        );
    }

    /** @param list<int|float> $edges normalised (dedupe + sort) at bin time */
    public function withBinEdges(array $edges): self
    {
        return new self(
            samples: $this->samples,
            binCount: $this->binCount,
            binEdges: array_values($edges),
            width: $this->width,
            height: $this->height,
            title: $this->title,
        );
    }

    /** Null restores the deterministic auto rule: ceil(sqrt(n)) bins. */
    public function withBinCount(?int $bins): self
    {
        return new self(
            samples: $this->samples,
            binCount: $bins,
            binEdges: $this->binEdges,
            width: $this->width,
            height: $this->height,
            title: $this->title,
        );
    }

    public function withSize(int $width, int $height): self
    {
        return new self(
            samples: $this->samples,
            binCount: $this->binCount,
            binEdges: $this->binEdges,
            width: $width,
            height: $height,
            title: $this->title,
        );
    }

    public function withTitle(?string $title): self
    {
        return new self(
            samples: $this->samples,
            binCount: $this->binCount,
            binEdges: $this->binEdges,
            width: $this->width,
            height: $this->height,
            title: $title,
        );
    }

    /**
     * Short aliases per the AliasCompletenessTest law: each mirrors its
     * with*() setter one-for-one; plain reads ride the public readonly
     * properties.
     */
    public function samples(array $samples): self
    {
        return $this->withSamples($samples);
    }

    public function binEdges(array $edges): self
    {
        return $this->withBinEdges($edges);
    }

    public function binCount(?int $bins): self
    {
        return $this->withBinCount($bins);
    }

    public function size(int $width, int $height): self
    {
        return $this->withSize($width, $height);
    }

    public function title(?string $title = null): self
    {
        return $this->withTitle($title);
    }

    /**
     * Bin counts in bin order — the pure contract, pinned directly.
     *
     * @return list<int>
     */
    public function counts(): array
    {
        if ($this->samples === []) {
            return [];
        }

        $edges = $this->normalisedEdges();
        $counts = array_fill(0, max(1, count($edges) - 1), 0);

        foreach ($this->samples as $v) {
            $counts[$this->binOf((float) $v, $edges)]++;
        }

        return $counts;
    }

    /**
     * Bin ranges as [lo, hi] pairs in order.
     *
     * @return list<array{0: float, 1: float}>
     */
    public function ranges(): array
    {
        if ($this->samples === []) {
            return [];
        }

        $edges = $this->normalisedEdges();
        $ranges = [];
        for ($i = 0, $n = max(1, count($edges) - 1); $i < $n; $i++) {
            $ranges[] = [$edges[$i], $edges[$i + 1] ?? $edges[$i]];
        }

        return $ranges;
    }

    /**
     * Paint the bins as stacked block glyphs, one column per bin, tallest
     * bin scaled to the chart height (floor 1 row). Memoized per instance
     * like the rest of the family.
     */
    public function view(): string
    {
        return $this->memoizedRender(function (): string {
            $counts = $this->counts();
            $lines = [];

            if ($this->title !== null) {
                $lines[] = $this->title;
            }

            if ($counts === []) {
                return $lines === [] ? '' : implode("\n", $lines);
            }

            $tallest = max($counts);
            $rows = max(1, $this->height);
            $scale = ($tallest === 0 ? 0.0 : $rows / $tallest);

            for ($level = $rows; $level >= 1; $level--) {
                $row = '';
                foreach ($counts as $c) {
                    $row .= ($c * $scale) >= $level ? '█' : ' ';
                }
                $lines[] = $row;
            }

            return implode("\n", $lines);
        });
    }

    // ── internals ────────────────────────────────────────────────────────────

    /**
     * @return list<float> strictly-increasing edges (>=2 for non-empty input)
     */
    private function normalisedEdges(): array
    {
        $raw = array_values(array_unique(array_map(
            static fn(int|float $v): float => (float) $v,
            $this->binEdges,
        )));
        sort($raw);

        if (count($raw) >= 2) {
            return $raw;
        }

        $floats = array_map(static fn(int|float $v): float => (float) $v, $this->samples);
        $min = min($floats);
        $max = max($floats);

        $bins = ($this->binCount !== null && $this->binCount > 0)
            ? $this->binCount
            : max(1, (int) ceil(sqrt(count($floats))));

        if ($min === $max) {
            return [$min, $max];
        }

        $edges = [];
        $step = ($max - $min) / $bins;
        for ($i = 0; $i < $bins; $i++) {
            $edges[] = $min + $i * $step;
        }
        // Final edge pinned EXACTLY at max: the closed last bin owns it.
        $edges[] = $max;

        return $edges;
    }

    /**
     * Half-open bins with a closed final bin; out-of-range samples clamp to
     * the edge bins.
     *
     * @param list<float> $edges
     */
    private function binOf(float $v, array $edges): int
    {
        $binCount = max(1, count($edges) - 1);

        if ($v < $edges[0]) {
            return 0;
        }

        if ($v >= $edges[$binCount]) {
            return $binCount - 1;
        }

        for ($i = 0; $i < $binCount; $i++) {
            if ($v < $edges[$i + 1]) {
                return $i;
            }
        }

        return $binCount - 1;
    }
}
