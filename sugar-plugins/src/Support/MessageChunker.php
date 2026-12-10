<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Support;

/**
 * The shared outbound chunking engine for channel bundles (docs/SPEC.md §9.4).
 *
 * Composition is shared; the LIMITS and the COUNTING CURRENCY are per
 * platform: one platform's client validates its own content.length in
 * UTF-16 code units (astral glyphs cost 2), the other counts codepoints.
 * Every size decision therefore flows through an injected $measure
 * callable(string):int, and the single-pass cutoff ($singlePassMin) is
 * passed in the same currency. Nothing here knows which platform it is
 * serving: the bundle doors supply limits, currency and cutoff.
 *
 * Chunking happens here, never in the model loop. Pure: same text, same
 * limits, same measure, same chunks. Fence law (CommonMark, adopted from
 * the stricter door): a ``` line with up to three leading spaces toggles
 * the block state; a fourth space makes it indented code, never an edge.
 * A chunk that begins or ends mid-block reopens/closes it with synthetic
 * fence lines, and the synthetic lines' cost rides the character budget.
 */
final class MessageChunker
{
    /**
     * Whitespace that must survive as a single unit under either currency
     * (all ASCII: one byte and one unit per character in both measures).
     */
    private const TRIM_BYTES = " \t\n\r\0\x0B";

    /**
     * Discord's currency: UTF-16 code units, the count its own client
     * validates. Astral glyphs cost 2 — a raw strlen or mb_strlen here
     * UNDER-counts and the platform then refuses the payload at send.
     */
    public static function utf16Units(string $text): int
    {
        return \strlen((string) \mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')) >> 1;
    }

    /**
     * The codepoint currency: astral glyphs cost 1.
     */
    public static function codepoints(string $text): int
    {
        return \mb_strlen($text, 'UTF-8');
    }

    /**
     * Split into chunks of at most $limit units (per $measure) and
     * $maxLines real lines each, fenced blocks balanced across boundaries.
     *
     * @param callable(string):int $measure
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
        // CommonMark fences tolerate up to 3 leading spaces (a 4th is
        // indented code, NOT a fence) — an indented open read as prose
        // would let a chunk boundary split the block and re-add a synthetic
        // fence on top of real ones.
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
        $chunkStart = 0;      // line index of $chunk's first line (fence bookkeeping —
                               // never a first-key lookup, whose semantics break when a
                               // chunk opens mid-fence and carries a synthetic head)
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
     * CommonMark tolerance), or a fence-only chunk survives here but not
     * there.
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
     * Cut a line that cannot fit alone into pieces of at most $room units:
     * each piece ends after the last space inside its window, or at the
     * window's edge when there is no space. Leading whitespace of the
     * remainder is dropped; the first piece keeps the line's own left edge.
     *
     * Valid input at least $singlePassMin units long takes the single pass;
     * shorter lines and invalid UTF-8 keep the original cut, byte for byte
     * (the single pass reads stray bytes differently — the old mb_substr /
     * mb_strlen mix disagreed on them — so it runs only where the two cut
     * identically, which the differential pins).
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
     * re-slices the remaining body. The window is per-currency, exactly as
     * each bundle shipped it before the engine moved here: the codepoint
     * measure (Teams) cut at the raw $room slice, and only the UTF-16
     * measure (Discord) walked widths character by character.
     *
     * @param callable(string):int $measure
     *
     * @return list<string>
     */
    public static function wordSplitOriginal(string $line, int $limit, callable $measure): array
    {
        $room = \max(16, $limit - 16); // headroom for the fence decoration
        // The once-probed currency discriminator, same as wordSplitSinglePass.
        // Under a codepoint measure the walk does NOT degenerate to $room on
        // invalid UTF-8 (mb_str_split glues stray bytes into 2-width pseudo-
        // characters mb_substr reads differently), and the Teams original
        // never walked — so on that door the slice stays raw. Dated 2026-12-12
        // [FIX-MSTCH]: the P4-10C dedupe had applied the walk to both.
        $astralWidth = $measure("\u{1F600}") === 2 ? 2 : 1;
        $pieces = [];
        $body = $line;
        while ($measure($body) > $room) {
            $window = $astralWidth === 1
                ? $room
                : self::unitsWindow($body, $room, $measure);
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
     * per-codepoint array. Positions are byte offsets. $win counts units in
     * [$start, $end), so the window never rescans; a piece's units come from
     * the measure and its trim run from strspn (TRIM_BYTES is ASCII: one
     * unit per byte in either currency), so a long line costs O(n).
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
        // The astral width, in this currency, probed once: 2 for a client
        // that counts UTF-16 code units, 1 where every codepoint is one.
        $astralWidth = $measure("\u{1F600}") === 2 ? 2 : 1;

        $pieces = [];
        $consumed = 0; // units before $start
        $start = 0;    // byte offset of the piece being cut
        $end = 0;      // byte offset of the window end, exclusive
        $win = 0;      // units in [$start, $end)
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
            $consumed += $skip;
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

    /**
     * How many characters at the head of $body fit into $room units.
     *
     * @param callable(string):int $measure
     */
    private static function unitsWindow(string $body, int $room, callable $measure): int
    {
        $units = 0;
        $fit = 0;
        foreach (\mb_str_split($body, 1, 'UTF-8') as $character) {
            $width = $measure($character);
            if ($units + $width > $room) {
                break;
            }
            $units += $width;
            ++$fit;
        }

        return $fit;
    }
}
