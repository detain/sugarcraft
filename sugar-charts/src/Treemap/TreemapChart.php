<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Treemap;

use InvalidArgumentException;

use function array_keys;
use function array_map;
use function array_values;
use function count;
use function floor;
use function implode;
use function is_array;
use function is_numeric;
use function is_string;
use function str_repeat;
use function usort;

use SugarCraft\Charts\Lang;
use SugarCraft\Charts\Support\Finite;
use SugarCraft\Charts\Support\MemoizesRender;
use SugarCraft\Charts\Support\UntrustedText;
use SugarCraft\Core\Util\Width;

/**
 * Treemap: lays weighted items out as area-proportional tiles and paints
 * them with a block-glyph fill ladder.
 *
 * Original work (upstream charts ships no treemap). The layout is a flat
 * SLICED treemap: items keep their input order and tile the box left to
 * right in vertical columns whose widths are each item's fair share of the
 * canvas (largest-remainder apportionment, so the widths always sum to the
 * full canvas width and ties resolve by input order). Squarified/strip
 * aspect optimisation is deliberately OUT of SCOPE — it trades the exact
 * conservation law below for prettier ratios; the sliced family (d3's
 * default slicify sits in the same lineage) is deterministic and auditable.
 *
 * Contract:
 *  - Each item is `['label' => string, 'value' => int|float]`; labels pass
 *    through the shared untrusted-text sweep, values through the family's
 *    Finite gate. Malformed items throw (caller error, loud).
 *  - Items with a non-positive value are DROPPED deterministically
 *    (documented policy; an area of zero is not a tile).
 *  - `layout()` returns the tiles in input order: x cumulative, y 0,
 *    height full, width the apportioned share. More items than columns
 *    starve later tiles to width 0 — honest, no invented area.
 *  - `view()` paints each column in a block glyph chosen by VALUE RANK
 *    (largest = '█', cycling the ['█','▓','▒','░'] ladder), with the label
 *    cell-truncated across the top row of its own column. Colour plumbing
 *    is out of scope (mono-safe on purpose).
 *
 * Standalone like the rest of the family (immutable with* clones, memoized
 * view()); it touches no shared renderer plumbing, so the frozen digests
 * and goldens of existing renderers cannot drift here.
 */
final class TreemapChart
{
    use MemoizesRender;

    /** Fill ladder indexed by value rank (largest first), cycled. */
    private const FILL_LADDER = ['█', '▓', '▒', '░'];

    /** @param list<array{label: string, value: int|float}> $items */
    private function __construct(
        public readonly array $items = [],
        public readonly int $width = 40,
        public readonly int $height = 10,
    ) {
        if ($width < 0 || $height < 0) {
            throw new InvalidArgumentException(Lang::t('chart.dim_nonneg'));
        }
        foreach ($this->items as $item) {
            if (!is_array($item) || !isset($item['label'], $item['value'])
                || !is_string($item['label']) || !is_numeric($item['value'])
            ) {
                throw new InvalidArgumentException(
                    'each treemap item needs a string label and a numeric value',
                );
            }
        }
    }

    /** @param list<array{label: string, value: int|float}> $items */
    public static function new(array $items = [], int $width = 40, int $height = 10): self
    {
        return new self(items: self::normalise($items), width: $width, height: $height);
    }

    /** @param list<array{label: string, value: int|float}> $items */
    public function withItems(array $items): self
    {
        return new self(items: self::normalise($items), width: $this->width, height: $this->height);
    }

    public function withSize(int $width, int $height): self
    {
        return new self(items: $this->items, width: $width, height: $height);
    }

    /**
     * Short aliases per the AliasCompletenessTest law: each mirrors its
     * with*() setter; plain reads ride the public readonly properties.
     */
    public function items(array $items): self
    {
        return $this->withItems($items);
    }

    public function size(int $width, int $height): self
    {
        return $this->withSize($width, $height);
    }

    /**
     * The pure layout contract: one tile per item, input order preserved.
     *
     * @return list<array{x: int, y: int, w: int, h: int, label: string, value: float}>
     */
    public function layout(): array
    {
        $kept = [];
        foreach ($this->items as $item) {
            $value = Finite::assert($item['value']);
            if ($value <= 0.0) {
                continue;
            }
            $kept[] = ['label' => UntrustedText::guard($item['label']), 'value' => $value];
        }

        if ($kept === [] || $this->width <= 0) {
            return [];
        }

        $total = 0.0;
        foreach ($kept as $tile) {
            $total += $tile['value'];
        }

        // Largest-remainder apportionment of the canvas width: exact floors
        // first, then the leftover cells go to the largest fractional parts,
        // ties resolved by input order — so Σ w === width always holds.
        $widths = [];
        $fracs = [];
        $used = 0;
        foreach ($kept as $i => $tile) {
            $exact = $this->width * $tile['value'] / $total;
            $base = (int) floor($exact);
            $widths[$i] = $base;
            $fracs[$i] = $exact - $base;
            $used += $base;
        }
        $remainder = $this->width - $used;
        if ($remainder > 0) {
            $order = array_keys($kept);
            usort($order, static function (int $a, int $b) use ($fracs): int {
                return $fracs[$b] <=> $fracs[$a] ?: $a <=> $b;
            });
            for ($k = 0; $k < $remainder; $k++) {
                $widths[$order[$k]]++;
            }
        }

        $tiles = [];
        $x = 0;
        foreach ($kept as $i => $tile) {
            $tiles[] = [
                'x' => $x,
                'y' => 0,
                'w' => $widths[$i],
                'h' => $this->height,
                'label' => $tile['label'],
                'value' => $tile['value'],
            ];
            $x += $widths[$i];
        }

        return $tiles;
    }

    /**
     * Paint the tiles: rank-graded block glyphs per column, labels
     * cell-truncated across the top row of their own column.
     */
    public function view(): string
    {
        return $this->memoizedRender(function (): string {
            $tiles = $this->layout();
            if ($tiles === [] || $this->height <= 0) {
                return '';
            }

            // Value rank decides the fill: descending value, ties by input
            // order, then the FILL_LADDER cycled by rank index.
            $order = array_keys($tiles);
            usort($order, static function (int $a, int $b) use ($tiles): int {
                return $tiles[$b]['value'] <=> $tiles[$a]['value'] ?: $a <=> $b;
            });
            $glyphOf = [];
            foreach ($order as $rank => $i) {
                $glyphOf[$i] = self::FILL_LADDER[$rank % count(self::FILL_LADDER)];
            }

            $lines = [];
            for ($row = 0; $row < $this->height; $row++) {
                $line = '';
                foreach ($tiles as $i => $tile) {
                    if ($tile['w'] <= 0) {
                        continue;
                    }
                    if ($row === 0 && $tile['label'] !== '') {
                        $label = Width::truncate($tile['label'], $tile['w']);
                        $line .= $label . str_repeat(' ', $tile['w'] - Width::of($label));
                    } else {
                        $line .= str_repeat($glyphOf[$i], $tile['w']);
                    }
                }
                $lines[] = $line;
            }

            return implode("\n", $lines);
        });
    }

    /**
     * @param list<array{label: string, value: int|float}> $items
     * @return list<array{label: string, value: int|float}>
     */
    private static function normalise(array $items): array
    {
        return array_values(array_map(
            static function (array $item): array {
                return ['label' => $item['label'], 'value' => $item['value']];
            },
            array_values($items),
        ));
    }
}
