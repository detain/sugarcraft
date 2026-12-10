<?php

declare(strict_types=1);

namespace SugarCraft\Git\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Async\ChildResult;
use SugarCraft\Git\Process;

/**
 * Pins for the ChildResult -> legacy six-key adapter the unified POSIX arm
 * (and, from this row on, every async lane) funnels through. The children
 * themselves are exercised in ProcessTest; this table proves the MAPPING for
 * states no short-lived real child can be relied on to produce on demand —
 * signal-killed, un-reapable, per-stream truncation splits — without racing
 * the scheduler to manufacture them.
 *
 * Coverage relocates, never vanishes: every branch of the legacy post-pump
 * result construction (the candy-git-006/-007/-040 lanes) has a row here.
 */
final class ProcessChildRunAdapterTest extends TestCase
{
    private const NOTICE = Process::CAPTURE_NOTICE;

    public function testCleanExitMapsEveryKeyUntouched(): void
    {
        $result = Process::fromChildResult(
            new ChildResult('out', 'err', 0, ChildResult::EXITED, 0, 0, false, null),
        );

        $this->assertSame(
            ['stdout' => 'out', 'stderr' => 'err', 'exit' => 0,
                'timedOut' => false, 'interrupted' => false, 'truncated' => false],
            $result,
        );
    }

    public function testNonZeroExitCodeIsCarriedWithoutAnyFlag(): void
    {
        $result = Process::fromChildResult(
            new ChildResult('', 'nope', 7, ChildResult::EXITED, 0, 0, false, null),
        );

        $this->assertSame(7, $result['exit']);
        $this->assertSame('nope', $result['stderr']);
        $this->assertFalse($result['timedOut']);
        $this->assertFalse($result['interrupted']);
    }

    public function testUnReapableExitCodeReportsMinusOne(): void
    {
        $result = Process::fromChildResult(
            new ChildResult('', '', null, ChildResult::EXITED, 0, 0, false, 9),
        );

        // Legacy rule: $reaped ?? $stopped ?? -1 — a child we could never
        // reap answered -1, and the adapter must not invent a zero.
        $this->assertSame(-1, $result['exit']);
    }

    public function testTimedOutStatusRaisesOnlyTheTimeoutMarker(): void
    {
        $result = Process::fromChildResult(
            new ChildResult('partial', '', null, ChildResult::TIMED_OUT, 0, 0, false, null),
        );

        $this->assertTrue($result['timedOut']);
        $this->assertFalse($result['interrupted']);
        $this->assertSame(-1, $result['exit']);
    }

    public function testPipeFailedStatusIsTheInterruptedLane(): void
    {
        // candy-git-006: the select-storm give-up must surface as
        // interrupted (never timedOut) — the deadline was not what fired.
        $result = Process::fromChildResult(
            new ChildResult('x', '', 0, ChildResult::PIPE_FAILED, 0, 0, false, null),
        );

        $this->assertTrue($result['interrupted']);
        $this->assertFalse($result['timedOut']);
    }

    public function testCancelledCarriesNeitherMarker(): void
    {
        $result = Process::fromChildResult(
            new ChildResult('', '', null, ChildResult::CANCELLED, 0, 0, false, null),
        );

        $this->assertFalse($result['timedOut']);
        $this->assertFalse($result['interrupted']);
    }

    public function testStdoutOnlyDropsAppendTheNoticeToStdoutAlone(): void
    {
        $result = Process::fromChildResult(
            new ChildResult('head', 'clean', 0, ChildResult::EXITED, 12, 0, false, null),
        );

        $this->assertSame('head' . "\n" . self::NOTICE, $result['stdout']);
        $this->assertSame('clean', $result['stderr']);
        $this->assertTrue($result['truncated']);
    }

    public function testStderrOnlyDropsAppendTheNoticeToStderrAlone(): void
    {
        // The total-equals-stderr case: attributing by total alone would
        // notice-stamp stdout too. The adapter splits on droppedStderrBytes.
        $result = Process::fromChildResult(
            new ChildResult('quiet', 'loud', 0, ChildResult::EXITED, 5, 5, false, null),
        );

        $this->assertSame('quiet', $result['stdout']);
        $this->assertSame('loud' . "\n" . self::NOTICE, $result['stderr']);
        $this->assertTrue($result['truncated']);
    }

    public function testBothStreamsDroppedGetExactlyOneNoticeEach(): void
    {
        $result = Process::fromChildResult(
            new ChildResult('a', 'b', 0, ChildResult::EXITED, 9, 4, false, null),
        );

        $this->assertSame(1, substr_count($result['stdout'], self::NOTICE));
        $this->assertSame(1, substr_count($result['stderr'], self::NOTICE));
        $this->assertStringEndsWith("\n" . self::NOTICE, $result['stdout']);
        $this->assertStringEndsWith("\n" . self::NOTICE, $result['stderr']);
    }

    public function testZeroDropsAppendNothingEvenBesideCapSizedBuffers(): void
    {
        $payload = str_repeat('x', 64);

        $result = Process::fromChildResult(
            new ChildResult($payload, '', 0, ChildResult::EXITED, 0, 0, false, null),
        );

        // candy-git-040: callers branch on the shape flags, so an
        // exactly-at-cap buffer must stay byte-clean and unflagged.
        $this->assertSame($payload, $result['stdout']);
        $this->assertFalse($result['truncated']);
    }
}
