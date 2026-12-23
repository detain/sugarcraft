<?php

/**
 * Pins for cluster-safe highlight painting (sugar-quickpick-006) and the
 * all-occurrence parity between the two filter modes (sugar-quickpick-008).
 *
 * 006: a filter landing on ONE member of a multi-codepoint grapheme cluster
 * (ZWJ family, regional-indicator flag, base + combining mark) must style
 * the WHOLE cluster as one uniform run — an escape byte inserted inside a
 * cluster shows the family/flag broken on cluster-rendering terminals.
 *
 * 008: the ranker path maps its carried indices onto EVERY occurrence of
 * the value, like the substring path — a formatter embedding the value
 * twice gets the same emphasis shape under either filter mode.
 */

declare(strict_types=1);

namespace SugarCraft\QuickPick\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Fuzzy\FuzzyMatcher;
use SugarCraft\Fuzzy\MatchResult;
use SugarCraft\QuickPick\FilteredItem;
use SugarCraft\QuickPick\QuickPick;

final class HighlightClustersTest extends TestCase
{
    private const FAMILY = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";
    private const FLAG   = "\u{1F1FA}\u{1F1F8}";
    private const STYLE  = "\x1b[33m";
    private const RESET  = "\x1b[0m";

    /** @return list<string> */
    private static function cps(string $t): array
    {
        return \mb_str_split($t, 1, 'UTF-8');
    }

    /** Type $text codepoint by codepoint, the way a keyboard driver would. */
    private static function typeAll(QuickPick $h, string $text): QuickPick
    {
        foreach (self::cps($text) as $cp) {
            $h = $h->type($cp);
        }
        return $h;
    }

    private static function background(int $cols = 40): string
    {
        return \implode("\n", \array_fill(0, 5, \str_repeat(' ', $cols)));
    }

    /** The one rendered row carrying $needle. */
    private static function rowWith(string $view, string $needle): string
    {
        foreach (\explode("\n", $view) as $line) {
            if (\str_contains($line, $needle)) {
                return $line;
            }
        }
        self::fail('no rendered row carries the expected content');
    }

    public function testZwjFamilyFilterPaintsOneStyledCluster(): void
    {
        // Typing the MIDDLE member (👩) of the family must highlight the
        // whole family: one open/reset pair, zero escape bytes inside.
        $h = self::typeAll(
            QuickPick::new([new FilteredItem(1, self::FAMILY)])
                ->withWindowWidth(40)
                ->withMatchStyle(self::STYLE)->show(),
            "\u{1F469}",
        );

        $row = self::rowWith($h->view(self::background()), self::FAMILY);

        self::assertStringContainsString(self::STYLE . self::FAMILY . self::RESET, $row);
        $at  = \strpos($row, self::FAMILY);
        $body = \substr($row, $at, \strlen(self::FAMILY));
        self::assertStringNotContainsString("\x1b", $body, 'no escape byte may land inside the family');
    }

    public function testFlagPairIsNeverSplitByTheHighlight(): void
    {
        // The filter lands on the FIRST regional indicator; the snap must
        // widen to the whole flag — the two RI codepoints never separate.
        $h = self::typeAll(
            QuickPick::new([new FilteredItem(1, self::FLAG . ' power')])
                ->withWindowWidth(40)
                ->withMatchStyle(self::STYLE)->show(),
            "\u{1F1FA}",
        );

        $row = self::rowWith($h->view(self::background()), self::FLAG);

        self::assertStringContainsString(self::STYLE . self::FLAG . self::RESET, $row);
        $at   = \strpos($row, self::FLAG);
        $body = \substr($row, $at, \strlen(self::FLAG));
        self::assertStringNotContainsString("\x1b", $body, 'no escape byte may land between the regional indicators');
    }

    public function testCombiningMarkRidesItsBase(): void
    {
        // 'café' spelled as base + U+0301; the filter is the MARK ALONE
        // (codepoint 4 of the value). The highlight must snap back onto the
        // 'e' it decorates — style opens before the base, resets after the
        // mark, and nothing escapes between them.
        $value = "caf\u{0065}\u{0301}";
        $h = self::typeAll(
            QuickPick::new([new FilteredItem(1, $value)])
                // The mark sits at codepoint 4 of 5 — past the anchor-bias
                // halfway line — so the bias is switched off to keep this
                // pin about the cluster snap, not about -032.
                ->withAnchorBias(false)
                ->withWindowWidth(40)
                ->withMatchStyle(self::STYLE)->show(),
            "\u{0301}",
        );

        $row = self::rowWith($h->view(self::background()), "\u{0065}\u{0301}");

        // Exact byte order: the plain prefix, the style open, the INTACT
        // cluster (base + mark contiguous), the reset — so no escape byte
        // sits between the 'e' and the mark that decorates it.
        self::assertStringContainsString(
            'caf' . self::STYLE . "\u{0065}\u{0301}" . self::RESET,
            $row,
        );
    }

    public function testRankerIndicesSnapToClustersToo(): void
    {
        // The 006 snap lives in AnsiWalk::paint, so the ranker path shares
        // it: an index carried for the family's middle codepoint styles the
        // whole cluster.
        $ranker = $this->createMock(FuzzyMatcher::class);
        $ranker->method('match')
            ->willReturn(new MatchResult("\u{1F469}", self::FAMILY, 10, [2]));
        $ranker->method('matchAll')
            ->willReturn([new MatchResult("\u{1F469}", self::FAMILY, 10, [2])]);

        $h = self::typeAll(
            QuickPick::new([new FilteredItem(1, self::FAMILY)])
                ->withWindowWidth(40)
                ->withMatchStyle(self::STYLE)
                ->withRanker($ranker)->show(),
            "\u{1F469}",
        );

        $row = self::rowWith($h->view(self::background()), self::FAMILY);

        self::assertStringContainsString(self::STYLE . self::FAMILY . self::RESET, $row);
        $at   = \strpos($row, self::FAMILY);
        $body = \substr($row, $at, \strlen(self::FAMILY));
        self::assertStringNotContainsString("\x1b", $body, 'ranker painting must not split the cluster either');
    }

    public function testRankerAndSubstringModesPaintTheSameShapeOnADoubleEmbeddingFormatter(): void
    {
        // 008 parity pin: a formatter embedding the value twice gets BOTH
        // copies emphasized under the default substring filter and under a
        // ranker — the two modes must agree byte for byte on the row.
        $formatter = static fn (string $v): string => "<$v><$v>";

        $plain = self::typeAll(
            QuickPick::new([new FilteredItem(1, 'ab')])
                ->withWindowWidth(40)
                ->withItemFormatter($formatter)
                ->withMatchStyle(self::STYLE)->show(),
            'a',
        );

        $ranker = $this->createMock(FuzzyMatcher::class);
        $ranker->method('match')
            ->willReturn(new MatchResult('a', 'ab', 10, [0]));
        $ranker->method('matchAll')
            ->willReturn([new MatchResult('a', 'ab', 10, [0])]);

        $ranked = self::typeAll(
            QuickPick::new([new FilteredItem(1, 'ab')])
                ->withWindowWidth(40)
                ->withItemFormatter($formatter)
                ->withMatchStyle(self::STYLE)
                ->withRanker($ranker)->show(),
            'a',
        );

        $rowPlain  = self::rowWith($plain->view(self::background()), '<');
        $rowRanked = self::rowWith($ranked->view(self::background()), '<');

        self::assertSame(
            $rowPlain,
            $rowRanked,
            'both filter modes must emphasize every occurrence identically',
        );
        self::assertSame(
            2,
            \substr_count($rowPlain, self::STYLE . 'a' . self::RESET),
            'both embedded copies of the value must carry the emphasis',
        );
    }
}
