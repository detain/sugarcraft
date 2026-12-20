<?php

declare(strict_types=1);

namespace SugarCraft\Async\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Async\SseReader;

final class SseReaderTest extends TestCase
{
    public function testBlankLineDispatchesThePendingEvent(): void
    {
        $reader = new SseReader();

        self::assertSame([['event' => '', 'data' => 'hello']], $reader->feed("data: hello\n\ndata: x\n"));
        self::assertSame('', $reader->partial());
        self::assertSame([['event' => '', 'data' => 'x']], $reader->feed("\n"));
    }

    public function testEventFieldSetsTheTypeAndClearsAtDispatch(): void
    {
        $reader = new SseReader();

        self::assertSame(
            [['event' => 'a', 'data' => '1'], ['event' => '', 'data' => '2']],
            $reader->feed("event: a\ndata: 1\n\ndata: 2\n\n"),
        );
    }

    public function testDataLinesJoinWithNewlinesAndStripOneLeadingSpace(): void
    {
        $reader = new SseReader();

        self::assertSame([['event' => '', 'data' => "x\n y"]], $reader->feed("data: x\ndata:  y\n\n"));
    }

    public function testFieldWithoutColonCarriesAnEmptyValue(): void
    {
        $reader = new SseReader();

        self::assertSame([['event' => '', 'data' => '']], $reader->feed("data\n\n"));
    }

    public function testCommentLinesAreKeepalivesNotFields(): void
    {
        $reader = new SseReader();

        self::assertSame([], $reader->feed(": keep\n"));
        self::assertSame([['event' => '', 'data' => 'x']], $reader->feed("data: x\n\n"));
    }

    public function testCommentBetweenDataLinesKeepsTheEventAlive(): void
    {
        $reader = new SseReader();

        self::assertSame([['event' => '', 'data' => "a\nb"]], $reader->feed("data: a\n: keep\ndata: b\n\n"));
    }

    public function testUnknownFieldsAreIgnored(): void
    {
        $reader = new SseReader();

        self::assertSame([['event' => '', 'data' => 'x']], $reader->feed("id: 7\nretry: 5\ndata: x\n\n"));
    }

    public function testCarriageReturnLineFeedsInsideOneChunkTerminateDirectly(): void
    {
        $reader = new SseReader();

        self::assertSame([['event' => '', 'data' => 'x']], $reader->feed("data: x\r\n\r\n"));
        self::assertSame('', $reader->partial());
    }

    public function testLoneCarriageReturnIsHeldAcrossFeedsAndResolvedAtEnd(): void
    {
        $reader = new SseReader();

        self::assertSame([], $reader->feed("data: x\r"));
        self::assertSame("data: x\r", $reader->partial());
        self::assertSame(8, $reader->pendingBytes());

        self::assertSame([], $reader->feed("data: y\r"));
        $events = $reader->end();

        self::assertSame([['event' => '', 'data' => "x\ny"]], $events);
        self::assertTrue($reader->atEnd());
        self::assertSame([], $reader->end());
    }

    public function testHeldCarriageReturnPlusLeadingFeedCountsAsOneTerminator(): void
    {
        $reader = new SseReader();

        self::assertSame([], $reader->feed("data: x\r"));
        self::assertSame([], $reader->feed("\n"));
        self::assertSame([['event' => '', 'data' => "x\ny"]], $reader->feed("data: y\n\n"));
    }

    public function testUnterminatedTailIsConsumedAtEnd(): void
    {
        $reader = new SseReader();

        self::assertSame([], $reader->feed('data: tail'));
        self::assertSame([['event' => '', 'data' => 'tail']], $reader->end());
    }

    public function testEndWithoutDataYieldsNoEvent(): void
    {
        $reader = new SseReader();

        self::assertSame([], $reader->feed('id: 9'));
        self::assertSame([], $reader->end());
    }

    public function testFeedAfterEndIsRefused(): void
    {
        $reader = new SseReader();
        $reader->end();

        $this->expectException(\LogicException::class);
        $reader->feed("data: x\n\n");
    }

    public function testResetClearsTheBufferButKeepsPendingStateHonest(): void
    {
        $reader = new SseReader();

        $reader->feed("data: x\n");
        $reader->reset();
        self::assertSame('', $reader->partial());
        self::assertSame([['event' => '', 'data' => 'y']], $reader->feed("data: y\n\n"));
    }

    public function testResetAfterEndMakesTheReaderUsableAgain(): void
    {
        $reader = new SseReader();
        $reader->end();
        $reader->reset();

        self::assertFalse($reader->atEnd());
        self::assertSame([['event' => '', 'data' => 'z']], $reader->feed("data: z\n\n"));
    }

    public function testOverCapCompleteLineIsDroppedAndNeighboursSurvive(): void
    {
        $reader = new SseReader(9);

        self::assertSame(
            [['event' => '', 'data' => "ok\nend"]],
            $reader->feed("data: ok\nwaytoolonglineX\ndata: end\n\n"),
        );
        self::assertSame(1, $reader->takeOversized());
    }

    public function testOverCapRetainedTailIsDroppedAndSkipSpansChunks(): void
    {
        $reader = new SseReader(9);

        self::assertSame([], $reader->feed('abcdefghij'));
        self::assertSame([], $reader->feed('more'));
        self::assertSame([['event' => '', 'data' => 'x']], $reader->feed("tail\ndata: x\n\n"));
        self::assertSame(1, $reader->takeOversized());
    }

    public function testHeldCarriageReturnInsideSkippingDoesNotForgeABlankLine(): void
    {
        $reader = new SseReader(9);

        self::assertSame([], $reader->feed("0123456789\r"));
        self::assertSame(1, $reader->takeOversized());
        self::assertSame([['event' => '', 'data' => 'x']], $reader->feed("\ndata: x\n\n"));
        self::assertSame(0, $reader->takeOversized());
    }

    public function testNoArgConstructionCapsAtTheDefault(): void
    {
        $reader = new SseReader();

        self::assertSame([], $reader->feed(str_repeat('a', SseReader::DEFAULT_MAX_LINE_BYTES)));
        self::assertSame(0, $reader->takeOversized()); // exactly at the cap is still kept
        self::assertSame([], $reader->feed('b')); // one byte over: dropped, skip armed
        self::assertSame(1, $reader->takeOversized());
        self::assertSame(0, $reader->pendingBytes());

        self::assertSame([['event' => '', 'data' => 'x']], $reader->feed("tail\ndata: x\n\n"));
        self::assertSame(0, $reader->takeOversized()); // the skip ends at the terminator, not re-counted
    }

    public function testExplicitNullOptsIntoUnboundedRetention(): void
    {
        $reader = new SseReader(null);

        $over = str_repeat('a', SseReader::DEFAULT_MAX_LINE_BYTES + 1);
        self::assertSame([], $reader->feed($over));
        self::assertSame(0, $reader->takeOversized());
        self::assertSame(SseReader::DEFAULT_MAX_LINE_BYTES + 1, $reader->pendingBytes());
    }

    public function testMultiChunkByteAssemblyDispatchesOnce(): void
    {
        $reader = new SseReader();

        self::assertSame([], $reader->feed('dat'));
        self::assertSame([], $reader->feed('a: he'));
        self::assertSame([], $reader->feed('llo'));
        self::assertSame([], $reader->feed("\n"));
        self::assertSame([['event' => '', 'data' => 'hello']], $reader->feed("\n"));
    }
}
