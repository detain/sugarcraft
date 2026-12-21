<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Tests\Util;

use PHPUnit\Framework\TestCase;
use SugarCraft\Forms\Util\Clusters;

/**
 * The shared cluster walker (sugar-forms-003). Every offset here is a
 * CODEPOINT offset, so the pins read as the buffer does: a ZWJ family is five
 * codepoints wide and one cluster deep, `e` + U+0301 is two and one, and plain
 * ASCII must be the identity — 0..n boundaries, one codepoint per cluster —
 * which is what lets both widgets quantize unconditionally.
 */
final class ClustersTest extends TestCase
{
    private const FAM    = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}"; // 5 cp, 1 cluster, 2 cells
    private const EACUTE = "e\u{0301}";                                    // 2 cp, 1 cluster, 1 cell

    public function testRunsReportsOneEntryPerClusterWithCellCost(): void
    {
        $runs = Clusters::runs('a' . self::FAM . 'b');

        $this->assertCount(3, $runs);
        $this->assertSame('a', $runs[0]['text']);
        $this->assertSame(1, $runs[0]['cells']);
        $this->assertSame(0, $runs[0]['cpStart']);
        $this->assertSame(1, $runs[0]['cpEnd']);

        $this->assertSame(self::FAM, $runs[1]['text']);
        $this->assertSame(2, $runs[1]['cells']);
        $this->assertSame(1, $runs[1]['cpStart']);
        $this->assertSame(6, $runs[1]['cpEnd']);

        $this->assertSame(6, $runs[2]['cpStart']);
        $this->assertSame(7, $runs[2]['cpEnd']);
    }

    public function testRunsScoresACombiningClusterAsOneCell(): void
    {
        $runs = Clusters::runs(self::EACUTE);

        $this->assertCount(1, $runs);
        $this->assertSame(self::EACUTE, $runs[0]['text']);
        $this->assertSame(1, $runs[0]['cells']);
        $this->assertSame(2, $runs[0]['cpEnd']);
    }

    public function testRunsOnInvalidUtf8AdvancesOneByteAndNeverStalls(): void
    {
        // A stray 0xFF is not a cluster; the walk must still consume it and
        // reach the end (an advance keyed on ICU's answer would loop forever).
        $runs = Clusters::runs("a\xffb");

        $this->assertSame(['a', "\xff", 'b'], array_column($runs, 'text'));
    }

    public function testBoundariesAreAsciiIdentity(): void
    {
        $this->assertSame([0, 1, 2, 3, 4, 5], Clusters::boundaries('hello'));
        $this->assertSame([0], Clusters::boundaries(''));
    }

    public function testBoundariesSkipInsideGlyphs(): void
    {
        $this->assertSame([0, 5], Clusters::boundaries(self::FAM));
        $this->assertSame([0, 2, 3], Clusters::boundaries(self::EACUTE . 'x'));
    }

    public function testPrevStartIsTheClusterEdgeToLeft(): void
    {
        $this->assertSame(0, Clusters::prevStart(self::FAM, 5));
        $this->assertSame(0, Clusters::prevStart(self::FAM, 3));
        $this->assertSame(0, Clusters::prevStart(self::FAM, 1));
        $this->assertSame(0, Clusters::prevStart(self::FAM, 0));
        $this->assertSame(2, Clusters::prevStart(self::EACUTE . 'x', 3));
        $this->assertSame(1, Clusters::prevStart('hello', 2));
    }

    public function testNextStartIsTheClusterEdgeToTheRight(): void
    {
        $this->assertSame(5, Clusters::nextStart(self::FAM, 0));
        $this->assertSame(5, Clusters::nextStart(self::FAM, 4));
        $this->assertSame(5, Clusters::nextStart(self::FAM, 5));
        $this->assertSame(2, Clusters::nextStart(self::EACUTE . 'x', 1));
        $this->assertSame(2, Clusters::nextStart('hello', 1));
    }

    public function testSnapDownIsIdentityAtAnEdgeAndFallsToTheClusterStart(): void
    {
        $this->assertSame(0, Clusters::snapDown(self::FAM, 0));
        $this->assertSame(0, Clusters::snapDown(self::FAM, 1));
        $this->assertSame(0, Clusters::snapDown(self::FAM, 3));
        $this->assertSame(5, Clusters::snapDown(self::FAM, 5));
        $this->assertSame(3, Clusters::snapDown('hello', 3));
    }

    public function testSnapUpIsIdentityAtAnEdgeAndRisesToTheClusterEnd(): void
    {
        $this->assertSame(0, Clusters::snapUp(self::FAM, 0));
        $this->assertSame(5, Clusters::snapUp(self::FAM, 4));
        $this->assertSame(5, Clusters::snapUp(self::FAM, 5));
        $this->assertSame(2, Clusters::snapUp(self::EACUTE . 'x', 1));
        $this->assertSame(3, Clusters::snapUp(self::EACUTE . 'x', 3));
        $this->assertSame(1, Clusters::snapUp('hello', 1));
    }

    public function testSnapUpPastTheEndClampsToTheLength(): void
    {
        $this->assertSame(5, Clusters::snapUp(self::FAM, 9));
        $this->assertSame(0, Clusters::snapUp('', 0));
    }

    public function testBackwardSpanIsTheWholeClusterLeftOfTheOffset(): void
    {
        $this->assertSame([0, 5], Clusters::backwardSpan(self::FAM, 3));
        $this->assertSame([0, 2], Clusters::backwardSpan(self::EACUTE, 2));
        $this->assertSame([2, 3], Clusters::backwardSpan(self::EACUTE . 'x', 3));
        $this->assertSame([1, 2], Clusters::backwardSpan('hello', 2));
    }

    public function testForwardSpanIsTheClusterUnderTheOffset(): void
    {
        $this->assertSame([0, 5], Clusters::forwardSpan(self::FAM, 0));
        $this->assertSame([0, 5], Clusters::forwardSpan(self::FAM, 2));
        $this->assertNull(Clusters::forwardSpan(self::FAM, 5));
        $this->assertSame([0, 2], Clusters::forwardSpan(self::EACUTE . 'x', 1));
        $this->assertSame([2, 3], Clusters::forwardSpan(self::EACUTE . 'x', 2));
        $this->assertSame([1, 2], Clusters::forwardSpan('hello', 1));
    }

    public function testLengthCountsCodepointsNotClusters(): void
    {
        $this->assertSame(5, Clusters::length(self::FAM));
        $this->assertSame(2, Clusters::length(self::EACUTE));
        $this->assertSame(0, Clusters::length(''));
    }
}
