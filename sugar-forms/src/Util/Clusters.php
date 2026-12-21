<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Util;

use SugarCraft\Core\Util\Width;

/**
 * Grapheme-cluster walker shared by the text widgets.
 *
 * A terminal cell, not a codepoint, is what a reader sees: `e` + U+0301 is
 * one cell, a ZWJ family is one glyph in two cells. Any cursor that measures
 * in codepoints can therefore park INSIDE a glyph, splice an ANSI style
 * through the middle of one, or delete half of one and orphan a combining
 * mark onto whatever is typed next. This class is the single place that
 * answers "where are the edges of the glyphs in this string", so every
 * widget quantizes identically instead of each carrying its own copy of the
 * walk (sugar-forms-003: TextArea edited by codepoint while TextInput — the
 * in-repo exemplar — already walked clusters).
 *
 * All offsets on every side of this API are CODEPOINT offsets (the unit the
 * widgets store as their cursor column and the unit `mb_substr()` indexes);
 * only {@see self::runs()} additionally reports each cluster's terminal-cell
 * cost. The walk itself is ICU segmentation via {@see Width::nextCluster()},
 * so the segmentation agrees with the width math the renderers use.
 */
final class Clusters
{
    /**
     * Walk `$text` one grapheme cluster at a time, scoring each cluster its
     * terminal-cell cost. A ZWJ family is ONE entry costing two cells, not
     * five entries costing ten; `e` + U+0301 is one entry costing one cell.
     *
     * @return list<array{text: string, cells: int, cpStart: int, cpEnd: int}>
     */
    public static function runs(string $text): array
    {
        $runs  = [];
        $byte  = 0;
        $cp    = 0;
        $bytes = strlen($text);
        while ($byte < $bytes) {
            $cluster = Width::nextCluster($text, $byte);
            if ($cluster === '') {
                // A stray byte is a run of one; advancing by strlen of a
                // refused answer would stall the walk on invalid input.
                $cluster = substr($text, $byte, 1);
            }
            $runs[] = [
                'text'    => $cluster,
                'cells'   => Width::of($cluster),
                'cpStart' => $cp,
                'cpEnd'   => $cp + mb_strlen($cluster, 'UTF-8'),
            ];
            $byte += strlen($cluster);
            $cp   += mb_strlen($cluster, 'UTF-8');
        }
        return $runs;
    }

    /**
     * Ascending codepoint offsets of `$text`'s cluster boundaries: 0 first,
     * then one end-offset per cluster (so the last entry is the length). For
     * text with no multi-codepoint clusters this is just 0..n — the unit the
     * pre-cluster editors used, which is why a plain-ASCII caller sees this
     * walk as the identity.
     *
     * @return list<int>
     */
    public static function boundaries(string $text): array
    {
        $bounds = [0];
        foreach (self::runs($text) as $run) {
            $bounds[] = $run['cpEnd'];
        }
        return $bounds;
    }

    /**
     * The boundary just LEFT of `$pos` — where a Left press lands, and the
     * start of the cluster a backspace doomed. 0 at (or left of) the start.
     */
    public static function prevStart(string $text, int $pos): int
    {
        $target = 0;
        foreach (self::boundaries($text) as $bound) {
            if ($bound >= $pos) {
                break;
            }
            $target = $bound;
        }
        return $target;
    }

    /**
     * The next boundary strictly RIGHT of `$pos` — where a Right press
     * lands. The length at (or past) the end.
     */
    public static function nextStart(string $text, int $pos): int
    {
        foreach (self::boundaries($text) as $bound) {
            if ($bound > $pos) {
                return $bound;
            }
        }
        return self::length($text);
    }

    /**
     * `$pos` snapped DOWN to the start of the cluster it sits in — identity
     * when it is already an edge. The quantizer for a caret a caller placed
     * by hand (`setCursor()`, a restored draft, a clipped paste).
     */
    public static function snapDown(string $text, int $pos): int
    {
        $target = 0;
        foreach (self::boundaries($text) as $bound) {
            if ($bound > $pos) {
                break;
            }
            $target = $bound;
        }
        return $target;
    }

    /**
     * `$pos` snapped UP to the end of the cluster it sits in — identity when
     * it is already an edge. The quantizer for the two places where landing
     * short of the edge would cut a glyph in half: the far end of a
     * selection (which must cover every cluster it touches, so the reverse
     * run never opens mid-glyph) and the column `insert()` reports after
     * dropping a payload whose tail fuses with the text behind it.
     */
    public static function snapUp(string $text, int $pos): int
    {
        $length = self::length($text);
        if ($pos >= $length) {
            return $length;
        }
        foreach (self::boundaries($text) as $bound) {
            if ($bound >= $pos) {
                return $bound;
            }
        }
        return $length;
    }

    /**
     * The cluster immediately LEFT of `$pos`, as `[start, end]` codepoint
     * offsets. When `$pos` sits inside a cluster the whole containing cluster
     * IS the doomed span — a backspace must never orphan a combining mark.
     * Caller guarantees `$pos > 0`.
     *
     * @return array{0: int, 1: int}
     */
    public static function backwardSpan(string $text, int $pos): array
    {
        $bounds = self::boundaries($text);
        for ($i = 1, $count = count($bounds); $i < $count; $i++) {
            if ($bounds[$i] >= $pos) {
                return [$bounds[$i - 1], $bounds[$i]];
            }
        }
        return [0, 0];
    }

    /**
     * The cluster UNDER `$pos`, as `[start, end]` codepoint offsets, or null
     * past the end. Boundary-exact `$pos` deletes the run starting there
     * (one cluster in ASCII — identical to the old `+1` math); a `$pos` left
     * mid-cluster by a caller deletes its whole cluster rather than leaving a
     * mark behind.
     *
     * @return ?array{0: int, 1: int}
     */
    public static function forwardSpan(string $text, int $pos): ?array
    {
        $bounds = self::boundaries($text);
        for ($i = 1, $count = count($bounds); $i < $count; $i++) {
            if ($bounds[$i] > $pos) {
                return [$bounds[$i - 1], $bounds[$i]];
            }
        }
        return null;
    }

    /** Codepoint length — the unit every offset above is expressed in. */
    public static function length(string $text): int
    {
        return mb_strlen($text, 'UTF-8');
    }
}
