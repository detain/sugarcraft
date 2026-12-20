<?php

declare(strict_types=1);

namespace SugarCraft\Async\Tests\JsonLines;

use PHPUnit\Framework\TestCase;
use SugarCraft\Async\JsonLines\Reader;

final class ReaderTest extends TestCase
{
    public function testSplitsCompleteLinesAndRetainsThePartial(): void
    {
        $r = new Reader();
        self::assertSame(['a', 'b'], $r->feed("a\nb\nc"));
        self::assertSame('c', $r->partial());
        self::assertSame(1, $r->pendingBytes());
        self::assertSame(['cd', ''], $r->feed("d\n\n"));
        self::assertSame('', $r->partial());
    }

    public function testALineSplitAcrossManyChunksAssemblesOnce(): void
    {
        $r = new Reader();
        self::assertSame([], $r->feed('{"a"'));
        self::assertSame([], $r->feed(':1'));
        self::assertSame(['{"a":1}'], $r->feed("}\n"));
    }

    public function testCarriageReturnIsLeftToTheCaller(): void
    {
        self::assertSame(["x\r"], (new Reader())->feed("x\r\n"));
    }

    public function testOverCapUnterminatedLineIsDroppedAndCounted(): void
    {
        $r = new Reader(4);
        self::assertSame([], $r->feed('abcde'));
        self::assertSame('', $r->partial());
        self::assertSame(1, $r->takeOversized());
        self::assertSame(0, $r->takeOversized());
    }

    public function testSkipSpansChunksUpToTheNewlineThenResumes(): void
    {
        $r = new Reader(4);
        $r->feed('abcde');
        self::assertSame([], $r->feed('more'));
        self::assertSame(['ok'], $r->feed("tail\nok\n"));
        self::assertSame(1, $r->takeOversized());
    }

    public function testOverCapCompleteLineIsDroppedButNeighboursSurvive(): void
    {
        $r = new Reader(3);
        self::assertSame(['ab', 'cd'], $r->feed("ab\nwxyz\ncd\n"));
        self::assertSame(1, $r->takeOversized());
    }

    public function testLineExactlyAtTheCapPasses(): void
    {
        $r = new Reader(3);
        self::assertSame(['abc'], $r->feed("abc\n"));
        self::assertSame(0, $r->takeOversized());
    }

    public function testRetainedPartialPlusNewChunkCountsAgainstTheCap(): void
    {
        $r = new Reader(4);
        $r->feed('abc');
        self::assertSame(["next"], $r->feed("de\nnext\n"));
        self::assertSame(1, $r->takeOversized());
    }

    public function testRetainedTailExactlyAtTheCapIsKeptNotDropped(): void
    {
        $r = new Reader(4);
        self::assertSame([], $r->feed('abcd'));
        self::assertSame('abcd', $r->partial());
        self::assertSame(4, $r->pendingBytes());
        self::assertSame(0, $r->takeOversized());
        self::assertSame([], $r->feed("ef\n"));
        self::assertSame(1, $r->takeOversized());
    }

    public function testResetClearsEverything(): void
    {
        $r = new Reader(4);
        $r->feed('abcde');
        $r->reset();
        self::assertSame(0, $r->takeOversized());
        self::assertSame(['z'], $r->feed("z\n"));
    }

    public function testNoArgConstructionCapsAtTheDefault(): void
    {
        $r = new Reader();
        self::assertSame([], $r->feed(str_repeat('a', Reader::DEFAULT_MAX_LINE_BYTES)));
        self::assertSame(0, $r->takeOversized()); // exactly at the cap is still kept
        self::assertSame([], $r->feed('b')); // one byte over: dropped, skip armed
        self::assertSame(1, $r->takeOversized());
        self::assertSame('', $r->partial());
        self::assertSame(['ok'], $r->feed("tail\nok\n"));
        self::assertSame(0, $r->takeOversized()); // the skip ends at the newline, not re-counted
    }

    public function testExplicitNullOptsIntoUnboundedRetention(): void
    {
        $r = new Reader(null);
        $over = str_repeat('a', Reader::DEFAULT_MAX_LINE_BYTES + 1);
        self::assertSame([], $r->feed($over));
        self::assertSame(0, $r->takeOversized());
        self::assertSame(Reader::DEFAULT_MAX_LINE_BYTES + 1, $r->pendingBytes());
    }

    public function testCapMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Reader(0);
    }
}
