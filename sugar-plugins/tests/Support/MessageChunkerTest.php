<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Support;

use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Support\MessageChunker;

/**
 * Engine-level pins for the shared outbound chunker, run under BOTH platform
 * currencies: the Discord door counts UTF-16 code units (2000-unit / 17-line
 * caps, 32000 single-pass floor) and the Teams door counts codepoints
 * (3800/40 caps, 300000 floor). The two channel bundles' mirror suites are
 * the source; the fenced-block legs marked as CommonMark law pin the adopted
 * ' {0,3}' tolerance for both platforms — a fence opened with 1-3 spaces
 * toggles the block state exactly like a bare one, while a 4-space lookalike
 * is indented code and must never receive synthetic fence lines.
 */
final class MessageChunkerTest extends TestCase
{
    private const EMOJI = "\u{1F600}";
    private const UTF16 = 'utf16';
    private const CODEPOINTS = 'codepoints';

    /** @param self::UTF16|self::CODEPOINTS $currency */
    private static function measure(string $currency): callable
    {
        return $currency === self::UTF16
            ? [MessageChunker::class, 'utf16Units']
            : [MessageChunker::class, 'codepoints'];
    }

    /** @param self::UTF16|self::CODEPOINTS $currency */
    private static function floor(string $currency): int
    {
        return $currency === self::UTF16 ? 32000 : 300000;
    }

    /** @return list<string> */
    private static function cut(string $body, int $limit, int $maxLines, string $currency): array
    {
        return MessageChunker::split($body, $limit, $maxLines, self::measure($currency), self::floor($currency));
    }

    public function testEmptyAndPurelyBlankTextProduceNoChunks(): void
    {
        foreach ([self::UTF16, self::CODEPOINTS] as $currency) {
            [$limit, $maxLines] = $currency === self::UTF16 ? [2000, 17] : [3800, 40];
            $this->assertSame([], self::cut('', $limit, $maxLines, $currency));
            $this->assertSame([], self::cut("   \n  ", $limit, $maxLines, $currency));
        }
    }

    public function testShortTextPassesThroughTrimmedAsOneChunk(): void
    {
        foreach ([self::UTF16, self::CODEPOINTS] as $currency) {
            [$limit, $maxLines] = $currency === self::UTF16 ? [2000, 17] : [3800, 40];
            $this->assertSame(['hello'], self::cut('  hello  ', $limit, $maxLines, $currency));
        }
    }

    public function testTheTwoCurrenciesCountTheWayTheirDoorsClaim(): void
    {
        $this->assertSame(0, MessageChunker::utf16Units(''));
        $this->assertSame(1, MessageChunker::utf16Units('a'));
        $this->assertSame(2, MessageChunker::utf16Units(self::EMOJI));
        $this->assertSame(4, MessageChunker::utf16Units('aé' . self::EMOJI));
        $this->assertSame(2, MessageChunker::codepoints('a' . self::EMOJI));
    }

    public function testTextExactlyAtTheLimitRidesTheFastPathInEachCurrency(): void
    {
        // 1000 astral glyphs are exactly 2000 UTF-16 units: the cap holds,
        // no split, byte-identical single chunk.
        $astral1000 = str_repeat(self::EMOJI, 1000);
        $this->assertSame([$astral1000], self::cut($astral1000, 2000, 17, self::UTF16));
        // In codepoint currency the same text is only 1000 units under a
        // 2000 cap — also a fast path, proving the measure is honored.
        $this->assertSame([$astral1000], self::cut($astral1000, 2000, 17, self::CODEPOINTS));
    }

    public function testFourThousandAstralUnitsSplitIntoUnitBudgetedChunks(): void
    {
        $text = str_repeat(self::EMOJI, 4000);
        $chunks = self::cut($text, 2000, 17, self::UTF16);
        $this->assertCount(5, $chunks);
        // The 16-unit fence headroom is the load-bearing number: a chunk
        // sized to the raw cap would leave nothing for its reopen tail.
        $this->assertSame(1984, MessageChunker::utf16Units($chunks[0]));
        foreach ($chunks as $chunk) {
            $this->assertLessThanOrEqual(2000, MessageChunker::utf16Units($chunk));
        }
        $this->assertSame(4000, array_sum(array_map(
            static fn (string $chunk): int => mb_strlen($chunk, 'UTF-8'),
            $chunks,
        )));
    }

    public function testAnAstralHeavySpacedLineKeepsEveryChunkUnderTheCap(): void
    {
        $text = str_repeat(self::EMOJI . 'a ', 1500);
        $chunks = self::cut($text, 2000, 17, self::UTF16);
        $this->assertGreaterThan(1, count($chunks));
        foreach ($chunks as $chunk) {
            $this->assertLessThanOrEqual(2000, MessageChunker::utf16Units($chunk));
        }
        $this->assertSame(trim($text), implode(' ', $chunks));
    }

    public function testTheLineBudgetCapsEveryChunkInBothCurrencies(): void
    {
        $body = implode("\n", array_map(
            static fn (int $n): string => 'line number ' . $n,
            range(1, 40),
        ));
        foreach ([self::UTF16, self::CODEPOINTS] as $currency) {
            $chunks = self::cut($body, 2000, 17, $currency);
            $this->assertGreaterThanOrEqual(3, count($chunks));
            foreach ($chunks as $chunk) {
                $this->assertLessThanOrEqual(17, substr_count($chunk, "\n") + 1);
            }
        }
    }

    public function testFencedBlocksStayBalancedAcrossChunksInBothCurrencies(): void
    {
        $body = "intro line\n```php\n"
            . implode("\n", array_map(static fn (int $n): string => '$x = ' . $n . ';', range(1, 30)))
            . "\n```\noutro line";
        foreach ([self::UTF16, self::CODEPOINTS] as $currency) {
            $chunks = self::cut($body, 500, 8, $currency);
            $this->assertGreaterThanOrEqual(2, count($chunks));
            foreach ($chunks as $chunk) {
                $this->assertSame(0, preg_match_all('/^```/m', $chunk) % 2);
            }
            $this->assertStringStartsWith('intro line', $chunks[0]);
            // A chunk that opens mid-block reopens it with the source info
            // string; the last chunk closes and carries the tail.
            $this->assertStringStartsWith('```php', (string) end($chunks));
            $this->assertStringContainsString('outro line', (string) end($chunks));
        }
    }

    public function testAChunkBeginningMidFenceReopensWithTheSourceInfoString(): void
    {
        $body = "```py\nprint(1)\nprint(2)\n```";
        foreach ([self::UTF16, self::CODEPOINTS] as $currency) {
            $chunks = self::cut($body, 60, 2, $currency);
            $this->assertGreaterThanOrEqual(2, count($chunks));
            foreach ($chunks as $chunk) {
                $this->assertSame(0, preg_match_all('/^```/m', $chunk) % 2);
            }
            $this->assertStringStartsWith('```py', $chunks[0]);
            $this->assertStringContainsString('print(2)', (string) end($chunks));
        }
    }

    public function testIndentedFencesToggleTheBlockStateLikeBareOnes(): void
    {
        // The adopted CommonMark law: 1-3 leading spaces are still a fence.
        // Discord formerly read these as prose; the tolerance is an
        // improvement, not a regression, and is now pinned for both doors.
        $body = "intro line\n  ```php\n"
            . implode("\n", array_map(static fn (int $n): string => '$x = ' . $n . ';', range(1, 30)))
            . "\n   ```\noutro line";
        foreach ([self::UTF16, self::CODEPOINTS] as $currency) {
            $chunks = self::cut($body, 500, 8, $currency);
            $this->assertGreaterThanOrEqual(2, count($chunks));
            foreach ($chunks as $chunk) {
                $this->assertSame(0, preg_match_all('/^ {0,3}```/m', $chunk) % 2);
            }
            $this->assertStringStartsWith('intro line', $chunks[0]);
            $this->assertStringContainsString('outro line', (string) end($chunks));
        }
    }

    public function testAFourSpaceIndentedFenceIsIndentedCodeNotABlockEdge(): void
    {
        // The ceiling leg: the tolerance stops at three spaces. A synthetic
        // fence decorating an indented-code lookalike would corrupt the
        // block that was never a fence.
        $body = "intro line\n    ```php\n"
            . implode("\n", array_map(static fn (int $n): string => '$x = ' . $n . ';', range(1, 30)))
            . "\ntrailing prose";
        foreach ([self::UTF16, self::CODEPOINTS] as $currency) {
            $chunks = self::cut($body, 500, 8, $currency);
            $this->assertGreaterThanOrEqual(2, count($chunks));
            foreach ($chunks as $chunk) {
                $this->assertStringNotContainsString("\n```", "\n" . $chunk);
            }
            $this->assertStringStartsWith('intro line', $chunks[0]);
            $this->assertStringContainsString('trailing prose', (string) end($chunks));
        }
    }

    public function testPureFenceNoiseIsDroppedRatherThanSent(): void
    {
        foreach ([self::UTF16, self::CODEPOINTS] as $currency) {
            [$limit, $maxLines] = $currency === self::UTF16 ? [2000, 17] : [3800, 40];
            $this->assertSame([], self::cut("```php\n```", $limit, $maxLines, $currency));
        }
    }

    public function testTheSinglePassMatchesTheOriginalGreedyCutOnRandomLines(): void
    {
        $alphabet = [' ', ' ', ' ', "\t", "\r", "\x0B", "\0", 'a', 'bc', 'é', '中', self::EMOJI, '  '];
        foreach ([self::UTF16, self::CODEPOINTS] as $currency) {
            mt_srand(20261116);
            for ($case = 0; $case < 400; $case++) {
                $line = '';
                while (mb_strlen($line, 'UTF-8') < 220) {
                    $line .= $alphabet[mt_rand(0, count($alphabet) - 1)];
                }
                $limit = 1 + mt_rand(0, 59);
                $this->assertSame(
                    self::referenceWordSplit($line, $limit, $currency),
                    MessageChunker::wordSplitSinglePass($line, $limit, self::measure($currency)),
                    'currency ' . $currency . ' line ' . bin2hex($line) . ' limit ' . $limit,
                );
            }
        }
    }

    public function testWordSplitKeepsTheOriginalCutOnInvalidUtf8InBothCurrencies(): void
    {
        $alphabet = [' ', ' ', "\t", 'a', 'bc', 'é', '中', self::EMOJI, "\xff", "\xc3", "\xe4\xb8", "\x80"];
        foreach ([self::UTF16, self::CODEPOINTS] as $currency) {
            mt_srand(20261117);
            for ($case = 0; $case < 300; $case++) {
                $line = '';
                while (strlen($line) < 200) {
                    $line .= $alphabet[mt_rand(0, count($alphabet) - 1)];
                }
                $limit = 1 + mt_rand(0, 59);
                // Invalid input must take the ORIGINAL cut on both doors —
                // the single pass cannot decode its way through a stray byte.
                $this->assertSame(
                    self::referenceWordSplit($line, $limit, $currency),
                    MessageChunker::wordSplit($line, $limit, self::measure($currency), self::floor($currency)),
                    'currency ' . $currency . ' line ' . bin2hex($line) . ' limit ' . $limit,
                );
            }
        }
    }

    public function testLongValidLinesMatchTheOriginalCutAboveTheirCutoffs(): void
    {
        // Discord's fixture lands above the 32000-unit floor; Teams' above
        // the 300000-codepoint floor. Both must equal the original's cut.
        $line = str_repeat('word ' . self::EMOJI . ' chunk ', 2600);
        $this->assertSame(
            self::referenceWordSplit($line, 3800, self::UTF16),
            MessageChunker::wordSplit($line, 3800, self::measure(self::UTF16), self::floor(self::UTF16)),
        );
        $long = str_repeat('word ' . self::EMOJI . ' chunk ', 26000);
        $this->assertSame(
            self::referenceWordSplit($long, 3800, self::CODEPOINTS),
            MessageChunker::wordSplit($long, 3800, self::measure(self::CODEPOINTS), self::floor(self::CODEPOINTS)),
        );
    }

    public function testRealScaleLongLinesStayUnderTheCapWithEveryWordKept(): void
    {
        $chunks = self::cut(str_repeat('word ' . self::EMOJI . ' chunk ', 20000), 2000, 17, self::UTF16);
        $this->assertGreaterThan(100, count($chunks));
        foreach ($chunks as $chunk) {
            $this->assertLessThanOrEqual(2000, MessageChunker::utf16Units($chunk));
        }
        $this->assertStringEndsWith('chunk', trim((string) end($chunks)));

        $chunks = self::cut(str_repeat('word ' . self::EMOJI . ' chunk ', 25000), 3800, 40, self::CODEPOINTS);
        $this->assertGreaterThan(50, count($chunks));
        foreach ($chunks as $chunk) {
            $this->assertLessThanOrEqual(3800, MessageChunker::codepoints($chunk));
        }
    }

    public function testTheSinglePassCostGrowsLinearlyInBothCurrencies(): void
    {
        // Pins the algorithmic property: quadrupling the line roughly
        // quadruples the time (the original quadratic walk ran 10-13x on the
        // same hosts). Test-side timing of a pure function; no model paths.
        $pairs = [
            [self::UTF16, 2600, 10400, 2000],
            [self::CODEPOINTS, 5000, 20000, 3800],
        ];
        foreach ($pairs as [$currency, $smallReps, $largeReps, $limit]) {
            $small = str_repeat('word ' . self::EMOJI . ' chunk ', $smallReps);
            $large = str_repeat('word ' . self::EMOJI . ' chunk ', $largeReps);
            $measure = self::measure($currency);
            $bestSmall = PHP_INT_MAX;
            $bestLarge = PHP_INT_MAX;
            for ($run = 0; $run < 5; $run++) {
                $start = hrtime(true);
                MessageChunker::wordSplitSinglePass($small, $limit, $measure);
                $bestSmall = min($bestSmall, hrtime(true) - $start);
                $start = hrtime(true);
                MessageChunker::wordSplitSinglePass($large, $limit, $measure);
                $bestLarge = min($bestLarge, hrtime(true) - $start);
            }
            $ratio = $bestLarge / max(1, $bestSmall);
            $this->assertLessThan(6.0, $ratio, 'currency ' . $currency . ' ratio ' . $ratio);
        }
    }

    public function testInvalidUtf8StrayBytesNeverLandInAChunkInEitherShape(): void
    {
        // A lone stray byte rides in a SHORT line (the original cut path)
        // and a LONG one (single-pass dispatch above the floor). Its echo
        // would brick the platform's own JSON encoder downstream.
        $short = str_repeat('ab ', 800) . "\xff" . str_repeat(' xy', 400);
        $joined = implode("\n", self::cut($short, 2000, 17, self::UTF16));
        $this->assertStringNotContainsString("\xff", $joined);
        $this->assertSame(1, substr_count($joined, '?'));

        $long = str_repeat('word ', 15000) . "\xff" . str_repeat('chunk ', 5000);
        $joined = implode("\n", self::cut($long, 3800, 40, self::CODEPOINTS));
        $this->assertStringNotContainsString("\xff", $joined);
        $this->assertSame(1, substr_count($joined, '?'));
    }

    /**
     * The original greedy cut, rebuilt here as a per-currency oracle: cut at
     * the last space inside a window of $room units (space-free windows cut
     * at the window edge), then trim as the shipped code does. The window is
     * a per-character width walk: in codepoint currency every width is 1, so
     * the walk degenerates to the Teams oracle's raw $room; in UTF-16 units
     * it reproduces the Discord oracle's astral-aware window exactly. This is
     * the quadratic walk the single pass must match — per platform, not one
     * shape for both currencies: Teams' original sliced the raw $room
     * characters; Discord's original walked widths character by character
     * (astral-aware). The walk degenerates to the raw slice under a
     * codepoint measure ONLY on valid UTF-8 — on stray bytes mb_str_split
     * glues 2-width pseudo-characters — so the invalid-UTF-8 differential
     * must carry each platform's real window or it compares the engine
     * against itself instead of against its original. Dated 2026-12-12
     * [FIX-MSTCH]: this oracle walked for both currencies and stayed green
     * over the dedupe that moved the Teams invalid cut; the bundle suites
     * caught that.
     *
     * @param self::UTF16|self::CODEPOINTS $currency
     * @return list<string>
     */
    private static function referenceWordSplit(string $body, int $limit, string $currency): array
    {
        $measure = self::measure($currency);
        $room = max(16, $limit - 16);
        $astralWidth = $measure("\u{1F600}") === 2 ? 2 : 1;
        $pieces = [];
        while ($measure($body) > $room) {
            if ($astralWidth === 1) {
                $window = $room; // Teams' original: the raw slice
            } else {
                $window = 0;
                $units = 0;
                foreach (mb_str_split($body, 1, 'UTF-8') as $character) {
                    $width = $measure($character);
                    if ($units + $width > $room) {
                        break;
                    }
                    $units += $width;
                    $window++;
                }
            }
            $cut = mb_strrpos(mb_substr($body, 0, $window, 'UTF-8'), ' ', 0, 'UTF-8');
            $cut = $cut === false ? $window : $cut + 1;
            $pieces[] = rtrim(mb_substr($body, 0, $cut, 'UTF-8'));
            $body = ltrim(mb_substr($body, $cut, null, 'UTF-8'));
        }
        if ($body !== '') {
            $pieces[] = $body;
        }
        return $pieces;
    }
}
