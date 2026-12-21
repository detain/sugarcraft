<?php

declare(strict_types=1);

namespace SugarCraft\Mouse;

/**
 * Grapheme-cluster extraction for the zone scanner: one user-perceived
 * character per call, never one code point.
 *
 * {@see Scan::parse()} advances its column by the display width of each
 * cluster, so splitting a cluster into its code points measures it wrong:
 * a ZWJ family emoji, a regional-indicator flag or a base letter with a
 * combining accent would advance several columns instead of one or two, and
 * every zone to its right would register shifted.
 *
 * With ext-intl the boundary is ICU's UAX #29 answer (`grapheme_extract`).
 * Without it, {@see nextWithoutIntl()} asks PCRE's extended grapheme cluster
 * matcher (`\X`, always compiled into PHP) over a window of whole code points
 * that grows while the cluster fills it (capped at {@see MAX_WINDOW} code
 * points), so a host without ext-intl still finds cluster BOUNDARIES per
 * cluster instead of per code point. Only bytes that are not valid UTF-8
 * degrade to a single lead-byte-sized unit — the same posture the scanner
 * always had for them; a valid cluster followed by such bytes still comes
 * back as one cluster.
 *
 * The boundary is all this class decides. The cell WIDTH of each cluster
 * comes from sugar-core's {@see \SugarCraft\Core\Util\Width::string()},
 * and without ext-intl that function splits per code point and sums the
 * parts, so a cluster this fallback keeps whole can still measure wider than
 * on an ext-intl host. Measured on PHP 8.3.37 (ICU 74.2 versus
 * `disable_functions=grapheme_extract`): a ZWJ family (U+1F468 U+200D
 * U+1F469 U+200D U+1F467) is 2 cells with ext-intl and 6 without, a
 * skin-tone emoji (U+1F44D U+1F3FD) 2 and 4, the Indic conjunct below 1 and
 * 2, U+0600 U+1F468 1 and 3, and U+0600 U+4E00 1 and 3; a flag pair (2) and
 * "e" + U+0301 (1) measure the same on both. Every zone to the right of such
 * a glyph lands that many columns further right — four after a family
 * emoji. That width gap is sugar-core's per-code-point fallback, not this
 * class, and it adds to the boundary splits listed next.
 *
 * The fallback is an approximation of UAX #29, not an implementation of it.
 * `\X` follows PCRE2's own cluster rules, which match ICU on the inputs
 * GraphemeTest cross-checks against `grapheme_extract()` (combining accents,
 * ZWJ families, flag pairs, keycaps, tag flags, skin tones, Hangul, CRLF,
 * Prepend + ASCII) but not everywhere. Three splits measured on PCRE2 10.42
 * against ICU 74: an Indic conjunct (U+0915 U+094D U+0937, which ICU joins by
 * GB9c) comes back as two clusters and so two cells instead of one, moving
 * every zone to its right one column; a regional indicator followed by a
 * combining mark (U+1F1F8 U+0301) comes back as the indicator alone, which
 * leaves the cell count unchanged; and a Prepend code point followed by an
 * Extended_Pictographic code point (an emoji, narrow or wide: U+0600 U+1F468
 * or U+0600 U+2764, which ICU keeps as one cluster by GB9b) comes back as the
 * Prepend alone, so the pair measures as two clusters — one cell plus the
 * glyph's own width, where ICU's one cluster measures one — moving every zone
 * to its right by that glyph's width: two columns after U+1F468, one after
 * U+2764. The trigger is the Extended_Pictographic property, not display
 * width: a Prepend before a CJK ideograph (U+4E00), an Indic letter
 * (U+0915), a Latin letter (U+00E9) or a regional indicator (U+1F1F8) stays
 * one cluster on both paths (though its width still differs, as measured
 * above for U+4E00). A layout whose zones must land on the same column on
 * every host requires ext-intl as a hard prerequisite; the PCRE fallback
 * keeps the boundaries, not the widths.
 */
final class Grapheme
{
    /**
     * Code points the first fallback window holds. The longest clusters in
     * real frames — ZWJ family sequences and emoji tag flags — run to about
     * ten code points, so one window almost always settles the boundary.
     */
    private const WINDOW = 32;

    /**
     * Code points a fallback window may grow to. A cluster that still fills
     * the window at this size is cut here; the window doubles up to it, so a
     * long cluster costs a few re-matches, never a per-code-point loop.
     */
    private const MAX_WINDOW = 4096;

    private function __construct()
    {
    }

    /**
     * The grapheme cluster starting at byte offset $i of $s ('' when $i is
     * at or past the end).
     */
    public static function next(string $s, int $i): string
    {
        // Function-local memo of the extension probe: availability is fixed
        // for the process, so function_exists() runs once, not per cluster.
        // Deliberately not a class property: the scanner carries no static
        // scan state, and this flag cannot change any result.
        static $hasGraphemeExtract = null;
        $hasGraphemeExtract ??= function_exists('grapheme_extract');

        if ($i >= strlen($s)) {
            return '';
        }
        if ($hasGraphemeExtract === true) {
            $next = 0;
            $cluster = grapheme_extract($s, 1, GRAPHEME_EXTR_COUNT, $i, $next);
            // On malformed UTF-8 ICU skips a stray lead and returns the NEXT
            // cluster ("\xffb" at 0 yields "b"), which would measure that cell
            // twice. Accept its answer only when it IS the input at $i, as
            // sugar-core's Width::nextCluster does.
            if (is_string($cluster) === true && $cluster !== ''
                && substr_compare($s, $cluster, $i, strlen($cluster)) === 0
            ) {
                return $cluster;
            }
        }
        return self::nextWithoutIntl($s, $i);
    }

    /**
     * The cluster at $i found without ext-intl: PCRE `\X` over a window of
     * {@see WINDOW} whole code points, grown while the cluster fills it, up to
     * {@see MAX_WINDOW}. Public so the fallback can be verified on hosts that
     * do have ext-intl.
     */
    public static function nextWithoutIntl(string $s, int $i): string
    {
        $len = strlen($s);
        if ($i >= $len) {
            return '';
        }

        $first = self::scalarLength($s, $i);
        $end = $i + $first;
        if ($s[$i] === "\r" && ($s[$i + 1] ?? '') === "\n") {
            return "\r\n";
        }
        // Only an ASCII LEAD followed by ASCII (or by nothing) is complete as
        // is: no ASCII code point is Prepend, and a following ASCII byte only
        // joins a cluster whose last code point is Prepend (UAX #29 GB9b,
        // e.g. U+0600 + "a" is one cluster). A non-ASCII lead therefore keeps
        // following ASCII bytes in its window, so \X can apply GB9b.
        if ($end >= $len || (ord($s[$i]) < 0x80 && ord($s[$end]) < 0x80)) {
            return substr($s, $i, $first);
        }

        // A cluster that fills the whole window may continue past it, so the
        // window grows until \X ends inside it, the window reaches the end of
        // the string or an invalid unit, or the hard cap is hit. Cutting at a
        // fixed count would split a long ZWJ run into pieces that each carry
        // width and diverge from ICU's column count.
        $taken = 1;
        $limit = self::WINDOW;
        while (true) {
            for (; $taken < $limit && $end < $len; $taken++) {
                $end += self::scalarLength($s, $end);
            }
            $window = substr($s, $i, min($end, $len) - $i);
            $atStringEnd = $end >= $len;

            // A /u match fails on the whole window when ANY byte in it is not
            // valid UTF-8, so a later stray byte would cut a valid cluster
            // down to its lead unit. No cluster spans an invalid unit, so
            // matching the valid prefix gives the same boundary ICU would.
            $cut = false;
            if (preg_match('//u', $window) !== 1) {
                $window = self::validPrefix($window);
                $cut = true;
            }
            if ($window === '' || preg_match('/\A\X/u', $window, $match) !== 1 || $match[0] === '') {
                // The lead unit itself is not valid UTF-8: it alone is the answer.
                return substr($s, $i, $first);
            }
            if ($atStringEnd || $cut || strlen($match[0]) < strlen($window) || $limit >= self::MAX_WINDOW) {
                return $match[0];
            }
            $limit = min($limit * 2, self::MAX_WINDOW);
        }
    }

    /** The leading whole scalars of $window up to its first invalid UTF-8 unit. */
    private static function validPrefix(string $window): string
    {
        $len = strlen($window);
        $end = 0;
        while ($end < $len) {
            $unit = self::scalarLength($window, $end);
            if (preg_match('//u', substr($window, $end, $unit)) !== 1) {
                break;
            }
            $end += $unit;
        }
        return substr($window, 0, $end);
    }

    /**
     * Byte length of the UTF-8 unit whose lead byte sits at $i: the whole
     * scalar when it is well formed, else the lead plus only those following
     * bytes that could still continue it (the Unicode "maximal subpart", which
     * is also ICU's unit), so a stray lead never swallows a newline, an ESC or
     * a sentinel lead after it. A byte that cannot start a scalar is 1.
     */
    private static function scalarLength(string $s, int $i): int
    {
        $b = ord($s[$i]);
        // [continuation bytes needed, allowed range of the FIRST one]
        // (Unicode Table 3-7: E0/F0 bar overlongs, ED surrogates, F4 > U+10FFFF).
        [$need, $lo, $hi] = match (true) {
            $b < 0x80               => [0, 0x80, 0xbf],
            $b >= 0xc2 && $b <= 0xdf => [1, 0x80, 0xbf],
            $b === 0xe0             => [2, 0xa0, 0xbf],
            $b === 0xed             => [2, 0x80, 0x9f],
            $b >= 0xe1 && $b <= 0xef => [2, 0x80, 0xbf],
            $b === 0xf0             => [3, 0x90, 0xbf],
            $b >= 0xf1 && $b <= 0xf3 => [3, 0x80, 0xbf],
            $b === 0xf4             => [3, 0x80, 0x8f],
            default                 => [0, 0x80, 0xbf],
        };
        $len = strlen($s);
        $unit = 1;
        for ($k = 1; $k <= $need && $i + $k < $len; $k++) {
            $c = ord($s[$i + $k]);
            if ($c < ($k === 1 ? $lo : 0x80) || $c > ($k === 1 ? $hi : 0xbf)) {
                break;
            }
            $unit++;
        }
        return $unit;
    }
}
