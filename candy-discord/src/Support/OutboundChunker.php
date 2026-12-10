<?php

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Support;

use SugarCraft\Plugins\Bridge\ChunkSplitter;
use SugarCraft\Plugins\Support\MessageChunker;

/**
 * Splits one outbound message into Discord-shaped chunks (docs/SPEC.md §7.7).
 *
 * Composition is shared (docs/SPEC.md §9.4); the limits are per-platform
 * (docs/SPEC.md §7.7: Discord 2000 UTF-16 units / 17 lines). Chunking
 * happens here, never in the model loop. Pure: same text + same limits,
 * same chunks.
 *
 * The engine moved to the bridge lib under P4-10C — Teams carried a
 * drift-only twin of the same walker. What stays bundle-side is exactly
 * what is Discord-shaped: the UTF-16 counting currency, the 2000/17 door,
 * and the measured single-pass floor below. The two private walk names
 * stay as thin delegators so this bundle's mirror suite keeps resolving
 * them by reflection.
 */
final class OutboundChunker implements ChunkSplitter
{
    /**
     * Below this many UTF-16 units the greedy original walk is used, above
     * it the linear single pass takes over. Measured on the same hosts:
     * the crossover sits between 24k and 32k units (13% faster at 40k,
     * 4.9x at 300k, 13.5x at 2M), and every realistic message lives far
     * below the floor — the fallback keeps its exact historical cut there.
     */
    public const SINGLE_PASS_MIN_UNITS = 32000;

    /**
     * @return list<string> same chunks as split(), with the face's own limits
     */
    public function chunk(string $text, int $limit, int $maxLines): array
    {
        return self::split($text, $limit, $maxLines);
    }

    /**
     * @return list<string> non-empty for non-empty text
     */
    public static function split(string $text, int $limit = 2000, int $maxLines = 17): array
    {
        return MessageChunker::split(
            $text,
            $limit,
            $maxLines,
            [MessageChunker::class, 'utf16Units'],
            self::SINGLE_PASS_MIN_UNITS,
        );
    }

    /**
     * Discord measures content in UTF-16 code units — its own client
     * validates a JS `content.length`, and astral glyphs (emoji outside the
     * BMP) cost two units there, not one. Counting codepoints instead would
     * silently over-packetize nothing and under-packetize everything that
     * matters: a 2000-codepoint message of emoji is ~4000 units and gets
     * rejected mid-request. This is the one length in the file that must
     * never become an mb_strlen.
     */
    public static function len(string $text): int
    {
        return MessageChunker::utf16Units($text);
    }

    /** @return list<string> */
    private static function wordSplit(string $line, int $limit): array
    {
        return MessageChunker::wordSplit(
            $line,
            $limit,
            [MessageChunker::class, 'utf16Units'],
            self::SINGLE_PASS_MIN_UNITS,
        );
    }

    /** @return list<string> */
    private static function wordSplitSinglePass(string $line, int $limit): array
    {
        return MessageChunker::wordSplitSinglePass($line, $limit, [MessageChunker::class, 'utf16Units']);
    }
}
