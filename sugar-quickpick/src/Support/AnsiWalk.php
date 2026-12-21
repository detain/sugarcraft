<?php

declare(strict_types=1);

namespace SugarCraft\QuickPick\Support;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;

/**
 * Escape-aware walk over a terminal string.
 *
 * A formatted row mixes two kinds of content: DISPLAY codepoints (what the
 * filter matches against) and ANSI control sequences (what a custom item
 * formatter used to style the row). Matching must index only the former, but
 * re-emission must keep the latter verbatim — the previous highlighters
 * stripped all escapes, rebuilt the row from plain runes, and thereby
 * cannibalised any SGR the formatter had applied.
 *
 * The tokenizer is a linear byte scan; TEXT pieces are grapheme clusters,
 * split with sugar-core's {@see Width::nextCluster()} (006): a ZWJ family,
 * a regional-indicator flag pair or a base-plus-combining-mark sequence
 * emits as ONE piece, so a painter can never see a boundary inside them.
 * Invalid UTF-8 keeps every -042 guarantee: a lead byte only CLAIMS bytes
 * that are genuine 0x80..0xBF continuations — when the promised trail is
 * not there, the lead emits as its own piece and the following ASCII
 * survives as the next one (an unvalidated `0xC3` used to swallow the byte
 * behind it, silently shifting every later match index by one). ICU's
 * answer is accepted only when it IS the input's own bytes at that
 * offset, so a malformed fragment still walks as its maximal subpart, one
 * piece. Stray continuation bytes are one byte each. Render ingress
 * repairs invalid UTF-8 via {@see UntrustedText::guard()} beforehand, so
 * these arms are the belt to that suspenders: a host formatter closing
 * over raw disk bytes can still reach this walker unguarded.
 *
 * Piece lists are memoized per string (-070): `paint()` ran once per styled
 * row per frame and each call re-split the whole row. The cache is bounded on
 * TWO axes (-021): at most PIECE_CACHE_LIMIT entries with oldest-drop, and no
 * key longer than PIECE_CACHE_MAX_KEY_BYTES is written through at all — a
 * value's size scales with its key, so an entry count alone says nothing about
 * retained bytes. Every public answer is byte-identical with or without a hit.
 */
final class AnsiWalk
{
    /** Bound on the pieces() memo — oldest entry drops on overflow. */
    private const PIECE_CACHE_LIMIT = 4096;

    /**
     * Key-length gate on the pieces() memo (-021): the limit above bounds
     * ENTRIES, not bytes, and a piece list grows with its key — one megabyte
     * item value caches ~10^6 arrays, so a count-only cap lets a single hostile
     * string retain gigabytes over a PHP-FPM/ReactPHP lifetime. Nothing real is
     * that long: a styled row is a few hundred bytes even at 500 cells, so 8
     * KiB keeps two orders of magnitude of headroom while fixing the ceiling at
     * 4096 x (8 KiB key + answer). Oversized input re-splits per call.
     */
    private const PIECE_CACHE_MAX_KEY_BYTES = 8192;

    /** @var array<string, list<array{escape: bool, text: string}>> */
    private static array $pieceCache = [];

    /**
     * Split a string into escape pieces and grapheme-cluster text pieces.
     *
     * @return list<array{escape: bool, text: string}>
     */
    public static function pieces(string $text): array
    {
        $cached = self::$pieceCache[$text] ?? null;
        if ($cached !== null) {
            return $cached;
        }

        $out = self::split($text);
        if (\strlen($text) <= self::PIECE_CACHE_MAX_KEY_BYTES) {
            if (\count(self::$pieceCache) >= self::PIECE_CACHE_LIMIT) {
                unset(self::$pieceCache[\array_key_first(self::$pieceCache)]);
            }
            self::$pieceCache[$text] = $out;
        }

        return $out;
    }

    /** @return list<array{escape: bool, text: string}> */
    private static function split(string $text): array
    {
        $len = \strlen($text);
        $out = [];
        $i = 0;

        while ($i < $len) {
            if ($text[$i] === "\x1b") {
                $end = self::sequenceEnd($text, $i, $len);
                $out[] = ['escape' => true, 'text' => \substr($text, $i, $end - $i)];
                $i = $end;
                continue;
            }
            // 006: cluster-atomic walk. nextCluster() returns at least one
            // byte and never reaches past a control byte, so this advances
            // strictly and an ESC always starts its own piece next round.
            $cluster = Width::nextCluster($text, $i);
            $out[] = ['escape' => false, 'text' => $cluster];
            $i += \strlen($cluster);
        }

        return $out;
    }

    /**
     * The display clusters of $text, control sequences excluded.
     *
     * Single-codepoint clusters are indistinguishable from the codepoints
     * they contain; only multi-codepoint clusters (marks, ZWJ sequences,
     * flag pairs) group up (006).
     *
     * @return list<string>
     */
    public static function chars(string $text): array
    {
        $chars = [];
        foreach (self::pieces($text) as $piece) {
            if ($piece['escape'] === false) {
                $chars[] = $piece['text'];
            }
        }
        return $chars;
    }

    /** The display text of $string with all control sequences stripped. */
    public static function plain(string $text): string
    {
        return \implode('', self::chars($text));
    }

    /**
     * Re-emit $text with $style ... {@see Ansi::reset()} wrapped around the
     * matched display content.
     *
     * Escape pieces pass through verbatim and interrupt a styled run (the
     * run is closed before and re-opened after the escape) so a highlighted
     * row can never clobber the consumer's own SGR by leaving an unterminated
     * sequence open across it.
     *
     * $matchedSet is keyed by DISPLAY CODEPOINT index — the mb_strpos/
     * mb_strlen space the callers compute offsets in — but painting is
     * cluster-ATOMIC (006): a cluster is styled when ANY of its codepoints
     * is matched, and the style wraps the whole cluster. The snap to
     * grapheme bounds happens here, at the piece walk, so no escape byte
     * can ever land between a base and its combining mark, inside a ZWJ
     * family, or between the regional indicators of a flag; each cluster
     * is style-uniform — either fully highlighted or fully plain.
     *
     * @param array<int, bool> $matchedSet keyed by display-codepoint index
     */
    public static function paint(string $text, array $matchedSet, string $style): string
    {
        $result = '';
        $charIndex = 0;
        $inStyle = false;

        foreach (self::pieces($text) as $piece) {
            if ($piece['escape'] === true) {
                if ($inStyle) {
                    $result .= Ansi::reset();
                    $inStyle = false;
                }
                $result .= $piece['text'];
                continue;
            }
            $cluster = $piece['text'];
            // Single-byte pieces are one codepoint by construction; only
            // multi-byte clusters pay the mb_strlen.
            $cps = \strlen($cluster) === 1 ? 1 : \mb_strlen($cluster, 'UTF-8');
            $isMatched = false;
            for ($k = 0; $k < $cps && !$isMatched; $k++) {
                $isMatched = isset($matchedSet[$charIndex + $k]);
            }
            if ($isMatched && !$inStyle) {
                $result .= $style;
                $inStyle = true;
            } elseif (!$isMatched && $inStyle) {
                $result .= Ansi::reset();
                $inStyle = false;
            }
            $result .= $cluster;
            $charIndex += $cps;
        }

        if ($inStyle) {
            $result .= Ansi::reset();
        }

        return $result;
    }

    /**
     * End offset (exclusive) of the escape sequence starting at $i.
     *
     * Covers CSI (params + intermediates + final), the string sequences
     * OSC/DCS/SOS/PM/APC (terminated by BEL or ST = ESC-backslash, or the
     * end of input), and plain two-byte Fe/Fs sequences with optional
     * intermediates. Mirrors ECMA-48's class boundaries; a truncated tail
     * consumes to end-of-string so an unterminated prefix can never leak
     * payload characters as display text.
     */
    private static function sequenceEnd(string $t, int $i, int $len): int
    {
        if ($i + 1 >= $len) {
            return $i + 1; // lone ESC at end of input
        }
        $next = $t[$i + 1];

        if ($next === '[') {
            $j = $i + 2;
            while ($j < $len && \ord($t[$j]) >= 0x30 && \ord($t[$j]) <= 0x3F) {
                $j++; // parameter bytes
            }
            while ($j < $len && \ord($t[$j]) >= 0x20 && \ord($t[$j]) <= 0x2F) {
                $j++; // intermediate bytes
            }
            if ($j < $len && \ord($t[$j]) >= 0x40 && \ord($t[$j]) <= 0x7E) {
                $j++; // final byte
            }
            return $j;
        }

        if ($next === ']' || $next === 'P' || $next === 'X' || $next === '^' || $next === '_') {
            $j = $i + 2;
            while ($j < $len) {
                if ($t[$j] === "\x07") {
                    return $j + 1;
                }
                if ($t[$j] === "\x1b" && $j + 1 < $len && $t[$j + 1] === '\\') {
                    return $j + 2;
                }
                $j++;
            }
            return $len;
        }

        // Two-or-more-byte sequence: intermediates then a single final byte.
        $j = $i + 1;
        while ($j < $len && \ord($t[$j]) >= 0x20 && \ord($t[$j]) <= 0x2F) {
            $j++;
        }
        if ($j < $len && \ord($t[$j]) >= 0x30 && \ord($t[$j]) <= 0x7E) {
            $j++;
        }
        return $j;
    }
}
