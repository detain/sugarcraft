<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests\Util;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\TokenEstimate;

/** Ported from candy-code's TokenProxyScriptWeightTest (direct ofText pins). */
final class TokenEstimateTest extends TestCase
{
    public function testAsciiIsCeilBytesOverFour(): void
    {
        self::assertSame(2, TokenEstimate::ofText('hello'));
        self::assertSame(0, TokenEstimate::ofText(''));
    }

    public function testLatinPunctuationIsNotReweighted(): void
    {
        foreach (['café naïve façade', 'it’s — “quoted” … done', "cafe\u{0301} re\u{0301}sume\u{0301}", '┌──┐│  │└──┘'] as $t) {
            self::assertSame((int) ceil(mb_strlen($t) / 4), TokenEstimate::ofText($t));
        }
    }

    public function testEmojiAreTwoTokensEach(): void
    {
        self::assertSame(2_000, TokenEstimate::ofText(str_repeat('😀', 1_000)));
    }

    public function testBmpPictographsCountOneTokenEach(): void
    {
        self::assertSame(4, TokenEstimate::ofText("✓ ⚠\u{FE0F}"));
    }

    public function testOtherScriptsWeighHalfAToken(): void
    {
        self::assertSame(100, TokenEstimate::ofText(str_repeat('ж', 200)));
    }

    public function testMixedTextSumsAndConcatenationAdds(): void
    {
        self::assertSame(6, TokenEstimate::ofText('Hello 世界 😀'));
        $en = str_repeat('word ', 400);
        $zh = str_repeat('中文', 200);
        self::assertSame(TokenEstimate::ofText($en) + TokenEstimate::ofText($zh), TokenEstimate::ofText($en . $zh));
    }

    public function testInvalidUtf8FallsBackToBytesOverThree(): void
    {
        $t = "\xFF\xFE" . str_repeat('a', 100);
        self::assertSame((int) ceil(strlen($t) / 3), TokenEstimate::ofText($t));
    }

    public function testToolSchemaPricesTheJsonEnvelope(): void
    {
        $json = json_encode(['name' => 'Read', 'description' => 'd', 'parameters' => ['type' => 'object']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        self::assertSame(TokenEstimate::ofText($json), TokenEstimate::ofToolSchema('Read', 'd', ['type' => 'object']));
    }

    public function testToolSchemasSumsDuckTypedTools(): void
    {
        $tool = new class {
            public function name(): string { return 'Read'; }
            public function description(): string { return 'd'; }
            public function inputSchema(): array { return ['type' => 'object']; }
        };
        self::assertSame(2 * TokenEstimate::ofToolSchema('Read', 'd', ['type' => 'object']), TokenEstimate::ofToolSchemas([$tool, $tool]));
        self::assertSame(0, TokenEstimate::ofToolSchemas([]));
    }

    public function testOfMessagesAddsTheRoleOverheadPerMessage(): void
    {
        self::assertSame(0, TokenEstimate::ofMessages([]));
        self::assertSame(TokenEstimate::ofText('hello') + 10, TokenEstimate::ofMessages(['hello']));
        self::assertSame(
            TokenEstimate::ofText('a') + TokenEstimate::ofText('世界') + 2 * TokenEstimate::MESSAGE_OVERHEAD,
            TokenEstimate::ofMessages((static function () {
                yield 'a';
                yield '世界';
            })()),
        );
    }

    /**
     * M63 provider matrix (sugar-core-129): the whole weight law read as
     * literal token counts, one row per weight-class decision.
     *
     * Every single-class row is FOUR copies of one codepoint, which makes the
     * expectation read as the weight itself — four weight-w codepoints are 4w
     * quarters, exactly w tokens — so no row can pass by rounding luck. The ¼
     * rows sit beside the wide set's own edges (U+23FF/U+2400, U+27BF/U+27C0,
     * U+2BFF/U+2C00, U+30FF/U+3100, U+31FF/U+3200, U+9FFF/U+A000, U+D7A3/
     * U+F900, U+FE0E/U+FE0F, U+FFEF/U+FFF0), so a retuned range cannot slide
     * past unnoticed.
     *
     * Literals rather than a formula on purpose: arithmetic in the test would
     * only be the code under test a second time.
     *
     * @return iterable<string, array{0: string, 1: int}>
     */
    public static function tierOutcomeCases(): iterable
    {
        // the ¼-token floor: ASCII, and everything the law does not reweight.
        yield 'empty' => ['', 0];
        yield 'ascii single' => ['a', 1];
        yield 'ascii exact quarter' => ['abcd', 1];
        yield 'ascii rounds up' => ['abcde', 2];
        yield 'ascii 4000cp' => [str_repeat('word ', 800), 1000];
        yield 'hello (calibration fixture)' => ['hello', 2];
        yield 'U+0041' => [str_repeat("\u{0041}", 4), 1];
        yield 'U+00A0' => [str_repeat("\u{00A0}", 4), 1];
        yield 'U+00E9' => [str_repeat("\u{00E9}", 4), 1];
        yield 'U+0100' => [str_repeat("\u{0100}", 4), 1];
        yield 'U+0250' => [str_repeat("\u{0250}", 4), 1];
        yield 'U+02B0' => [str_repeat("\u{02B0}", 4), 1];
        yield 'U+0300' => [str_repeat("\u{0300}", 4), 1];
        yield 'U+034F' => [str_repeat("\u{034F}", 4), 1];
        yield 'U+0600' => [str_repeat("\u{0600}", 4), 1];
        yield 'U+2014' => [str_repeat("\u{2014}", 4), 1];
        yield 'U+2026' => [str_repeat("\u{2026}", 4), 1];
        yield 'U+2190' => [str_repeat("\u{2190}", 4), 1];
        yield 'U+2400' => [str_repeat("\u{2400}", 4), 1];
        yield 'U+25A0' => [str_repeat("\u{25A0}", 4), 1];
        yield 'U+27C0' => [str_repeat("\u{27C0}", 4), 1];
        yield 'U+2E7F' => [str_repeat("\u{2E7F}", 4), 1];
        yield 'U+2FE0' => [str_repeat("\u{2FE0}", 4), 1];
        yield 'U+FAFF' => [str_repeat("\u{FAFF}", 4), 1];
        yield 'U+FE0E' => [str_repeat("\u{FE0E}", 4), 1];
        yield 'U+FFF0' => [str_repeat("\u{FFF0}", 4), 1];

        // ½ token: letters and marks of other alphabetic scripts.
        yield 'U+0370' => [str_repeat("\u{0370}", 4), 2];
        yield 'U+0400' => [str_repeat("\u{0400}", 4), 2];
        yield 'U+0401' => [str_repeat("\u{0401}", 4), 2];
        yield 'U+04FF' => [str_repeat("\u{04FF}", 4), 2];
        yield 'U+0500' => [str_repeat("\u{0500}", 4), 2];
        yield 'U+0531' => [str_repeat("\u{0531}", 4), 2];
        yield 'U+05D0' => [str_repeat("\u{05D0}", 4), 2];
        yield 'U+0627' => [str_repeat("\u{0627}", 4), 2];
        yield 'U+0905' => [str_repeat("\u{0905}", 4), 2];
        yield 'U+0E01' => [str_repeat("\u{0E01}", 4), 2];
        yield 'U+2C00' => [str_repeat("\u{2C00}", 4), 2];
        yield 'U+A000' => [str_repeat("\u{A000}", 4), 2];

        // 1 token: CJK, kana, Hangul, and the BMP pictograph ranges with their edges.
        yield 'U+1100' => [str_repeat("\u{1100}", 4), 4];
        yield 'U+200D' => [str_repeat("\u{200D}", 4), 4];
        yield 'U+2300' => [str_repeat("\u{2300}", 4), 4];
        yield 'U+23FF' => [str_repeat("\u{23FF}", 4), 4];
        yield 'U+2600' => [str_repeat("\u{2600}", 4), 4];
        yield 'U+26FF' => [str_repeat("\u{26FF}", 4), 4];
        yield 'U+2700' => [str_repeat("\u{2700}", 4), 4];
        yield 'U+27BF' => [str_repeat("\u{27BF}", 4), 4];
        yield 'U+2B00' => [str_repeat("\u{2B00}", 4), 4];
        yield 'U+2BFF' => [str_repeat("\u{2BFF}", 4), 4];
        yield 'U+2E80' => [str_repeat("\u{2E80}", 4), 4];
        yield 'U+2F00' => [str_repeat("\u{2F00}", 4), 4];
        yield 'U+2FD5' => [str_repeat("\u{2FD5}", 4), 4];
        yield 'U+2FF0' => [str_repeat("\u{2FF0}", 4), 4];
        yield 'U+3000' => [str_repeat("\u{3000}", 4), 4];
        yield 'U+3005' => [str_repeat("\u{3005}", 4), 4];
        yield 'U+3006' => [str_repeat("\u{3006}", 4), 4];
        yield 'U+3007' => [str_repeat("\u{3007}", 4), 4];
        yield 'U+3041' => [str_repeat("\u{3041}", 4), 4];
        yield 'U+3099' => [str_repeat("\u{3099}", 4), 4];
        yield 'U+309A' => [str_repeat("\u{309A}", 4), 4];
        yield 'U+309B' => [str_repeat("\u{309B}", 4), 4];
        yield 'U+30FF' => [str_repeat("\u{30FF}", 4), 4];
        yield 'U+3100' => [str_repeat("\u{3100}", 4), 4];
        yield 'U+3131' => [str_repeat("\u{3131}", 4), 4];
        yield 'U+31FF' => [str_repeat("\u{31FF}", 4), 4];
        yield 'U+3200' => [str_repeat("\u{3200}", 4), 4];
        yield 'U+4E00' => [str_repeat("\u{4E00}", 4), 4];
        yield 'U+9FFF' => [str_repeat("\u{9FFF}", 4), 4];
        yield 'U+AC00' => [str_repeat("\u{AC00}", 4), 4];
        yield 'U+D7A3' => [str_repeat("\u{D7A3}", 4), 4];
        yield 'U+F900' => [str_repeat("\u{F900}", 4), 4];
        yield 'U+FE0F' => [str_repeat("\u{FE0F}", 4), 4];
        yield 'U+FF00' => [str_repeat("\u{FF00}", 4), 4];
        yield 'U+FF01' => [str_repeat("\u{FF01}", 4), 4];
        yield 'U+FF61' => [str_repeat("\u{FF61}", 4), 4];
        yield 'U+FFDC' => [str_repeat("\u{FFDC}", 4), 4];
        yield 'U+FFE0' => [str_repeat("\u{FFE0}", 4), 4];
        yield 'U+FFEF' => [str_repeat("\u{FFEF}", 4), 4];

        // 2 tokens: every supplementary-plane codepoint, astral Han included.
        yield 'U+10000' => [str_repeat("\u{10000}", 4), 8];
        yield 'U+1F600' => [str_repeat("\u{1F600}", 4), 8];
        yield 'U+1F3FB' => [str_repeat("\u{1F3FB}", 4), 8];
        yield 'U+20000' => [str_repeat("\u{20000}", 4), 8];
        yield 'U+2A6B2' => [str_repeat("\u{2A6B2}", 4), 8];
        yield 'U+10FFFF' => [str_repeat("\u{10FFFF}", 4), 8];

        // the shapes a turn is actually made of.
        yield 'latin1 prose' => ['café naïve façade', 5];
        yield 'nfd prose (marks stay a quarter)' => ["cafe\u{0301} re\u{0301}sume\u{0301}", 4];
        yield 'smart punctuation' => ["it\u{2019}s \u{2014} \u{201C}quoted\u{201D} \u{2026} done", 6];
        yield 'box drawing' => ['┌──┐│  │└──┘', 3];
        yield 'cyrillic word' => ['привет', 3];
        yield 'greek word' => ['αβγ', 2];
        yield 'arabic word' => ['مرحبا', 3];
        yield 'hebrew word' => ['שלום', 2];
        yield 'thai word' => ['สวัสดี', 3];
        yield 'devanagari word' => ['नमस्ते', 3];
        yield 'cjk four' => ['你好世界', 4];
        yield 'hiragana' => ['ひらがな', 4];
        yield 'katakana' => ['カタカナ', 4];
        yield 'hangul' => ['한글', 2];
        yield 'bopomofo' => ['ㄅㄆ', 2];
        yield 'cjk punctuation' => ["\u{3000}\u{3001}\u{30FB}", 3];
        yield 'full and half width' => ['！＃｡', 3];
        yield 'emoji single' => ['😀', 2];
        yield 'emoji three' => ['😀😀😀', 6];
        yield 'family zwj sequence' => ["\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}", 8];
        yield 'heart plus vs16' => ["\u{2764}\u{FE0F}", 2];
        yield 'emoji plus skin modifier' => ["\u{1F600}\u{1F3FB}", 4];
        yield 'mixed turn' => ['Hello 世界 😀', 6];
        yield 'ascii cjk glue' => ['hello 世界', 4];
        yield 'four scripts one line' => ['turn said 世界 hello мир 😀', 10];
    }

    #[DataProvider('tierOutcomeCases')]
    public function testTierOutcomesMatchTheWeightLaw(string $text, int $tokens): void
    {
        self::assertSame($tokens, TokenEstimate::ofText($text));
    }

    /**
     * Tier outcomes across the provider roster: the message index at which a
     * history of identical turns first reads 85% of a window — the figure the
     * compactor's warn tier compares, and the one a reweighting of TokenEstimate
     * would move. An English history and a CJK history of the same character
     * count cross 4x apart, which is audit 15b-13's under-count staying shut.
     *
     * @return iterable<string, array{0: int, 1: string, 2: int}>
     */
    public static function tierCrossingCases(): iterable
    {
        yield 'claude 200k english' => [200_000, str_repeat('The tier moved after the compactor re-ran. ', 4), 3208];
        yield 'claude 200k cjk' => [200_000, str_repeat("\u{4E16}\u{754C}", 100), 810];
        yield 'claude 200k cyrillic' => [200_000, str_repeat("\u{043C}", 200), 1546];
        yield 'claude 200k emoji' => [200_000, str_repeat("\u{1F600}", 100), 810];
        yield 'claude 200k mixed' => [200_000, str_repeat("ok \u{4E16}\u{754C} \u{043C}\u{0438}\u{0440} \u{1F600}\n", 20), 1134];
        yield 'gemini 128k english' => [128_000, str_repeat('The tier moved after the compactor re-ran. ', 4), 2053];
        yield 'gemini 128k cjk' => [128_000, str_repeat("\u{4E16}\u{754C}", 100), 519];
        yield 'gemini 128k cyrillic' => [128_000, str_repeat("\u{043C}", 200), 990];
        yield 'gemini 128k emoji' => [128_000, str_repeat("\u{1F600}", 100), 519];
        yield 'gemini 128k mixed' => [128_000, str_repeat("ok \u{4E16}\u{754C} \u{043C}\u{0438}\u{0440} \u{1F600}\n", 20), 726];
        yield 'gpt-4o 32k english' => [32_000, str_repeat('The tier moved after the compactor re-ran. ', 4), 514];
        yield 'gpt-4o 32k cjk' => [32_000, str_repeat("\u{4E16}\u{754C}", 100), 130];
        yield 'gpt-4o 32k cyrillic' => [32_000, str_repeat("\u{043C}", 200), 248];
        yield 'gpt-4o 32k emoji' => [32_000, str_repeat("\u{1F600}", 100), 130];
        yield 'gpt-4o 32k mixed' => [32_000, str_repeat("ok \u{4E16}\u{754C} \u{043C}\u{0438}\u{0440} \u{1F600}\n", 20), 182];
        yield 'llama 8k english' => [8_192, str_repeat('The tier moved after the compactor re-ran. ', 4), 132];
        yield 'llama 8k cjk' => [8_192, str_repeat("\u{4E16}\u{754C}", 100), 34];
        yield 'llama 8k cyrillic' => [8_192, str_repeat("\u{043C}", 200), 64];
        yield 'llama 8k emoji' => [8_192, str_repeat("\u{1F600}", 100), 34];
        yield 'llama 8k mixed' => [8_192, str_repeat("ok \u{4E16}\u{754C} \u{043C}\u{0438}\u{0440} \u{1F600}\n", 20), 47];
    }

    #[DataProvider('tierCrossingCases')]
    public function testTierCrossingIndexAtTheWarnTier(int $budget, string $turn, int $crossesAt): void
    {
        $tier = (int) ceil($budget * 0.85);
        $perTurn = TokenEstimate::ofText($turn) + TokenEstimate::MESSAGE_OVERHEAD;

        $crosses = 0;
        $total = 0;
        for ($i = 1; $crosses === 0; $i++) {
            $total += $perTurn;
            if ($total >= $tier) {
                $crosses = $i;
            }
        }

        self::assertSame($crossesAt, $crosses);
        // The same figure through the door the compactor actually uses, and one
        // turn short of the crossing the tier must not have fired yet.
        self::assertSame($total, TokenEstimate::ofMessages(array_fill(0, $crosses, $turn)));
        self::assertLessThan($tier, $total - $perTurn);
    }

    /**
     * The invariant a single-pass rewrite of {@see TokenEstimate::ofText()}
     * would rest on: the whole-string figure is the sum of the per-codepoint
     * verdicts, so one alternation walk cannot disagree with the class scans.
     *
     * Exhaustive — every valid scalar value to U+10FFFF is weighted on its own
     * and the running total is compared against ofText() once per 1 KB of
     * subject, which is also what puts each class boundary next to its
     * neighbour. 0.7 s on this tree.
     *
     * M63 was measured and rejected (see the COST note on the class); these are
     * the two traps its prescription has to clear, with each magnitude measured
     * on this tree rather than reasoned about:
     *  - dropping OTHER_SCRIPT's exclusion and trusting alternation ORDER
     *    over-counts Latin, because branch 3 claims every ASCII letter the
     *    first two branches leave: a 27 KB mixed turn reads 9,800 tokens where
     *    the law says 7,175;
     *  - dropping WIDE's astral lookahead double-weights astral Han, so a lone
     *    U+20000 costs 11 quarters (3 tokens) instead of 8 (2) — the four-copy
     *    row above pins the 8.
     */
    public function testWholeStringScanIsTheSumOfPerCodepointVerdicts(): void
    {
        $divergences = [];
        $chunk = '';
        $chunkStart = 0;
        $quarters = 0;

        for ($cp = 0; $cp <= 0x10FFFF; $cp++) {
            if (($cp >= 0xD800 && $cp <= 0xDFFF) || ($cp >= 0xFDD0 && $cp <= 0xFDEF) || (($cp & 0xFFFE) === 0xFFFE)) {
                continue;
            }
            if ($chunk === '') {
                $chunkStart = $cp;
            }
            $chunk .= mb_chr($cp, 'UTF-8');
            $quarters += self::quarterWeight($cp);

            if (strlen($chunk) < 1024) {
                continue;
            }

            $expected = (int) ceil($quarters / 4);
            $actual = TokenEstimate::ofText($chunk);
            if ($expected !== $actual && count($divergences) < 20) {
                $divergences[] = sprintf('U+%04X..U+%04X: law %d, scan %d', $chunkStart, $cp, $expected, $actual);
            }
            $chunk = '';
            $quarters = 0;
        }

        self::assertSame([], $divergences, 'per-codepoint law and whole-string scan diverge: ' . implode('; ', $divergences));
    }

    /**
     * One codepoint's weight read off the documented law in isolation. The class
     * exclusions are unnecessary per codepoint: a single scalar value belongs to
     * exactly one tier once astral is settled first.
     */
    private static function quarterWeight(int $codepoint): int
    {
        $char = mb_chr($codepoint, 'UTF-8');

        if ($codepoint >= 0x10000) {
            return 8;
        }

        if (preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Bopomofo}'
            . '\x{3000}-\x{30FF}\x{3100}-\x{31FF}\x{FF00}-\x{FFEF}'
            . '\x{2300}-\x{23FF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{200D}\x{FE0F}]/u', $char) === 1) {
            return 4;
        }

        if (preg_match('/[\p{L}\p{M}]/u', $char) === 1 && preg_match('/[\p{Latin}\p{Inherited}]/u', $char) !== 1) {
            return 2;
        }

        return 1;
    }
}
