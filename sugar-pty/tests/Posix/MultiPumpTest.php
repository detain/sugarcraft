<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests\Posix;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Recorder;
use SugarCraft\Pty\Contract\Child;
use SugarCraft\Pty\Posix\MultiPump;
use SugarCraft\Pty\Posix\PosixPtySystem;
use SugarCraft\Pty\PumpOptions;

/**
 * P6.3 — MultiPump multiplexer. Spawns N children, each into its own
 * PTY pair + stdout sink, runs the multiplexer until all complete,
 * asserts each sink received the bytes its child wrote and nothing
 * the other children wrote.
 */
final class MultiPumpTest extends TestCase
{
    use \SugarCraft\Pty\Tests\Support\RequiresPtyCapability;

    private function requirePtySyscalls(): void
    {
        $this->requireBasePtyCapability();
        if (!\is_executable('/bin/bash')) {
            $this->markTestSkipped('/bin/bash is not executable on this host.');
        }
    }

    public function testEmptyMultiPumpRunsImmediately(): void
    {
        $pump = new MultiPump();
        $this->assertTrue($pump->allDone());
        $this->assertSame([], $pump->run());
        $this->assertSame(0, $pump->size());
    }

    public function testAddRejectsNonResourceSink(): void
    {
        $this->requirePtySyscalls();

        $system = new PosixPtySystem();
        $pair = $system->open();
        try {
            $pump = new MultiPump();
            $this->expectException(\InvalidArgumentException::class);
            $pump->add($pair->master(), 'not-a-resource');
        } finally {
            $pair->master()->close();
        }
    }

    public function testRemoveIsIdempotent(): void
    {
        $this->requirePtySyscalls();

        $system = new PosixPtySystem();
        $pair = $system->open();
        $sink = \fopen('php://temp', 'r+');
        try {
            $pump = new MultiPump();
            $id = $pump->add($pair->master(), $sink);

            $this->assertTrue($pump->has($id));
            $this->assertTrue($pump->remove($id));
            $this->assertFalse($pump->has($id));
            $this->assertFalse($pump->remove($id));
        } finally {
            if (\is_resource($sink)) {
                \fclose($sink);
            }
            $pair->master()->close();
        }
    }

    public function testFourChildrenStreamsAreIndependent(): void
    {
        $this->requirePtySyscalls();

        $pairs = [];
        $sinks = [];
        $children = [];
        $pump = new MultiPump();
        $ids = [];

        try {
            for ($i = 0; $i < 4; $i++) {
                $system = new PosixPtySystem();
                $pair = $system->open(80, 24);
                $child = $pair->slave()->spawn(
                    ['/bin/bash', '-c', "printf 'session-{$i}-line\\n'"],
                );
                $sink = \fopen('php://temp', 'r+');
                $this->assertIsResource($sink);

                $pairs[$i] = $pair;
                $children[$i] = $child;
                $sinks[$i] = $sink;
                $ids[$i] = $pump->add($pair->master(), $sink, $child);
            }

            $this->assertSame(4, $pump->size());
            $exits = $pump->run();
            $this->assertCount(4, $exits);

            for ($i = 0; $i < 4; $i++) {
                $this->assertSame(0, $children[$i]->wait(), "child {$i} exit");

                \rewind($sinks[$i]);
                $out = \stream_get_contents($sinks[$i]);
                $this->assertIsString($out);

                // Each sink must contain its own marker AND ONLY its own
                // marker — proves the multiplexer routed bytes correctly.
                $this->assertStringContainsString(
                    "session-{$i}-line",
                    $out,
                    "session {$i} sink must carry its own line",
                );
                for ($j = 0; $j < 4; $j++) {
                    if ($j === $i) {
                        continue;
                    }
                    $this->assertStringNotContainsString(
                        "session-{$j}-line",
                        $out,
                        "session {$i} sink must not contain session {$j}'s line",
                    );
                }
            }
        } finally {
            foreach ($sinks as $sink) {
                if (\is_resource($sink)) {
                    \fclose($sink);
                }
            }
            foreach ($pairs as $pair) {
                $pair->master()->close();
            }
        }
    }

    public function testStalledChildDoesNotBlockOthers(): void
    {
        $this->requirePtySyscalls();

        // Two sessions:
        //   fast: prints immediately, exits ~0 s.
        //   slow: sleeps 1.5 s before exiting, but never writes.
        //
        // The pump must keep the fast session's output flowing and
        // return as soon as the slow session also reaches exited().
        // The previous-generation polled pump would have wasted CPU
        // spinning on the slow master; the multiplexer must just sit
        // in stream_select between events.
        $sys = new PosixPtySystem();
        $fastPair = $sys->open();
        $slowPair = $sys->open();
        $fastSink = \fopen('php://temp', 'r+');
        $slowSink = \fopen('php://temp', 'r+');

        try {
            $fastChild = $fastPair->slave()->spawn(
                ['/bin/bash', '-c', "printf 'fast-done\\n'"],
            );
            $slowChild = $slowPair->slave()->spawn(
                ['/bin/bash', '-c', 'sleep 1.0'],
            );

            $pump = new MultiPump();
            $pump->add($fastPair->master(), $fastSink, $fastChild);
            $pump->add($slowPair->master(), $slowSink, $slowChild);

            $start = \microtime(true);
            $exits = $pump->run();
            $elapsed = \microtime(true) - $start;

            // The slow child anchors the wall-clock; the fast child's
            // output must arrive WAY before then.
            $this->assertGreaterThan(0.5, $elapsed, 'multiplexer must wait for slow child');
            $this->assertLessThan(5.0, $elapsed, 'multiplexer must not hang past sleep + buffer');

            $this->assertCount(2, $exits);
            $this->assertSame(0, $fastChild->wait());
            $this->assertSame(0, $slowChild->wait());

            \rewind($fastSink);
            $fastOut = \stream_get_contents($fastSink);
            $this->assertStringContainsString('fast-done', $fastOut);
        } finally {
            if (\is_resource($fastSink)) {
                \fclose($fastSink);
            }
            if (\is_resource($slowSink)) {
                \fclose($slowSink);
            }
            $fastPair->master()->close();
            $slowPair->master()->close();
        }
    }

    public function testTickReturnsZeroWhenSessionsIdle(): void
    {
        $this->requirePtySyscalls();

        // No-output child that sleeps briefly. Tick should return 0
        // (nothing ready) before the child exits.
        $sys = new PosixPtySystem();
        $pair = $sys->open();
        $sink = \fopen('php://temp', 'r+');

        try {
            $child = $pair->slave()->spawn(['/bin/bash', '-c', 'sleep 0.3']);
            $pump = new MultiPump();
            $pump->add($pair->master(), $sink, $child);

            // First tick happens with a tiny timeout; child can't have
            // written anything yet because it's sleeping.
            $drained = $pump->tick();
            $this->assertSame(0, $drained, 'no bytes to drain from a sleeping child');

            // Drive to completion.
            $pump->run();
            $this->assertSame(0, $child->wait());
        } finally {
            if (\is_resource($sink)) {
                \fclose($sink);
            }
            $pair->master()->close();
        }
    }

    /**
     * sugar-pty-003: tick() borrows the caller's stdout sink in non-blocking
     * mode for the write window and hands the mode back — a blocking sink
     * whose reader stalls must not park the whole multiplexer inside one
     * fwrite(). The recorder hook fires immediately BEFORE the sink write, so
     * it is where the borrowed (non-blocking) mode is observable; the mode
     * after the tick is where the restore is observable. Neuter either half of
     * the capture-and-restore and exactly this pin reddens — deterministically,
     * without ever hanging (the small write to a drained socketpair never
     * blocks, so the failure is an assertion, not the HangWatchdog).
     */
    public function testTickBorrowsAndRestoresTheSinkBlockingMode(): void
    {
        $this->requirePtySyscalls();

        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        [$sink, $drain] = $pair;
        // The caller owns the sink in BLOCKING mode; the multiplexer must not
        // leave it blocking during a write, nor leave it flipped after one.
        $this->assertTrue(\stream_set_blocking($sink, true));

        $recorder = new class($sink) implements Recorder {
            public ?bool $observed = null;

            public function __construct(private mixed $sink) {}

            public function recordResize(int $cols, int $rows): void
            {
            }

            public function recordInputBytes(string $bytes): void
            {
            }

            public function recordOutput(string $bytes): void
            {
                // Mid-write window: the sink must be borrowed non-blocking.
                $this->observed = (bool) (\stream_get_meta_data($this->sink)['blocked'] ?? true);
            }

            public function recordQuit(): void
            {
            }

            public function close(): void
            {
            }
        };

        $sys = new PosixPtySystem();
        $pty = $sys->open(80, 24);
        $child = null;
        try {
            $child = $pty->slave()->spawn(['/bin/bash', '-c', "printf 'mode-probe\\n'"]);
            $pump = new MultiPump();
            $pump->add($pty->master(), $sink, $child, (new PumpOptions())->withRecorder($recorder));

            $deadline = \microtime(true) + 3.0;
            while ($recorder->observed === null && \microtime(true) < $deadline && !$pump->allDone()) {
                $pump->tick();
            }

            $this->assertNotNull($recorder->observed, 'the recorder must fire on a master read');
            $this->assertFalse(
                $recorder->observed,
                'tick() must borrow the sink in non-blocking mode for the write window',
            );
            $this->assertTrue(
                (bool) (\stream_get_meta_data($sink)['blocked'] ?? true),
                'tick() must hand the caller blocking mode back on the way out',
            );
        } finally {
            if ($child !== null && !$child->exited()) {
                $child->kill(Child::SIGKILL);
                $child->wait();
            }
            $pty->master()->close();
            if (\is_resource($sink)) {
                \fclose($sink);
            }
            if (\is_resource($drain)) {
                \fclose($drain);
            }
        }
    }
}
