<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Components;

use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Core\Util\Width;

/**
 * The sidebars' untrusted-text boundary: turns one model- or tool-authored
 * string into exactly one control-byte-free terminal row.
 *
 * {@see FilesPane} and {@see ToolsPane} both went from rendering only
 * operator-supplied text to rendering transcript content — a tool's `name`
 * and stderr, and a `file_path` the MODEL wrote — so they inherited the same
 * boundary {@see \SugarCraft\Code\Renderer} has always applied to those
 * values. Two halves, and NEITHER alone is sufficient:
 *
 * - `Sanitize::untrusted()` strips ANSI escapes (including the printable
 *   parameter text a bare `\p{C}` sweep would leave as visible junk), NUL,
 *   BEL, DEL and lone C1 bytes — but it deliberately PRESERVES LF, CR and
 *   TAB, so a BEL is gone while a newline is not.
 * - Collapsing the surviving whitespace is what restores the one-row-per-
 *   entry invariant the panes budget against. An LF costs a row the pane
 *   never reserved, pushing the sidebar past `paneRows` so
 *   {@see \SugarCraft\Code\Tui\Renderer}'s `clipHead()` cuts the box's own
 *   bottom border off; a lone CR returns the cursor to column 0, letting
 *   tool output overwrite the pane border and whatever else shares that
 *   physical row — damage the frame string itself gives no sign of.
 *
 * This mirrors what {@see \SugarCraft\Code\Message::describeToolCall()}
 * already does, via its `singleLine()`, for the same class of value.
 */
final class PaneLabel
{
    /** The first head {@see head()} flattens, in bytes per cell it must fill. */
    private const HEAD_BYTES_PER_CELL = 16;

    /** Cells past the row {@see head()} must reach, so the cut's own edge (a trimmed space, a combining mark) stays off the row. */
    private const HEAD_MARGIN_CELLS = 4;

    /** The most {@see head()} widens to, in bytes per cell of the row — see {@see headCeiling()}. */
    private const HEAD_CEILING_BYTES_PER_CELL = 256;

    /** The least {@see head()} widens to, in bytes, however narrow the row. */
    private const HEAD_CEILING_MIN_BYTES = 16384;

    /** What {@see head()} paints after a head it gave up widening: more of the value follows, unshown. */
    public const HEAD_CUT_MARK = '…';

    /** @var (\Closure(int): void)|null fired with the byte length of each value {@see of()} flattens */
    private static ?\Closure $sanitizeObserver = null;

    /**
     * $raw as a single row: no escape sequences, no control bytes, no breaks.
     *
     * Applied BEFORE `Width::truncate()`, which happens to run `Ansi::strip()`
     * internally but is a width tool, not a security boundary — LF, CR, TAB,
     * BEL, NUL and DEL all survive it.
     */
    public static function of(string $raw): string
    {
        $observer = self::$sanitizeObserver;
        if ($observer !== null) {
            $observer(\strlen($raw));
        }
        // \p{C} covers C0/C1 controls plus format code points such as bidi
        // overrides, catching anything untrusted() left behind by design.
        $flat = preg_replace('/[\p{C}\s]+/u', ' ', Sanitize::untrusted($raw));

        if ($flat === null) {
            // Invalid UTF-8 makes the /u pattern bail; sweep byte-wise instead
            // so malformed input can never smuggle a break into a frame.
            $flat = preg_replace('/[[:cntrl:][:space:]]+/', ' ', $raw) ?? '';
        }

        return trim($flat);
    }

    /**
     * {@see of()} for a row that shows at most $cells cells of $raw: the same
     * row, without flattening a value that may run to megabytes.
     *
     * A pane row paints the head of a value and the row's truncation drops
     * the rest, so only a head is flattened — one that, once flattened, still
     * runs past the row. The head widens until it does, or until it is the
     * whole value. Cutting it changes only its own tail: an escape sequence
     * the cut opens is dropped to the end (as a whole one would be), and a
     * space the trim eats or a combining mark the cut loses sits past the
     * row's last cell. Text that is not valid UTF-8 is the one difference: a
     * valid head takes {@see of()}'s stricter pattern sweep where the whole
     * value would take the byte-wise one.
     *
     * The widening stops at {@see headCeiling()} bytes, so the work is
     * bounded by the row's cells whatever the value's size. A value that
     * flattens to almost nothing — megabytes of control bytes, blank lines
     * or escape sequences, which {@see of()} collapses to a space or drops —
     * would otherwise widen to its whole length on every frame that paints
     * it. Such a head is painted as far as it reaches, then
     * {@see HEAD_CUT_MARK}, so the row says more follows rather than
     * claiming to be the whole value: only these pathological values paint
     * differently from flattening the whole value.
     */
    public static function head(string $raw, int $cells): string
    {
        $cells = max(1, $cells);
        $ceiling = self::headCeiling($cells);
        $limit = $cells * self::HEAD_BYTES_PER_CELL;
        while (\strlen($raw) > $limit) {
            $flat = self::of(Width::clipBytes($raw, $limit, ''));
            if (Width::truncate($flat, $cells + self::HEAD_MARGIN_CELLS) !== $flat) {
                return $flat;
            }
            if ($limit >= $ceiling) {
                return $flat === '' ? self::HEAD_CUT_MARK : $flat . ' ' . self::HEAD_CUT_MARK;
            }
            $limit = min($limit * 4, $ceiling);
        }

        return self::of($raw);
    }

    /**
     * The most bytes {@see head()} flattens for a row of $cells: room for
     * heavily styled text (an escape sequence on every character), and a
     * floor so a narrow row still reaches past a long run of styling.
     */
    private static function headCeiling(int $cells): int
    {
        return max(self::HEAD_CEILING_MIN_BYTES, $cells * self::HEAD_CEILING_BYTES_PER_CELL);
    }

    /**
     * Test seam: arm (or disarm with null) an observer told the byte length
     * of every value {@see of()} flattens. Tests only.
     *
     * @param (\Closure(int): void)|null $observer
     */
    public static function observeSanitizedBytesForTesting(?\Closure $observer): void
    {
        self::$sanitizeObserver = $observer;
    }

    /**
     * {@see of()} plus a Private-Use sweep — the boundary for text that ends up
     * INSIDE a bordered pane rather than on a label row.
     *
     * `untrusted()` leaves the Private-Use block alone because it is printable,
     * and the block hosts both sugar-mouse's zone sentinels (U+E000/U+E001)
     * and sugar-core's image markers (U+E002 upward), so a model or tool that
     * echoes one back forges a clickable region (or a graphics placeholder) in
     * our own frame. Every
     * pane that renders a live agent buffer wants both halves;
     * {@see AgentDashboardPane} and {@see AgentSplitColumn} each carried their
     * own copy of exactly this pair before it moved here.
     */
    public static function safe(string $raw): string
    {
        return self::of(self::stripPrivateUse($raw));
    }

    /** Drop every Private-Use code point (U+E000–U+F8FF and the astral planes). */
    private static function stripPrivateUse(string $raw): string
    {
        $stripped = preg_replace('/\p{Co}/u', '', $raw);
        if ($stripped !== null) {
            return $stripped;
        }

        // Invalid UTF-8 bails the /u pattern; sweep the BMP Private-Use area's
        // literal UTF-8 byte ranges instead so malformed output — which a
        // byte-tail cut can produce on its own — cannot smuggle a sentinel in.
        return (string) preg_replace(
            '/\xEE[\x80-\xBF][\x80-\xBF]|\xEF[\x80-\xA3][\x80-\xBF]/',
            '',
            $raw,
        );
    }
}
