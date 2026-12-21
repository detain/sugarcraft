<?php

declare(strict_types=1);

namespace SugarCraft\Async\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use SugarCraft\Async\Await;
use SugarCraft\Async\AsyncOps;
use SugarCraft\Async\ForkChannel;
use SugarCraft\Async\TimeoutException;
use React\Promise\Deferred;

final class ForkChannelTest extends TestCase
{
    public function testFramesArriveWholeAndInOrderInBothDirections(): void
    {
        [$a, $b] = ForkChannel::pair();
        $loop = new StreamSelectLoop();
        $received = [];
        $done = new Deferred();
        $b->onFrame(static function (string $frame) use (&$received, $done): void {
            $received[] = $frame;
            if (count($received) === 3) {
                $done->resolve(true);
            }
        }, $loop);
        $a->send('first');
        $a->send('');
        $a->send(str_repeat('x', 60000));

        Await::until($done->promise(), 2.0, $loop);

        self::assertSame(['first', '', str_repeat('x', 60000)], $received);
        $a->close();
        $b->close();
    }

    public function testAFrameReplyTravelsTheOtherWay(): void
    {
        [$a, $b] = ForkChannel::pair();
        $loop = new StreamSelectLoop();
        $reply = new Deferred();
        $a->onFrame(static fn (string $frame) => $reply->resolve($frame), $loop);
        $b->send('pong');

        self::assertSame('pong', Await::until($reply->promise(), 2.0, $loop));
        $a->close();
        $b->close();
    }

    public function testSendRefusesAFrameOverTheCap(): void
    {
        [$a, $b] = ForkChannel::pair();

        $this->expectException(\InvalidArgumentException::class);
        try {
            $a->send(str_repeat('x', ForkChannel::MAX_FRAME_BYTES + 1));
        } finally {
            $a->close();
            $b->close();
        }
    }

    public function testClosingTheChannelRunsOnCloseOnceAndRefusesFurtherSends(): void
    {
        [$a, $b] = ForkChannel::pair();
        $closed = 0;
        $a->onClose(static function () use (&$closed): void {
            $closed++;
        });

        $a->close();
        $a->close();

        self::assertFalse($a->isOpen());
        self::assertSame(1, $closed);
        $this->expectException(\RuntimeException::class);
        try {
            $a->send('late');
        } finally {
            $b->close();
        }
    }

    public function testThePeerHangingUpClosesTheChannelOnTheLoop(): void
    {
        [$a, $b] = ForkChannel::pair();
        $loop = new StreamSelectLoop();
        $gone = new Deferred();
        $a->onFrame(static fn () => null, $loop);
        $a->onClose(static fn () => $gone->resolve(true));

        $b->close();

        self::assertTrue(Await::until($gone->promise(), 2.0, $loop));
        self::assertFalse($a->isOpen());
    }

    public function testASecondFrameHandlerIsRefused(): void
    {
        [$a, $b] = ForkChannel::pair();
        $loop = new StreamSelectLoop();
        $a->onFrame(static fn () => null, $loop);

        try {
            $this->expectException(\LogicException::class);
            $a->onFrame(static fn () => null, $loop);
        } finally {
            $a->close();
            $b->close();
        }
    }

    /**
     * Regression: once onFrame() makes the stream nonblocking, a frame larger
     * than the kernel buffer used to abort the send on the first 0-byte write
     * (temporary backpressure) and report the peer as closed. The reader runs
     * in a forked child so the parent's send really does have to wait for it.
     */
    public function testALargeFrameSurvivesBackpressureOnANonblockingEnd(): void
    {
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('needs ext-pcntl to run the reader in another process');
        }
        $size = 4 * 1024 * 1024;
        [$parent, $child] = ForkChannel::pair();
        $pid = \pcntl_fork();
        if ($pid === 0) {
            $parent->close();
            // Let the parent fill the kernel buffer before the first read.
            usleep(300000);
            $loop = new StreamSelectLoop();
            $received = null;
            $child->onFrame(static function (string $frame) use (&$received, $loop): void {
                $received = $frame;
                $loop->stop();
            }, $loop);
            $loop->run();
            exit($received !== null && strlen($received) === $size ? 0 : 1);
        }
        $child->close();
        $loop = new StreamSelectLoop();
        $parent->onFrame(static fn (string $frame) => null, $loop);

        try {
            $parent->send(str_repeat('x', $size));
        } finally {
            $parent->close();
        }
        \pcntl_waitpid($pid, $status);

        self::assertTrue(\pcntl_wifexited($status) && \pcntl_wexitstatus($status) === 0, 'the reader must receive the whole frame');
    }

    /**
     * Regression: a read holding many small frames must split them all in
     * order. The framing walks one offset and trims the buffer once, so the
     * frames at a read boundary are the ones that would break if the offset
     * bookkeeping drifted.
     *
     * The writer runs in a forked child. Every send() is its own kernel write,
     * and each write costs several hundred bytes of socket-buffer overhead, so
     * 5000 of them overflow a default-sized (about 208 KiB) send buffer. Sent
     * from this process, the blocking send() would wait on a reader that cannot
     * run until the socket timeout, then fail as "peer closed while sending".
     * Only hosts with a large wmem_default ever passed it that way.
     */
    public function testManySmallFramesInOneReadAllArriveInOrder(): void
    {
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('needs ext-pcntl to run the writer in another process');
        }
        $count = 5000;
        $expected = [];
        for ($i = 0; $i < $count; $i++) {
            $expected[] = sprintf('%010d', $i);
        }
        [$a, $b] = ForkChannel::pair();
        $pid = \pcntl_fork();
        if ($pid === 0) {
            $b->close();
            $ok = true;
            try {
                foreach ($expected as $frame) {
                    $a->send($frame);
                }
            } catch (\Throwable) {
                $ok = false;
            }
            $a->close();
            exit($ok ? 0 : 1);
        }
        $a->close();
        $loop = new StreamSelectLoop();
        $received = [];
        $done = new Deferred();
        $b->onFrame(static function (string $frame) use (&$received, $done, $count): void {
            $received[] = $frame;
            if (count($received) === $count) {
                $done->resolve(true);
            }
        }, $loop);

        try {
            Await::until($done->promise(), 5.0, $loop);
        } finally {
            // Closing first means a writer still blocked on a stalled read gets
            // a broken pipe and exits, so the wait below cannot hang.
            $b->close();
            \pcntl_waitpid($pid, $status);
        }

        self::assertSame($expected, $received);
        self::assertTrue(\pcntl_wifexited($status) && \pcntl_wexitstatus($status) === 0, 'the writer must send every frame');
    }

    /**
     * Hook guard, frame side: a handler that throws is logged through the
     * library's hook-failure seam and tears the channel down. The exception
     * must not escape the loop tick, the stream must not stay registered, and
     * onClose must still run — the containment ForkedTask wraps its collect
     * handler in, applied to the raw pair() surface.
     */
    public function testAThrowingFrameHandlerIsLoggedAndClosesTheChannel(): void
    {
        [$a, $b] = ForkChannel::pair();
        $loop = new StreamSelectLoop();
        $notices = [];
        $closed = 0;
        AsyncOps::setLogSink(static function (string $line) use (&$notices): void {
            $notices[] = $line;
        });
        try {
            $done = new Deferred();
            $a->onClose(static function () use (&$closed, $done): void {
                $closed++;
                $done->resolve(true);
            });
            $a->onFrame(static function (): void {
                throw new \RuntimeException('handler blew up');
            }, $loop);
            $b->send('boom');

            // An escaping throw leaves Await::with the exception instead of a
            // settled promise; surviving this line is half the assertion.
            self::assertTrue(Await::until($done->promise(), 2.0, $loop));
            self::assertFalse($a->isOpen());
            self::assertSame(1, $closed);
            self::assertSame(['sugar-async: fork channel frame handler failed: handler blew up'], $notices);

            // The stream left the loop with the channel: driving it again
            // dispatches nothing and logs nothing further.
            $loop->addTimer(0.1, static function () use ($loop): void {
                $loop->stop();
            });
            $loop->run();
            self::assertCount(1, $notices);
        } finally {
            AsyncOps::setLogSink(null);
            $a->close();
            $b->close();
        }
    }

    /**
     * Hook guard, close side: a cleanup handler that throws is logged, not
     * propagated — neither to the caller of close() nor out of the loop tick
     * behind a peer hang-up. The channel is already down by then; the notice
     * is the survivor's only signal, and it must not arrive twice.
     */
    public function testAThrowingCloseHandlerIsLoggedAndNeverEscapes(): void
    {
        [$a, $b] = ForkChannel::pair();
        $loop = new StreamSelectLoop();
        $notices = [];
        AsyncOps::setLogSink(static function (string $line) use (&$notices): void {
            $notices[] = $line;
        });
        try {
            $a->onFrame(static fn (string $frame) => null, $loop);
            $a->onClose(static function (): void {
                throw new \RuntimeException('closer blew up');
            });

            $b->close();
            $loop->addTimer(0.2, static function () use ($loop): void {
                $loop->stop();
            });
            // The hang-up reaches readable() on the loop; an escaping throw
            // would leave run() with an exception instead of a stopped loop.
            $loop->run();

            self::assertFalse($a->isOpen());
            self::assertSame(['sugar-async: fork channel close handler failed: closer blew up'], $notices);

            // close() is idempotent and the handler was consumed: a repeat
            // must not re-run it nor re-log it.
            $a->close();
            self::assertCount(1, $notices);
        } finally {
            AsyncOps::setLogSink(null);
            $a->close();
        }
    }

    /**
     * Wedged-peer pin: a reader-less peer fills the kernel buffer, and the
     * old unbounded retry walked fwrite→0→select forever once the buffer was
     * full. With a bound, send() must end inside it with the named exception
     * and a closed channel.
     *
     * The payload is the largest legal frame, and the test runs only if this
     * host's buffer cannot absorb it: a fresh pair is measured by one oversized
     * write (the socketpair the channel uses is the same domain and type), so
     * the wedge never depends on a guessed wmem_max. Hosts whose buffer clears
     * a maximum-size frame cannot wedge any legal send and are skipped rather
     * than flaked.
     */
    public function testSendToAWedgedPeerThrowsTheNamedExceptionWithinItsBound(): void
    {
        $probe = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($probe);
        \stream_set_blocking($probe[0], false);
        $accepted = @\fwrite($probe[0], \str_repeat('x', ForkChannel::MAX_FRAME_BYTES + 1024 * 1024));
        \fclose($probe[0]);
        \fclose($probe[1]);
        // Bytes of a maximum frame that cannot fit. Under 64 KiB the wedge is
        // inside the noise of chunking and scheduling; skip those hosts.
        $margin = $accepted === false ? 0 : ForkChannel::MAX_FRAME_BYTES + 4 - $accepted;
        if ($margin < 65536) {
            self::markTestSkipped('this host absorbs a maximum-size frame in its socket buffer; no legal send can wedge');
        }

        [$a, $b] = ForkChannel::pair();
        $loop = new StreamSelectLoop();
        // Registering a reader is what makes the writer's end nonblocking in
        // production; the bounded send must also work without one, but this
        // mirrors the parent that both reads and writes.
        $a->onFrame(static fn (string $frame) => null, $loop);
        $closed = 0;
        $a->onClose(static function () use (&$closed): void {
            $closed++;
        });

        $bound = 2.0;
        $start = \hrtime(true);
        try {
            $a->send(\str_repeat('y', ForkChannel::MAX_FRAME_BYTES), $bound);
            self::fail('a wedged peer must end the bounded send with TimeoutException');
        } catch (TimeoutException $error) {
            $elapsed = (\hrtime(true) - $start) / 1000000000;
            self::assertSame($bound, $error->seconds());
            // Generous per the no-flake law: the bound is 2 s and the loop
            // overshoots it by at most one select slice — 30 s only says the
            // bound ENDED the walk, not that the machine is fast.
            self::assertLessThan(30.0, $elapsed, 'the bound must end the send, not merely decorate it');
        }
        self::assertFalse($a->isOpen(), 'the timed-out channel must be closed');
        self::assertSame(1, $closed, 'the timeout close must run the cleanup hook exactly once');
        $b->close();
    }

    /**
     * The bound is a ceiling, not a tripwire: a peer that drains gets its
     * frame and the channel stays open. The writer end here has no reader
     * registered, so this also pins that the bounded send's temporary
     * nonblocking flip is restored — the channel still behaves as a blocking
     * writer afterwards.
     */
    public function testABoundedSendCompletesWhileThePeerDrains(): void
    {
        [$a, $b] = ForkChannel::pair();
        $loop = new StreamSelectLoop();
        $got = new Deferred();
        $b->onFrame(static function (string $frame) use ($got): void {
            $got->resolve($frame);
        }, $loop);

        $a->send('within budget', 5.0);

        self::assertSame('within budget', Await::until($got->promise(), 2.0, $loop));
        self::assertTrue($a->isOpen());
        $a->close();
        $b->close();
    }

    public function testTheSendBoundRefusesNonPositiveAndInfiniteValues(): void
    {
        [$a, $b] = ForkChannel::pair();
        try {
            foreach ([0.0, -1.0, \NAN, \INF] as $bad) {
                try {
                    $a->send('x', $bad);
                    self::fail('send must refuse a bound of ' . var_export($bad, true));
                } catch (\InvalidArgumentException) {
                    // the refusal under test
                }
            }
            self::assertTrue($a->isOpen(), 'a refused bound must not disturb the channel');
        } finally {
            $a->close();
            $b->close();
        }
    }
}
