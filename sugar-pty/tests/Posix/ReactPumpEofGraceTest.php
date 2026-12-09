<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests\Posix;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use SugarCraft\Pty\Posix\PosixPtySystem;
use SugarCraft\Pty\Posix\ReactPump;
use SugarCraft\Pty\PumpOptions;
use SugarCraft\Pty\Tests\Support\RequiresPtyCapability;

/**
 * ReactPump's side of the live-child drain fix (parity with
 * {@see PosixPumpLiveChildDrainTest}). The stdin-EOF grace measures the
 * child's silence: each chunk read from the master restarts it. A one-shot
 * timer armed at the EOF used to end the pump while the child was still
 * writing, and resolve -1 with its output cut short.
 *
 * Own StreamSelectLoop plus a safety timer, as in ReactPumpTest, so the
 * test can fail but never hang, and the shared loop is never touched.
 */
final class ReactPumpEofGraceTest extends TestCase
{
    use RequiresPtyCapability;

    public function testOutputAfterStdinEofRestartsTheGraceUntilTheChildExits(): void
    {
        $this->requirePtySyscalls();

        $loop = new StreamSelectLoop();
        $pair = (new PosixPtySystem())->open(80, 24);
        $stdin = \fopen('/dev/null', 'r');
        $sink = \fopen('php://memory', 'w+b');
        $this->assertIsResource($stdin);
        $this->assertIsResource($sink);
        $exit = null;
        $child = null;
        try {
            // Eight lines 0.1 s apart: 0.8 s of output, each gap well inside
            // the 0.25 s grace, the whole run far past it.
            $child = $pair->slave()->spawn([
                '/bin/bash', '-c', 'for i in 1 2 3 4 5 6 7 8; do echo "line-$i"; sleep 0.1; done',
            ]);
            $opts = (new PumpOptions())
                ->withStdinEofGraceSec(0.25)
                ->withSelectTimeoutUs(10_000)
                ->withFlushDeadlineSec(0.2);

            $safety = $loop->addTimer(10.0, static fn () => $loop->stop());
            (new ReactPump($loop))
                ->start($pair->master(), stdinStream: $stdin, stdoutStream: $sink, child: $child, opts: $opts)
                ->then(static function (int $code) use (&$exit, $loop, $safety): void {
                    $exit = $code;
                    $loop->cancelTimer($safety);
                });
            $loop->run();

            $this->assertSame(0, $exit, 'a child still writing must not be cut off at the grace');
            \rewind($sink);
            $output = (string) \stream_get_contents($sink);
            for ($i = 1; $i <= 8; $i++) {
                $this->assertStringContainsString("line-{$i}", $output);
            }
        } finally {
            if ($child !== null && !$child->exited()) {
                $child->kill(\defined('SIGKILL') ? \SIGKILL : 9);
                $child->wait();
            }
            \fclose($stdin);
            \fclose($sink);
            $pair->master()->close();
        }
    }

    public function testWithOutputNotRestartingTheGraceAChattyChildEndsAtTheGrace(): void
    {
        $this->requirePtySyscalls();

        // The sshDefault() policy: the grace runs from the EOF, so the same
        // child that the default drains to the end is handed back at the
        // grace, well before its last line.
        $loop = new StreamSelectLoop();
        $pair = (new PosixPtySystem())->open(80, 24);
        $stdin = \fopen('/dev/null', 'r');
        $sink = \fopen('php://memory', 'w+b');
        $this->assertIsResource($stdin);
        $this->assertIsResource($sink);
        $exit = null;
        $child = null;
        try {
            $child = $pair->slave()->spawn([
                '/bin/bash', '-c', 'for i in 1 2 3 4 5 6 7 8; do echo "line-$i"; sleep 0.1; done',
            ]);
            $opts = (new PumpOptions())
                ->withOutputRestartsEofGrace(false)
                ->withStdinEofGraceSec(0.25)
                ->withSelectTimeoutUs(10_000)
                ->withFlushDeadlineSec(0.05);

            $safety = $loop->addTimer(10.0, static fn () => $loop->stop());
            (new ReactPump($loop))
                ->start($pair->master(), stdinStream: $stdin, stdoutStream: $sink, child: $child, opts: $opts)
                ->then(static function (int $code) use (&$exit, $loop, $safety): void {
                    $exit = $code;
                    $loop->cancelTimer($safety);
                });
            $loop->run();

            $this->assertSame(-1, $exit, 'the live child is handed back at the grace');
            \rewind($sink);
            $this->assertStringNotContainsString('line-8', (string) \stream_get_contents($sink));
        } finally {
            if ($child !== null && !$child->exited()) {
                $child->kill(\defined('SIGKILL') ? \SIGKILL : 9);
                $child->wait();
            }
            \fclose($stdin);
            \fclose($sink);
            $pair->master()->close();
        }
    }

    public function testASilentChildStillEndsTheRunAtTheGrace(): void
    {
        $this->requirePtySyscalls();

        $loop = new StreamSelectLoop();
        $pair = (new PosixPtySystem())->open(80, 24);
        $stdin = \fopen('/dev/null', 'r');
        $this->assertIsResource($stdin);
        $exit = null;
        $child = null;
        try {
            $child = $pair->slave()->spawn(['/bin/bash', '-c', 'exec sleep 30']);
            $opts = (new PumpOptions())
                ->withStdinEofGraceSec(0.2)
                ->withSelectTimeoutUs(10_000);

            $start = \microtime(true);
            $safety = $loop->addTimer(10.0, static fn () => $loop->stop());
            (new ReactPump($loop))
                ->start($pair->master(), stdinStream: $stdin, child: $child, opts: $opts)
                ->then(static function (int $code) use (&$exit, $loop, $safety): void {
                    $exit = $code;
                    $loop->cancelTimer($safety);
                });
            $loop->run();

            $this->assertSame(-1, $exit, 'the live child is handed back to the caller');
            $this->assertLessThan(5.0, \microtime(true) - $start);
        } finally {
            if ($child !== null && !$child->exited()) {
                $child->kill(\defined('SIGKILL') ? \SIGKILL : 9);
                $child->wait();
            }
            \fclose($stdin);
            $pair->master()->close();
        }
    }
}
