<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Buffer;

use SugarCraft\CellBuffer\Buffer;
use SugarCraft\CellBuffer\BufferBuilder;
use SugarCraft\CellBuffer\Cell;
use SugarCraft\CellBuffer\Style as BufferStyle;
use SugarCraft\Style\Style as SugarStyle;
use SugarCraft\Core\Util\Width;
use SugarCraft\Core\Util\Color;

/**
 * Helpers for building Buffer-backed chart renderers.
 *
 * Built on the sugar-cellbuffer Buffer substrate (the charmbracelet/
 * cellbuffer port); the composition helpers themselves are lib-local.
 */
final class BufferHelper
{
    /**
     * Compute the display width of a single grapheme cluster in terminal
     * cells. Delegates to the shared sugar-core width table
     * ({@see Width::of()}) so East-Asian, emoji (including plane-1), and
     * combining marks follow the same canon as every other SugarCraft
     * renderer — the old private table omitted plane-1 emoji despite its
     * docblock claiming otherwise.
     */
    public static function graphemeWidth(string $cluster): int
    {
        if ($cluster === '') {
            return 0;
        }
        return Width::of($cluster);
    }

    /**
     * Split a string into display clusters — the fleet-proven ladder
     * (identical to sugar-cellbuffer's Buffer::clusters): optional
     * `grapheme_str_split()` accelerator (symfony polyfill / future
     * core), then `IntlBreakIterator` character boundaries, which is
     * what this package's hard ext-intl requirement guarantees
     * (sugar-charts-044: without it combining marks and ZW sequences
     * used to silently degrade to CODEPOINT cells — same bytes
     * diverging per platform, zero diagnostic). The mb/preg codepoint
     * arms remain only as defence for malformed UTF-8 and installs
     * that bypass composer. Centralised here so the Buffer and Canvas
     * placement paths cannot drift.
     *
     * @return list<string>
     */
    public static function clusters(string $s): array
    {
        if ($s === '') {
            return [];
        }
        if (function_exists('grapheme_str_split')) {
            $g = grapheme_str_split($s);
            if (is_array($g)) {
                return $g;
            }
        }
        if (class_exists(\IntlBreakIterator::class)) {
            $iterator = \IntlBreakIterator::createCharacterInstance();
            $iterator->setText($s);
            $out = [];
            $previous = 0;
            foreach ($iterator as $end) {
                if ($end > $previous) {
                    $out[] = substr($s, $previous, $end - $previous);
                    $previous = $end;
                }
            }
            return $out;
        }
        if (function_exists('mb_str_split')) {
            return mb_str_split($s, 1, 'UTF-8');
        }
        return preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Introspection seam for the splitter actually in force: 'grapheme'
     * when either accelerator is available (composer contract via
     * ext-intl) or 'codepoint' on a host that somehow lacks both arms.
     * Diagnostics and tests pin which canon produced a render instead
     * of guessing from platform bytes (sugar-charts-044).
     */
    public static function clusterMode(): string
    {
        return function_exists('grapheme_str_split') || class_exists(\IntlBreakIterator::class)
            ? 'grapheme'
            : 'codepoint';
    }

    /**
     * Place a string into a Buffer row starting at column $x, returning
     * the modified grid. Wide characters get their continuation cells (and a
     * straddle at the frame edge its documented degrade) from
     * {@see BufferBuilder::writeString()}, the shared placement law; what
     * stays lib-local is the zero-width decoration merge into the base cell
     * (Canvas::setCell parity, sugar-charts-094).
     *
     * @internal No production surface calls this yet (grep-verified; the
     *           sole consumer is its own suite). Grows into the placement
     *           canon as renderers move onto Buffer grids.
     *
     * @param list<Cell> $grid
     * @return list<Cell> Modified grid with cells placed
     */
    public static function placeString(array $grid, int $width, int $height, int $x, int $y, string $s, ?BufferStyle $style = null): array
    {
        // HH06 / sugar-cellbuffer-012: the placement leg is cellbuffer's law,
        // not a raw write into a caller's array. BufferBuilder::writeString()
        // lays the printable runs (grapheme clusters, a wide lead plus its
        // continuation, a straddle at the last column degraded to a blank,
        // the run clipped at the frame edge), so the pair rules exist in one
        // place and this helper keeps only what is genuinely lib-local: the
        // decoration merge below.
        $builder = BufferBuilder::fromGrid($width, $height, $grid);

        if ($x < 0 || $x >= $width || $y < 0 || $y >= $height) {
            return $builder->cells(); // nothing to place inside this frame
        }

        $col = $x;
        $runCol = $x;
        $run = '';
        foreach (self::clusters($s) as $cluster) {
            $gw = self::graphemeWidth($cluster);
            if ($gw !== 0) {
                if ($col >= $width) {
                    break; // the run stops at the frame edge; it never wrapped
                }
                $run .= $cluster;
                $col += $gw;
                continue;
            }
            // Zero-width decoration: merge into the base cell it annotates
            // instead of occupying a slot the base already took (mirrors
            // Canvas::setCell, sugar-charts-094). The base is the current
            // slot when it already holds a real rune, otherwise the slot just
            // written; empty, blank and continuation cells decorate nothing,
            // so a mark arriving before any base is dropped. The clip above
            // guards placement only — a mark on the column the clip stopped at
            // still annotates the base the run just painted.
            if ($run !== '') {
                // Paint what came before the mark first: the merge reads the
                // grid as it stands at this column, not as it will be.
                $builder->writeString($runCol, $y, $run, $style);
                $run = '';
                $runCol = $col;
            }
            foreach ([$col, $col - 1] as $target) {
                if ($target < 0 || $target >= $width) {
                    continue; // the old read fell through to the next row here
                }
                $anchor = $builder->cellAt($target, $y);
                if ($anchor->width() > 0 && $anchor->rune() !== '' && $anchor->rune() !== ' ') {
                    // MM10: the base rides its own wither, so the decoration
                    // cannot drop a field the hand-carried rebuild forgot.
                    $builder->setCellAt($target, $y, $anchor->withRune($anchor->rune() . $cluster));
                    break;
                }
            }
        }

        if ($run !== '') {
            $builder->writeString($runCol, $y, $run, $style);
        }

        return $builder->cells();
    }

    /**
     * Convert a sugar-style Style (`SugarCraft\Style\Style`) to a Buffer\Style.
     * Only fg/bg/attrs are transferred; advanced features (borders, padding, etc.) are dropped.
     */
    public static function toBufferStyle(SugarStyle $s): BufferStyle
    {
        $attrs = 0;
        if ($s->isBold())          { $attrs |= BufferStyle::ATTR_BOLD; }
        if ($s->isItalic())        { $attrs |= BufferStyle::ATTR_ITALIC; }
        if ($s->isUnderline())     { $attrs |= BufferStyle::ATTR_UNDERLINE; }
        if ($s->isStrikethrough()) { $attrs |= BufferStyle::ATTR_STRIKE; }
        if ($s->isFaint())         { $attrs |= BufferStyle::ATTR_FAINT; }
        if ($s->isBlink())         { $attrs |= BufferStyle::ATTR_BLINK; }
        if ($s->isReverse())       { $attrs |= BufferStyle::ATTR_REVERSE; }
        if ($s->isOverline())     { $attrs |= BufferStyle::ATTR_OVERLINE; }
        if ($s->isInvisible())    { $attrs |= BufferStyle::ATTR_INVISIBLE; }

        $fgInt = null;
        if ($s->getForeground() !== null) {
            $fgInt = self::colorToInt($s->getForeground());
        }

        $bgInt = null;
        if ($s->getBackground() !== null) {
            $bgInt = self::colorToInt($s->getBackground());
        }

        return BufferStyle::new($fgInt, $bgInt, $attrs);
    }

    private static function colorToInt(Color $color): int
    {
        return ($color->r << 16) | ($color->g << 8) | $color->b;
    }
}
