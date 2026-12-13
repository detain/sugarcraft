<?php

declare(strict_types=1);

namespace SugarCraft\Readline\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Input\Driver\StreamInputDriver;
use SugarCraft\Readline\Readline;
use SugarCraft\Readline\TextPrompt;

/**
 * P2-11L rank 53: the idle wait parks in stream_select() instead of a
 * usleep() poll ladder. These pins prove the two halves of that law:
 * bytes that are already queued (or land later on a live pipe) are picked
 * up with ZERO sleeps — the readable path never waits — while a quiet
 * stream costs exactly the ladder rung as a select timeout, recorded in
 * the internal observation seam. Tests that drive the pump over a stream
 * they do not own (memory handles, scripted drivers) keep the sleeper
 * seam, so {@see ReadlinePollLoopTest} pins the ladder from the seam side;
 * this file pins it from the kernel side.
 */
final class ReadlineIdleSelectTest extends TestCase
{
    /**
     * @return array{0: resource, 1: resource}
     */
    private static function socketPair(): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair, 'stream_socket_pair must work on this host');
        return $pair;
    }

    /** @return list<int> the ladder rungs recorded as select timeouts */
    private static function selectWaits(Readline $readline): array
    {
        $waits = new \ReflectionProperty(Readline::class, 'idleSelectWaits');
        /** @var list<int> $recorded */
        $recorded = $waits->getValue($readline);
        return $recorded;
    }

    /** A non-TTY paint sink so repaint keeps bare LFs and the socket stays clean. */
    private static function sink()
    {
        $sink = fopen('php://memory', 'w+b');
        self::assertIsResource($sink);
        return $sink;
    }

    /**
     * @param callable(int): void $sleeper
     */
    private static function forbidSleeper(): callable
    {
        return static function (int $microseconds): never {
            self::fail('the owned/select path must not call usleep idle sleeps: rung ' . $microseconds);
        };
    }

    public function testBytesAlreadyQueuedCostZeroWaits(): void
    {
        [$read, $write] = self::socketPair();
        fwrite($write, "done\r");
        fclose($write);

        $driver = new StreamInputDriver($read);
        $readline = new Readline($driver, self::forbidSleeper(), $read);
        $result = $readline->run(new TextPrompt('> '), self::sink());

        self::assertTrue($result->submitted);
        self::assertSame('done', $result->value);
        self::assertSame([], self::selectWaits($readline), 'a readable pump must never park in a select timeout');
        unset($read);
    }

    public function testClosedQuietPipeEndsViaSelectWithoutSleeping(): void
    {
        [$read, $write] = self::socketPair();
        fclose($write);

        $driver = new StreamInputDriver($read);
        $readline = new Readline($driver, self::forbidSleeper(), $read);
        $started = microtime(true);
        $result = $readline->run(new TextPrompt('> '), self::sink());
        $elapsed = microtime(true) - $started;

        self::assertFalse($result->submitted);
        self::assertSame([], self::selectWaits($readline), 'select reports a closed writer as readable; the feof path, not a timeout, must end the loop');
        self::assertLessThan(5.0, $elapsed, 'an ended stream must close the pump, not spin');
        unset($read);
    }

    public function testLateBytesWakeThroughSelectTimeoutsAlongTheLadder(): void
    {
        [$read, $write] = self::socketPair();

        // Emit the payload in two parts: the early 'w' lets the loop drain
        // one event with zero waits, the quiet window then accrues select
        // rungs, and the late 'o'+Enter completes the submit. The quoted
        // printf format is deliberate: dash strips an UNQUOTED backslash at
        // word-expansion time, so 'printf o\r' would deliver a literal 'r'
        // and never a carriage return.
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', '/dev/null', 'w'],
            3 => $write,
        ];
        $child = proc_open(
            ['sh', '-c', 'printf w >&3; sleep 0.12; printf "o\\r" >&3'],
            $descriptors,
            $pipes,
        );
        self::assertIsResource($child, 'the sh harness must spawn');
        fclose($write); // child holds the only remaining writer

        $driver = new StreamInputDriver($read);
        $readline = new Readline($driver, self::forbidSleeper(), $read);
        $result = $readline->run(new TextPrompt('> '), self::sink());

        try {
            self::assertTrue($result->submitted, 'the late payload must be delivered, not stuck behind a sleep: ' . var_export($result->value, true));
            self::assertSame('wo', $result->value);

            $waits = self::selectWaits($readline);
            self::assertNotEmpty($waits, 'the quiet window between the two writes must accrue select-timeout rungs — a busy-wait loop records none');
            self::assertSame(1000, $waits[0], 'the first empty read parks at the ladder floor');
            foreach ($waits as $rung) {
                self::assertGreaterThanOrEqual(1000, $rung);
                self::assertLessThanOrEqual(Readline::IDLE_POLL_MAX_MICROSECONDS, $rung, 'no idle wait may exceed the 20ms ceiling');
            }
        } finally {
            $status = proc_get_status($child);
            if ($status['running']) {
                proc_terminate($child);
            }
            proc_close($child);
            unset($read);
        }
    }

    public function testIdleRungRecordMatchesTheLadderSequence(): void
    {
        [$read, $write] = self::socketPair();

        // Keep the writer open so the pump cannot end early; a short-lived
        // quiet window parks several rungs, then the payload + Enter submit.
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', '/dev/null', 'w'],
            3 => $write,
        ];
        $child = proc_open(
            ['sh', '-c', 'sleep 0.05; printf "x\\r" >&3'],
            $descriptors,
            $pipes,
        );
        self::assertIsResource($child);
        fclose($write);

        $driver = new StreamInputDriver($read);
        $readline = new Readline($driver, self::forbidSleeper(), $read);
        $result = $readline->run(new TextPrompt('> '), self::sink());

        try {
            self::assertTrue($result->submitted);
            self::assertSame('x', $result->value);

            $waits = self::selectWaits($readline);
            self::assertNotEmpty($waits, 'the 50ms quiet window must park at least one rung');
            $expected = 1000;
            foreach ($waits as $index => $rung) {
                $expected = min(1000 << $index, Readline::IDLE_POLL_MAX_MICROSECONDS);
                self::assertSame($expected, $rung, 'rung ' . $index . ' must follow the doubling ladder');
            }
        } finally {
            $status = proc_get_status($child);
            if ($status['running']) {
                proc_terminate($child);
            }
            proc_close($child);
            unset($read);
        }
    }

    /**
     * audit-1213 G2-F3: the observation seam is a bounded ring, not a
     * lifetime append log. Each sleepIdlePoll() call records one rung, so
     * driving it well past IDLE_WAIT_RING_SIZE on a quiet socket pair
     * proves the cap holds — and that the kept entries are the MOST RECENT
     * rungs in order (a ring), not a first-N truncation. The rung values
     * are synthetic distinct markers (the seam records whatever microseconds
     * it is handed); the wait itself is a 1µs select timeout, so all parks
     * cost milliseconds of wall-clock, never the ladder they emulate. The
     * forbidden sleeper makes any fall-off the select path fail loudly.
     */
    public function testTheIdleWaitRingKeepsOnlyTheMostRecentRungs(): void
    {
        [$read, $write] = self::socketPair();

        $driver = new StreamInputDriver($read);
        $readline = new Readline($driver, self::forbidSleeper(), $read);

        $park = new \ReflectionMethod(Readline::class, 'sleepIdlePoll');

        $parks = 2 * Readline::IDLE_WAIT_RING_SIZE;
        for ($marker = 1; $marker <= $parks; $marker++) {
            $park->invoke($readline, $marker);
        }

        $waits = self::selectWaits($readline);
        self::assertCount(
            Readline::IDLE_WAIT_RING_SIZE,
            $waits,
            'the observation seam must stay bounded at the ring size',
        );
        self::assertSame(
            range($parks - Readline::IDLE_WAIT_RING_SIZE + 1, $parks),
            $waits,
            'the ring must keep the most recent rungs in order, not the first N',
        );

        unset($read, $write);
    }
}
