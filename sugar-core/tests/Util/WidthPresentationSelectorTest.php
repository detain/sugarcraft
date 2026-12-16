<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests\Util;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Width;

/**
 * VS15/VS16 presentation selectors are scored per grapheme cluster, as
 * charmbracelet/x/ansi.StringWidth scores them through rivo/uniseg: an
 * Extended_Pictographic base followed by U+FE0F is 2 cells, by U+FE0E 1 cell,
 * the last selector winning; any other base ignores the selector.
 *
 * Every cutting helper walks the same clusters, so a VS16 glyph at a budget
 * boundary is kept or dropped whole and the result never exceeds the budget.
 */
final class WidthPresentationSelectorTest extends TestCase
{
    /** @return iterable<string, array{0:string,1:int}> */
    public static function clusterWidths(): iterable
    {
        // VS16 widens a text-default Extended_Pictographic base.
        yield 'warning + VS16' => ["\u{26A0}\u{FE0F}", 2];
        yield 'heavy check + VS16' => ["\u{2714}\u{FE0F}", 2];
        yield 'red heart + VS16' => ["\u{2764}\u{FE0F}", 2];
        yield 'sun + VS16' => ["\u{2600}\u{FE0F}", 2];
        yield 'copyright + VS16 (2-byte base)' => ["\u{00A9}\u{FE0F}", 2];
        yield 'trade mark + VS16' => ["\u{2122}\u{FE0F}", 2];
        yield 'heart on fire ZWJ' => ["\u{2764}\u{FE0F}\u{200D}\u{1F525}", 2];
        yield 'person bouncing ball ZWJ' => ["\u{26F9}\u{FE0F}\u{200D}\u{2640}\u{FE0F}", 2];
        yield 'thermometer + VS16 (already wide)' => ["\u{1F321}\u{FE0F}", 2];
        // The bare bases keep their default presentation width.
        yield 'bare warning' => ["\u{26A0}", 1];
        yield 'bare heart' => ["\u{2764}", 1];
        yield 'bare watch (emoji presentation)' => ["\u{231A}", 2];
        // VS15 narrows an Extended_Pictographic base to its text glyph.
        yield 'watch + VS15' => ["\u{231A}\u{FE0E}", 1];
        yield 'warning + VS15' => ["\u{26A0}\u{FE0E}", 1];
        yield 'thermometer + VS15' => ["\u{1F321}\u{FE0E}", 1];
        // The last selector in the cluster wins, as in uniseg.
        yield 'VS15 then VS16' => ["\u{26A0}\u{FE0E}\u{FE0F}", 2];
        yield 'VS16 then VS15' => ["\u{26A0}\u{FE0F}\u{FE0E}", 1];
        // A keycap base is Emoji but not Extended_Pictographic: upstream
        // scores the digit alone, and so does this.
        yield 'keycap one' => ["1\u{FE0F}\u{20E3}", 1];
        yield 'keycap hash' => ["#\u{FE0F}\u{20E3}", 1];
        yield 'keycap star' => ["*\u{FE0F}\u{20E3}", 1];
        // Any other base ignores the selector.
        yield 'letter + VS16' => ["a\u{FE0F}", 1];
        yield 'ideograph + VS15' => ["\u{65E5}\u{FE0E}", 2];
        yield 'lone VS16' => ["\u{FE0F}", 0];
        yield 'lone VS15' => ["\u{FE0E}", 0];
        // In running text, inside SGR.
        yield 'between letters' => ["x\u{26A0}\u{FE0F}y", 4];
        yield 'styled' => ["\x1b[33m\u{26A0}\u{FE0F}\x1b[0m warn", 7];
        yield 'two in a row' => ["\u{2714}\u{FE0F}\u{2764}\u{FE0F}", 4];
    }

    #[DataProvider('clusterWidths')]
    public function testClusterWidth(string $s, int $expected): void
    {
        self::assertSame($expected, Width::string($s));
        self::assertSame($expected, Width::of($s));
    }

    public function testTruncateKeepsOrDropsTheVs16ClusterWhole(): void
    {
        $s = "ab\u{26A0}\u{FE0F}cd";
        self::assertSame('ab', Width::truncate($s, 2));
        self::assertSame('ab', Width::truncate($s, 3), 'the 2-cell cluster does not fit in 1 cell');
        self::assertSame("ab\u{26A0}\u{FE0F}", Width::truncate($s, 4));
        self::assertSame("ab\u{26A0}\u{FE0F}c", Width::truncate($s, 5));

        self::assertSame("\x1b[31mab\x1b[0m", Width::truncateAnsi("\x1b[31mab\u{26A0}\u{FE0F}\x1b[0m", 3));
        self::assertSame("\x1b[31mab\u{26A0}\u{FE0F}\x1b[0m", Width::truncateAnsi("\x1b[31mab\u{26A0}\u{FE0F}\x1b[0mcd", 4));
    }

    public function testEllipsisHelpersBudgetTheVs16ClusterAsTwoCells(): void
    {
        self::assertSame('ab…', Width::clipCells("ab\u{26A0}\u{FE0F}cd", 4));
        self::assertSame("\u{26A0}\u{FE0F}…", Width::clipCells("\u{26A0}\u{FE0F}\u{26A0}\u{FE0F}", 3));
        self::assertSame('ab...', Width::truncateEllipsis("ab\u{26A0}\u{FE0F}cdef", 6));
        self::assertSame("\u{26A0}\u{FE0F}\u{2026}\u{2714}\u{FE0F}", Width::truncateMiddle("\u{26A0}\u{FE0F}abcdef\u{2714}\u{FE0F}", 5));
    }

    public function testPaddingFillsToTheCellBudget(): void
    {
        self::assertSame("\u{26A0}\u{FE0F}  ", Width::padRight("\u{26A0}\u{FE0F}", 4));
        self::assertSame("  \u{26A0}\u{FE0F}", Width::padLeft("\u{26A0}\u{FE0F}", 4));
        self::assertSame(" \u{26A0}\u{FE0F} ", Width::padCenter("\u{26A0}\u{FE0F}", 4));
        self::assertSame("\u{26A0}\u{FE0F}", Width::padRight("\u{26A0}\u{FE0F}", 2), 'already at width: no fill');
    }

    public function testWrappingNeverSplitsTheBaseFromItsSelector(): void
    {
        $s = "ab\u{26A0}\u{FE0F}cd \u{2714}\u{FE0F}ok";
        foreach ([2, 3, 4, 5] as $max) {
            foreach (['wrap' => Width::wrap($s, $max), 'wrapAnsi' => Width::wrapAnsi($s, $max)] as $how => $wrapped) {
                foreach (explode("\n", $wrapped) as $line) {
                    self::assertLessThanOrEqual($max, Width::string($line), "$how at $max: line over budget");
                    self::assertStringStartsNotWith("\u{FE0F}", $line, "$how at $max: orphaned selector");
                }
            }
            foreach (Width::wrapWords($s, $max) as $line) {
                self::assertLessThanOrEqual($max, Width::string($line), "wrapWords at $max: line over budget");
                self::assertStringStartsNotWith("\u{FE0F}", $line, "wrapWords at $max: orphaned selector");
            }
        }
        self::assertSame("ab\n\u{26A0}\u{FE0F}c\nd", Width::wrap("ab\u{26A0}\u{FE0F}cd", 3));
    }

    public function testTakeAndDropPartitionAtClusterBoundaries(): void
    {
        $s = "ab\u{26A0}\u{FE0F}cd";
        for ($n = 0; $n <= 6; $n++) {
            $take = Width::takeAnsi($s, $n);
            $drop = Width::dropAnsi($s, $n);
            self::assertSame($s, $take . $drop, "takeAnsi/dropAnsi at $n must partition the input");
            self::assertStringStartsNotWith("\u{FE0F}", $drop, "dropAnsi at $n orphaned the selector");
        }
    }

    /**
     * The invariant behind every cutter: a result scored with string() never
     * exceeds the budget it was cut to, and never ends on a base whose
     * selector was left behind.
     */
    public function testCuttersStayInBudgetAtEveryBoundary(): void
    {
        $fixtures = [
            "\u{26A0}\u{FE0F}xy",
            "x\u{2764}\u{FE0F}y\u{2714}\u{FE0F}",
            "\u{2764}\u{FE0F}\u{200D}\u{1F525}ab",
            "\x1b[1m\u{2600}\u{FE0F}\x1b[0m\u{231A}\u{FE0E}z",
        ];
        foreach ($fixtures as $s) {
            for ($budget = 1; $budget <= 8; $budget++) {
                foreach (['truncate' => Width::truncate($s, $budget), 'truncateAnsi' => Width::truncateAnsi($s, $budget)] as $how => $cut) {
                    self::assertLessThanOrEqual($budget, Width::string($cut), sprintf('%s(%s, %d) over budget', $how, bin2hex($s), $budget));
                }
                $plain = Width::truncate($s, $budget);
                $rest = substr(\SugarCraft\Core\Util\Ansi::strip($s), strlen($plain));
                self::assertStringStartsNotWith("\u{FE0F}", $rest, sprintf('truncate(%s, %d) split a cluster', bin2hex($s), $budget));
                self::assertStringStartsNotWith("\u{FE0E}", $rest, sprintf('truncate(%s, %d) split a cluster', bin2hex($s), $budget));
            }
        }
    }

    /**
     * The shipped Extended_Pictographic table against ICU's own property
     * (UCHAR_EXTENDED_PICTOGRAPHIC = 64; PHP does not export the constant).
     * The property lives below U+20000, so the sweep stops there.
     */
    public function testExtendedPictographicTableMatchesIcu(): void
    {
        if (!class_exists(\IntlChar::class) || \IntlChar::hasBinaryProperty(0x1F600, 64) !== true) {
            self::markTestSkipped('ICU build without UCHAR_EXTENDED_PICTOGRAPHIC');
        }
        $probe = new \ReflectionMethod(Width::class, 'isExtendedPictographic');
        $mismatches = [];
        for ($cp = 0; $cp < 0x20000; $cp++) {
            if ($probe->invoke(null, $cp) !== \IntlChar::hasBinaryProperty($cp, 64)) {
                $mismatches[] = sprintf('U+%04X', $cp);
            }
        }
        self::assertSame([], $mismatches);
        self::assertFalse($probe->invoke(null, 0x20000));
        self::assertFalse($probe->invoke(null, 0x10FFFF));
    }
}
