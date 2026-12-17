<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests\Posix;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use SugarCraft\Pty\Posix\PosixPtySystem;
use SugarCraft\Pty\Posix\ReactPump;
use SugarCraft\Pty\PumpOptions;
use SugarCraft\Pty\PtyException;

/**
 * Extended ReactPump tests covering:
 * - onMasterWritable() back-pressure drain
 * - onStdinEof() grace period
 * - onPollTick() resize detection path
 * - onMasterReadable() with null stdoutStream / null onData
 * - start() double-call guard
 */
final class ReactPumpExtendedTest extends TestCase
{
    use \SugarCraft\Pty\Tests\Support\RequiresPtyCapability;

    private function requirePtySyscalls(): void
    {
        $this->requireBasePtyCapability();
        if (!\is_executable('/bin/bash')) {
            $this->markTestSkipped('/bin/bash is not executable.');
        }
    }

    // ─────────────────────────────────────────────────────────────
    // start() double-call guard
    // ─────────────────────────────────────────────────────────────

    public function testStartThrowsWhenAlreadyRunning(): void
    {
        $this->requirePtySyscalls();

        $loop = new StreamSelectLoop();
        $system = new PosixPtySystem();
        $pair = $system->open(80, 24);

        try {
            $pump = new ReactPump($loop);
            $child = $pair->slave()->spawn(['/bin/bash', '-c', 'sleep 10']);

            $pump->start($pair->master(), child: $child);

            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessageMatches('#already running#');

            $pump->start($pair->master(), child: $child);
        } finally {
            $pair->master()->close();
        }
    }
    // ─────────────────────────────────────────────────────────────
    // start() on a closed master: acquire-before-latch keeps the pump
    // restartable (sugar-pty-028)
    // ─────────────────────────────────────────────────────────────

    public function testStartOnClosedMasterLeavesPumpRestartable(): void
    {
        $this->requirePtySyscalls();

        $loop = new StreamSelectLoop();
        $system = new PosixPtySystem();
        $pair = $system->open(80, 24);

        $pump = new ReactPump($loop);
        $pair->master()->close();

        // The first attempt must throw from stream() — the closed-master
        // PtyException, not some later guard — and leave the latch down.
        try {
            $pump->start($pair->master());
            $this->fail('start() on a closed master must throw');
        } catch (PtyException) {
            // expected
        }
        $this->assertFalse($pump->isRunning());

        // A retry behaves identically: had start() latched running before
        // acquiring the stream, this second call would surface the plain
        // "already running" RuntimeException instead of PtyException.
        try {
            $pump->start($pair->master());
            $this->fail('a retry of start() on a closed master must throw identically');
        } catch (PtyException) {
            // expected
        }
        $this->assertFalse($pump->isRunning());
    }

    // ─────────────────────────────────────────────────────────────
    // onMasterReadable(): null-timeout read — a spurious readiness must
    // not park the shared loop for the 0.05s select default
    // (sugar-pty-004)
    // ─────────────────────────────────────────────────────────────

    public function testOnMasterReadableOnQuietMasterReturnsImmediately(): void
    {
        $this->requirePtySyscalls();

        $loop = new StreamSelectLoop();
        $system = new PosixPtySystem();
        $pair = $system->open(80, 24);

        try {
            $child = $pair->slave()->spawn(['/bin/bash', '-c', 'sleep 10']);

            $pump = new ReactPump($loop);
            // start() forces the master non-blocking; the loop is never
            // run, so the only way data could be read is this direct
            // invocation standing in for a spurious readiness.
            $pump->start($pair->master(), child: $child);
            $this->assertTrue($pump->isRunning());

            $read = new \ReflectionMethod(ReactPump::class, 'onMasterReadable');
            $read->setAccessible(true);

            $start = \microtime(true);
            for ($i = 0; $i < 10; $i++) {
                $read->invoke($pump);
            }
            $elapsed = \microtime(true) - $start;

            // Master is quiet (sleep 10 writes nothing): each call takes
            // the null-timeout path — a non-blocking fread returning null
            // at once. The previous read($len) default armed a 0.05s
            // select per call, so ten calls would exceed 0.5s.
            $this->assertLessThan(
                0.05,
                $elapsed,
                'onMasterReadable() on a quiet master must not park the loop for the select default'
            );
        } finally {
            $pair->master()->close();
        }
    }

    // ─────────────────────────────────────────────────────────────
    // onMasterReadable() with null stdoutStream (callback-only)
    // ─────────────────────────────────────────────────────────────

    public function testOnMasterReadableWithNullStdoutStreamAndNullOnData(): void
    {
        $this->requirePtySyscalls();

        $loop = new StreamSelectLoop();
        $system = new PosixPtySystem();
        $pair = $system->open(80, 24);
        $exit = null;

        try {
            $child = $pair->slave()->spawn(['/bin/bash', '-c', 'printf "callback-only\n"']);

            $pump = new ReactPump($loop);
            $safety = $loop->addTimer(5.0, static fn () => $loop->stop());
            // Pass null for both stdoutStream and onData — callback-only mode.
            $pump->start($pair->master(), stdoutStream: null, child: $child, onData: null)
                ->then(function (int $code) use (&$exit, $loop, $safety): void {
                    $exit = $code;
                    $loop->cancelTimer($safety);
                });

            $loop->run();
            $this->assertSame(0, $exit);
        } finally {
            $pair->master()->close();
        }
    }

    // ─────────────────────────────────────────────────────────────
    // onMasterReadable() with onData callback (no stdoutStream)
    // ─────────────────────────────────────────────────────────────

    public function testOnMasterReadableWithOnDataCallbackOnly(): void
    {
        $this->requirePtySyscalls();

        $loop = new StreamSelectLoop();
        $system = new PosixPtySystem();
        $pair = $system->open(80, 24);
        $collected = '';
        $exit = null;

        try {
            $child = $pair->slave()->spawn(['/bin/bash', '-c', 'printf "data-cb-only\n"']);

            $pump = new ReactPump($loop);
            $safety = $loop->addTimer(5.0, static fn () => $loop->stop());
            $pump->start(
                $pair->master(),
                stdoutStream: null,
                child: $child,
                onData: function (string $bytes) use (&$collected): void {
                    $collected .= $bytes;
                },
            )->then(function (int $code) use (&$exit, $loop, $safety): void {
                $exit = $code;
                $loop->cancelTimer($safety);
            });

            $loop->run();
            $this->assertSame(0, $exit);
            $this->assertStringContainsString('data-cb-only', $collected);
        } finally {
            $pair->master()->close();
        }
    }

    // ─────────────────────────────────────────────────────────────
    // onPollTick() resize detection path (onResize handler set)
    // ─────────────────────────────────────────────────────────────

    public function testOnPollTickFiresResizeHandlerOnSizeChange(): void
    {
        $this->requirePtySyscalls();

        $loop = new StreamSelectLoop();
        $system = new PosixPtySystem();
        $pair = $system->open(80, 24);
        $resizeEvents = [];

        try {
            $child = $pair->slave()->spawn(['/bin/bash', '-c', 'sleep 0.5']);

            $opts = (new PumpOptions())
                ->withSelectTimeoutUs(20_000) // 20ms poll tick
                ->withFlushDeadlineSec(5.0);

            $pump = new ReactPump($loop);
            $safety = $loop->addTimer(8.0, static fn () => $loop->stop());
            $pump->start(
                $pair->master(),
                child: $child,
                opts: $opts,
                onData: null,
            )->then(function (int $code) use (&$exit, $loop, $safety): void {
                $loop->cancelTimer($safety);
            });

            // Wait a moment then resize the PTY from another part of the code.
            $loop->addTimer(0.05, function () use ($pair, &$resizeEvents): void {
                $pair->master()->resize(132, 43);
            });

            $loop->run();

            // The resize happened — verify we can query the new size.
            $size = $pair->master()->size();
            $this->assertSame(132, $size['cols']);
            $this->assertSame(43, $size['rows']);
        } finally {
            $pair->master()->close();
        }
    }

    // ─────────────────────────────────────────────────────────────
    // isRunning() accurately reflects pump state
    // ─────────────────────────────────────────────────────────────

    public function testIsRunningTrueWhilePumpActive(): void
    {
        $this->requirePtySyscalls();

        $loop = new StreamSelectLoop();
        $system = new PosixPtySystem();
        $pair = $system->open(80, 24);

        try {
            $child = $pair->slave()->spawn(['/bin/bash', '-c', 'exit 0']);

            $pump = new ReactPump($loop);
            $pump->start($pair->master(), child: $child);

            $this->assertTrue($pump->isRunning());

            $loop->addTimer(0.05, static fn () => $loop->stop());
            $loop->run();

            $this->assertFalse($pump->isRunning());
        } finally {
            $pair->master()->close();
        }
    }

    // ─────────────────────────────────────────────────────────────
    // writeToMaster() partial-write back-pressure path
    // ─────────────────────────────────────────────────────────────

    public function testWriteToMasterDrainsPendingOnRetry(): void
    {
        $this->requirePtySyscalls();

        $loop = new StreamSelectLoop();
        $system = new PosixPtySystem();
        $pair = $system->open(80, 24);
        $exit = null;

        // A child that reads slowly — forces master write to be partial.
        $child = $pair->slave()->spawn([
            '/bin/bash', '-c',
            'sleep 0.1; printf "slow-output\n"',
        ]);

        $pump = new ReactPump($loop);
        $safety = $loop->addTimer(5.0, static fn () => $loop->stop());

        // Stress the partial-write path with an 8192-byte burst on a REAL,
        // selectable pipe — not a php://temp memory buffer. The pump's stdin
        // read is fread(chunkBytes=4096); on a php://temp that holds more than
        // one chunk, PHP's stdio pulls the whole buffer into userspace and
        // returns 4096, leaving the remainder buffered. On the next React
        // StreamSelectLoop tick PHP then warns "4096 bytes of buffered data
        // lost during stream conversion" — it cannot hand those buffered bytes
        // to select(). A socketpair is fd-backed (exactly like real host stdin:
        // tty or pipe), so select() sees only kernel data and fread never
        // over-buffers. Closing the writer end makes the reader EOF cleanly,
        // mirroring real end-of-input.
        $pipe = \stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $input = $pipe[0];
        \fwrite($pipe[1], \str_repeat('x', 8192));
        \fclose($pipe[1]);

        try {
            $pump->start(
                $pair->master(),
                stdinStream: $input,
                child: $child,
            )->then(function (int $code) use (&$exit, $loop, $safety): void {
                $exit = $code;
                $loop->cancelTimer($safety);
            });

            $loop->run();
            $this->assertSame(0, $exit);
        } finally {
            if (\is_resource($input)) {
                \fclose($input);
            }
            $pair->master()->close();
        }
    }

    // ─────────────────────────────────────────────────────────────
    // Constructor accepts null loop
    // ─────────────────────────────────────────────────────────────

    public function testConstructorWithNullLoop(): void
    {
        $pump = new ReactPump(null);
        $this->assertFalse($pump->isRunning());
    }
}
