<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Support;

use SugarCraft\Plugins\Bridge\ChunkSplitter;
use SugarCraft\Plugins\Support\MessageChunker;

/**
 * Splits one outbound message into Teams-shaped chunks (docs/SPEC.md §8.5).
 *
 * Composition is shared (docs/SPEC.md §9.4); the limits are per-platform
 * (docs/SPEC.md §8.5: Teams takes its caps from config — the webhook's
 * reply window and the message-size ceilings make a smaller default
 * friendlier than Discord's 2000/17, so the face passes its own). Chunking
 * happens here, never in the model loop. Pure: same text + same limits,
 * same chunks.
 *
 * The engine moved to the bridge lib under P4-10C — Discord carried a
 * drift-only twin of the same walker. What stays bundle-side is exactly
 * what is Teams-shaped: the codepoint counting currency, the 3800/40 door,
 * and the measured single-pass floor below. The two private walk names
 * stay as thin delegators so this bundle's mirror suite keeps resolving
 * them by reflection.
 */
final class OutboundChunker implements ChunkSplitter
{
    /**
     * Below this many codepoints the greedy original walk is used, above
     * it the linear single pass takes over. Measured on the word-emoji
     * fixture (min of 7 runs): the two cross at about 300k codepoints
     * (0.0273 s original, 0.0286 s single pass); at 400k the single pass
     * is 21% faster and at 1M it is 2.9x faster (0.295 s to 0.103 s).
     */
    private const SINGLE_PASS_MIN_CODEPOINTS = 300000;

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
    public static function split(string $text, int $limit = 3800, int $maxLines = 40): array
    {
        return MessageChunker::split(
            $text,
            $limit,
            $maxLines,
            [MessageChunker::class, 'codepoints'],
            self::SINGLE_PASS_MIN_CODEPOINTS,
        );
    }

    /**
     * Teams counts plain Unicode codepoints — mb_strlen is the whole story.
     */
    public static function len(string $text): int
    {
        return MessageChunker::codepoints($text);
    }

    /** @return list<string> */
    private static function wordSplit(string $line, int $limit): array
    {
        return MessageChunker::wordSplit(
            $line,
            $limit,
            [MessageChunker::class, 'codepoints'],
            self::SINGLE_PASS_MIN_CODEPOINTS,
        );
    }

    /** @return list<string> */
    private static function wordSplitSinglePass(string $line, int $limit): array
    {
        return MessageChunker::wordSplitSinglePass($line, $limit, [MessageChunker::class, 'codepoints']);
    }
}
