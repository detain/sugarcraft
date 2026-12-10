<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Support;

/**
 * Model output → platform messages, as one engine for every channel bundle.
 *
 * Composition is shared; the caps are per-platform and passed in by the
 * bundle: a $measure callable says what a string costs the platform (a
 * client counting UTF-16 code units pays 2 for one astral emoji — counting
 * codepoints instead under-budgets astral-heavy replies by up to half and
 * invites the API's 400-reject; a client counting codepoints pays 1), and
 * $singlePassMin (in that same currency) is where the single-pass cut starts
 * earning its decode — measured crossovers sit near 32k units / 300k
 * codepoints, so each platform keeps its own tuned number. Chunking happens
 * here, never in the model loop.
 *
 * Fences, by construction: pass one records the fence state before and
 * after every source line; pass two fills chunks and, wherever a chunk
 * starts with a fence open or ends with one still open, closes it and
 * reopens it with the same info string as a synthetic line — counted
 * against the character limit, never against the line budget. The bookkeeping
 * is the fixed shape: $chunkStart holds the line index of the chunk's first
 * line, never a first-key lookup whose semantics break when a chunk opens
 * mid-fence. Fences tolerate up to 3 leading spaces exactly like CommonMark
 * does (a 4th is indented code, NOT a block edge) — an indented open read as
 * prose used to let a chunk boundary split the block and re-add a synthetic
 * fence on top of real ones.
 *
 * Pure: same text + same limits + same measure, same chunks.
 */
final class MessageChunker
{
    /** The bytes PHP's ltrim/rtrim strip by default. All are ASCII, so each is one byte, one codepoint and one UTF-16 unit. */
    private const TRIM_BYTES = " \t\n\r\0\x0B";

    /**
     * UTF-16 little-endian code units — pure bytes: no BOM, fixed order,
     * never a guess. Same text in, same count out.
     */
    public static function utf16Units(string $text): int
    {
        return \strlen(\mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')) >> 1;
    }

    /** Unicode codepoints — the currency for platforms that budget per character. */
    public static function codepoints(string $text): int
    {
        return \mb_strlen($text, 'UTF-8');
    }

    /**
     * @param callable(string):int $measure    the platform's cost of a string
     * @param int                  $singlePassMin lines at least this expensive (in $measure's currency) take the single-pass cut
     *
     * @return list<string>
     */
    public static function split(string $text, int $limit, int $maxLines, callable $measure, int $singlePassMin): array
    {
        $text = \trim($text);
        if ($text === '') {
            return [];
        }
        if ($measure($text) <= $limit && \substr_count($text, "\n") + 1 <= $maxLines) {
            return self::dropNoise([$text]);
        }

        $lines = \explode("\n", $text);

        // Pass 1: fence state before/after every line. A ``` line toggles:
        // the first opens (info string, possibly ""), the next closes.
        $fence = null;
        $before = $after = [];
        foreach ($lines as $i => $line) {
            $before[$i] = $fence;
            if (\preg_match('/^ {0,3}```(\S*)/', $line, $m) === 1) {
                $fence = $fence === null ? $m[1] : null;
            }
            $after[$i] = $fence;
        }

        $synthetic = static fn (?string $info, string $edge): int => $info === null ? 0 : ($edge === 'open' ? $measure('```' . $info) + 1 : 4);
        $decorate = static function (string $chunk, ?string $open, ?string $close): string {
            if ($open !== null) {
                $chunk = '```' . $open . "\n" . $chunk;
            }
            if ($close !== null) {
                $chunk .= "\n```";
            }

            return $chunk;
        };

        // Pass 2: greedy fill.
        $out = [];
        $chunk = [];          // real source lines of the chunk being filled
        $chunkStart = 0;      // line index of $chunk's first line (fence bookkeeping)
        $chunkChars = 0;
        $i = 0;
        $n = \count($lines);
        while ($i < $n) {
            $line = $lines[$i];
            $lineLen = $measure($line);

            if ($lineLen > $limit) {
                // A line that cannot fit alone: word-split it around the
                // fence, each piece balanced and its own chunk.
                $openHere = $before[$i];
                $closeHere = $after[$i];
                foreach (self::wordSplit($line, $limit, $measure, $singlePassMin) as $piece) {
                    $out[] = $decorate($piece, $openHere, $closeHere ?? $openHere);
                }
                $i++;
                continue;
            }

            $tryChars = $chunk === [] ? $lineLen : $chunkChars + 1 + $lineLen;
            $overhead = $synthetic($before[$i] ?? null, 'open') + $synthetic($after[$i] ?? null, 'close');
            $fits = $tryChars + $overhead <= $limit && \count($chunk) + 1 <= $maxLines;

            if (!$fits && $chunk !== []) {
                $out[] = $decorate(\implode("\n", $chunk), $before[$chunkStart], $after[$i - 1]);
                $chunk = [];
                $chunkChars = 0;
                continue; // re-try this line into the fresh chunk
            }

            if ($chunk === []) {
                $chunkStart = $i;
            }
            $chunk[] = $line;
            $chunkChars = $chunkChars === 0 ? $lineLen : $chunkChars + 1 + $lineLen;
            $i++;
        }

        if ($chunk !== []) {
            $out[] = $decorate(\implode("\n", $chunk), $before[$chunkStart], $after[$n - 1]);
        }

        return self::dropNoise($out);
    }

    /**
     * Chunks that are empty, or nothing but fence decoration, carry no text
     * and are never sent — the law holds for the fast path too. The noise
     * law must see indented fence lines exactly like pass 1 does (same
     * CommonMark tolerance), or a fence-only chunk survives here but not there.
     *
     * @param list<string> $chunks
     *
     * @return list<string>
     */
    public static function dropNoise(array $chunks): array
    {
        $chunks = \array_values(\array_filter($chunks, static fn (string $c): bool => \trim($c) !== ''));

        return \array_values(\array_filter(
            $chunks,
            static fn (string $c): bool => \trim((string) \preg_replace('/^ {0,3}```\S*$/m', '', $c)) !== '',
        ));
    }

    /**
     * Cuts a line that cannot fit alone into pieces of at most $room units
     * (in $measure's currency): each piece ends after the last space inside
     * its window, or at the window's edge when there is no space. Leading
     * whitespace of the remainder is dropped, the first piece keeps the line's
     * own left edge.
     *
     * Invalid UTF-8 and short lines take the original cut, byte for byte. The
     * single pass reads stray bytes differently (the old mb_substr / mb_strlen /
     * mb_str_split mix disagreed on them), so it is only used on valid UTF-8,
     * where it cuts identically to the original (the oracle test pins this).
     *
     * @param callable(string):int $measure
     *
     * @return list<string>
     */
    public static function wordSplit(string $line, int $limit, callable $measure, int $singlePassMin): array
    {
        if ($measure($line) < $singlePassMin || !\mb_check_encoding($line, 'UTF-8')) {
            return self::wordSplitOriginal($line, $limit, $measure);
        }

        return self::wordSplitSinglePass($line, $limit, $measure);
    }

    /**
     * The original greedy cut: quadratic, since each piece re-measures and
     * re-slices the remaining body. The window walks codepoints whose widths
     * still fit $room, so slicing stays in codepoint space (mb_substr's
     * currency) while the budget rides $measure — a hard-cut piece never
     * straddles its ceiling and a surrogate pair is never split in half. For a
     * codepoint-currency measure every width is 1 and the walk degenerates to
     * exactly $room characters, which is what a codepoints-currency platform
     * slices directly.
     *
     * @param callable(string):int $measure
     *
     * @return list<string>
     */
    public static function wordSplitOriginal(string $line, int $limit, callable $measure): array
    {
        $room = \max(16, $limit - 16); // headroom for the fence decoration
        $pieces = [];
        $body = $line;
        while ($measure($body) > $room) {
            $window = self::unitsWindow($body, $room, $measure);
            $cut = \mb_strrpos(\mb_substr($body, 0, $window), ' ');
            $cut = $cut === false ? $window : $cut + 1;
            $pieces[] = \rtrim(\mb_substr($body, 0, $cut));
            $body = \ltrim(\mb_substr($body, $cut));
        }
        if ($body !== '') {
            $pieces[] = $body;
        }

        return $pieces;
    }

    /**
     * The same cut as wordSplitOriginal on valid UTF-8, in one scan with no
     * per-codepoint array. Positions are byte offsets. $win counts the
     * $measure units in [$start, $end), kept incrementally. The lead byte
     * gives each codepoint's byte length, and one probe of a sample astral
     * glyph gives its width in the platform's currency (2 for a UTF-16
     * client, 1 for a codepoint client), so a long line costs O(n).
     *
     * @param callable(string):int $measure
     *
     * @return list<string>
     */
    public static function wordSplitSinglePass(string $line, int $limit, callable $measure): array
    {
        $room = \max(16, $limit - 16); // headroom for the fence decoration
        $bytes = \strlen($line);
        $total = $measure($line);
        $astralWidth = $measure("\u{1F600}") === 2 ? 2 : 1;

        $pieces = [];
        $consumed = 0; // measure units before $start
        $start = 0;    // byte offset of the piece being cut
        $end = 0;      // byte offset of the window end, exclusive: first codepoint that no longer fits
        $win = 0;      // measure units of [$start, $end)
        $space = -1;   // byte offset of the last ' ' below $end; $end only grows, so this never rescans
        while ($total - $consumed > $room) {
            while ($end < $bytes) {
                $lead = \ord($line[$end]);
                $step = $lead < 0x80 ? 1 : ($lead < 0xE0 ? 2 : ($lead < 0xF0 ? 3 : 4));
                $width = $step === 4 ? $astralWidth : 1;
                if ($win + $width > $room) {
                    break;
                }
                if ($lead === 0x20) {
                    $space = $end;
                }
                $win += $width;
                $end += $step;
            }
            $cut = $space >= $start ? $space + 1 : $end;
            $taken = \substr($line, $start, $cut - $start);
            $units = $measure($taken);
            $consumed += $units;
            $win -= $units;
            $pieces[] = \rtrim($taken);

            $start = $cut;
            $skip = $start < $bytes ? \strspn($line, self::TRIM_BYTES, $start) : 0;
            $consumed += $skip; // TRIM is ASCII: one unit per byte in every currency
            if ($start < $end) {
                $win -= \min($skip, $end - $start);
            }
            $start += $skip;
            $end = \max($end, $start);
        }
        if ($start < $bytes) {
            $pieces[] = \substr($line, $start);
        }

        return $pieces;
    }

    /** How many leading codepoints of $text fit within $room $measure units. */
    private static function unitsWindow(string $text, int $room, callable $measure): int
    {
        $fit = 0;
        $units = 0;
        foreach (\mb_str_split($text, 1, 'UTF-8') as $ch) {
            $width = $measure($ch);
            if ($units + $width > $room) {
                break;
            }
            $units += $width;
            ++$fit;
        }

        return $fit;
    }
}
