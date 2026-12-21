<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests\Posix;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use React\Promise\PromiseInterface;
use SugarCraft\Pty\Contract\Child;
use SugarCraft\Pty\Posix\MultiPump;
use SugarCraft\Pty\Posix\PosixPtySystem;
use SugarCraft\Pty\Posix\ReactPump;
use SugarCraft\Pty\PumpOptions;

/**
 * Plan item 8.4 — MultiPump::runAsync(). Verifies the event-loop
 * variant resolves with the same session-id → exit-code map as run()
 * once every child has exited, that each sink only carries its own
 * child's bytes, and that an empty multiplexer resolves immediately.
 *
 * The sugar-pty-027 pins below additionally prove that runAsync() owns its
 * pump list (survives a GC cycle) and that cancelling the returned promise
 * stops every child pump through the explicit canceller — not through
 * react/promise's internal all() cancellation queue.
 *
 * Loop runs are hard-bounded by safety timers so CI cannot hang.
 *
 * Each test builds its own StreamSelectLoop and nothing here touches the
 * global Loop::get(). The point is loop isolation (see ReactPumpTest's
 * class doc); the safety caps' stale-clock immunity comes with it, since
 * StreamSelectLoop refreshes its clock at ARM time. The suite bootstrap's
 * pin covers the tests that do use the shared loop — it is not what
 * protects these. See {@see \SugarCraft\Testing\LoopPin}.
 */
final class MultiPumpRunAsyncTest extends TestCase
{
    use \SugarCraft\Pty\Tests\Support\RequiresPtyCapability;

    /** @var list<Child> */
    private array $children = [];

    protected function tearDown(): void
    {
        foreach ($this->children as $child) {
            try {
                if (!$child->exited()) {
                    $child->kill(Child::SIGKILL);
                }
                $child->wait();
            } catch (\Throwable) {
            }
        }
        $this->children = [];
        parent::tearDown();
    }

    private function requirePtySyscalls(): void
    {
        $this->requireBasePtyCapability();
        if (!\is_executable('/bin/bash')) {
            $this->markTestSkipped('/bin/bash is not executable on this host.');
        }
    }

    public function testStructuralSurface(): void
    {
        $this->assertTrue(\method_exists(MultiPump::class, 'runAsync'));
        $ret = (new \ReflectionMethod(MultiPump::class, 'runAsync'))->getReturnType();
        $this->assertSame(PromiseInterface::class, (string) $ret);
    }

    public function testEmptyMultiPumpResolvesImmediately(): void
    {
        $pump = new MultiPump();
        $exits = null;
        $pump->runAsync()->then(function (array $map) use (&$exits): void {
            $exits = $map;
        });
        $this->assertSame([], $exits, 'empty multiplexer must resolve synchronously with []');
    }

    public function testTwoChildrenResolveAfterBothExit(): void
    {
        $this->requirePtySyscalls();

        $loop = new StreamSelectLoop();
        $sys = new PosixPtySystem();
        $pairs = [];
        $sinks = [];
        $children = [];
        $pump = new MultiPump();
        $ids = [];
        $exits = null;

        try {
            // Tight cadence + short flush keeps the two-child round trip
            // well under the safety cap.
            $opts = (new PumpOptions())
                ->withSelectTimeoutUs(10_000)
                ->withFlushDeadlineSec(0.2);

            foreach ([0, 1] as $i) {
                $pair = $sys->open(80, 24);
                $child = $pair->slave()->spawn(
                    ['/bin/bash', '-c', "printf 'async-session-{$i}\\n'; exit {$i}"],
                );
                $sink = \fopen('php://temp', 'r+');
                $this->assertIsResource($sink);

                $pairs[$i] = $pair;
                $children[$i] = $child;
                $sinks[$i] = $sink;
                $ids[$i] = $pump->add($pair->master(), $sink, $child, $opts);
            }

            $safety = $loop->addTimer(8.0, static fn () => $loop->stop());
            $pump->runAsync($loop)->then(function (array $map) use (&$exits, $loop, $safety): void {
                $exits = $map;
                $loop->cancelTimer($safety);
            });

            $start = \microtime(true);
            $loop->run();
            $elapsed = \microtime(true) - $start;

            $this->assertIsArray($exits, 'runAsync promise must resolve once both children exit');
            $this->assertSame([$ids[0] => 0, $ids[1] => 1], $exits);
            $this->assertTrue($pump->allDone());
            $this->assertLessThan(
                7.0,
                $elapsed,
                'loop must exit when both session pumps deregister — leaks pin it to the safety cap',
            );

            foreach ([0, 1] as $i) {
                \rewind($sinks[$i]);
                $out = (string) \stream_get_contents($sinks[$i]);
                $this->assertStringContainsString("async-session-{$i}", $out, "sink {$i} carries its own line");
                $other = 1 - $i;
                $this->assertStringNotContainsString(
                    "async-session-{$other}",
                    $out,
                    "sink {$i} must not carry session {$other}'s line",
                );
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

    /**
     * sugar-pty-027 retention pin: the pumps runAsync() starts are owned by
     * the MultiPump, so a full GC cycle mid-run cannot collect them — their
     * liveness does not ride on react/promise's internal all() queue. A
     * neutered retention (no instance list) reddens this at the reflection.
     */
    public function testAsyncPumpsSurviveAGarbageCollectionCycle(): void
    {
        $this->requirePtySyscalls();

        $loop = new StreamSelectLoop();
        $sys = new PosixPtySystem();
        $pairs = [];
        $sinks = [];
        $pump = new MultiPump();

        try {
            $opts = (new PumpOptions())
                ->withSelectTimeoutUs(10_000)
                ->withFlushDeadlineSec(0.2);

            foreach ([0, 1] as $i) {
                $pair = $sys->open(80, 24);
                $child = $pair->slave()->spawn(['/bin/bash', '-c', "printf 'retained-{$i}\\n'; exit 0"]);
                $sink = \fopen('php://temp', 'r+');
                $this->assertIsResource($sink);
                $pairs[$i] = $pair;
                $sinks[$i] = $sink;
                $this->children[] = $child;
                $pump->add($pair->master(), $sink, $child, $opts);
            }

            $safety = $loop->addTimer(8.0, static fn () => $loop->stop());
            $exits = null;
            $pump->runAsync($loop)->then(function (array $map) use (&$exits, $loop, $safety): void {
                $exits = $map;
                $loop->cancelTimer($safety);
            });

            $retained = $this->asyncPumpsOf($pump);
            $this->assertCount(2, $retained, 'runAsync must retain one pump per live session');
            foreach ($retained as $rp) {
                $this->assertTrue($rp->isRunning(), 'a retained pump must still be running');
            }

            // The pumps are reachable only through the MultiPump's own list
            // and the returned promise; collect the rest and confirm the
            // owned list still holds both.
            \gc_collect_cycles();
            $this->assertCount(2, $this->asyncPumpsOf($pump), 'GC must not collect the owned pumps');

            $start = \microtime(true);
            $loop->run();
            $elapsed = \microtime(true) - $start;

            $this->assertIsArray($exits, 'the run must still resolve after a collection cycle');
            $this->assertCount(2, $exits);
            $this->assertLessThan(7.0, $elapsed, 'a settled run must let the loop go idle');
            $this->assertSame([], $this->asyncPumpsOf($pump), 'a settled run releases its pump list');
            $this->assertTrue($pump->allDone());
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

    /**
     * sugar-pty-027 canceller pin: cancelling the promise runAsync() returns
     * stops every child pump through the explicit canceller this class owns,
     * deterministically and without the loop ever running again. Reverting to
     * a bare all()->then() has no owned list to reflect, so the pin reddens.
     */
    public function testCancellingTheParentPromiseStopsEveryChildPump(): void
    {
        $this->requirePtySyscalls();

        $loop = new StreamSelectLoop();
        $sys = new PosixPtySystem();
        $pairs = [];
        $sinks = [];
        $pump = new MultiPump();

        try {
            $opts = (new PumpOptions())
                ->withSelectTimeoutUs(10_000)
                ->withFlushDeadlineSec(0.2);

            // Children that stay alive: nothing settles on its own, so the
            // ONLY way the pumps stop is the parent's canceller running.
            foreach ([0, 1] as $i) {
                $pair = $sys->open(80, 24);
                $child = $pair->slave()->spawn(['/bin/bash', '-c', 'sleep 30']);
                $sink = \fopen('php://temp', 'r+');
                $this->assertIsResource($sink);
                $pairs[$i] = $pair;
                $sinks[$i] = $sink;
                $this->children[] = $child;
                $pump->add($pair->master(), $sink, $child, $opts);
            }

            $promise = $pump->runAsync($loop);
            $running = $this->asyncPumpsOf($pump);
            $this->assertCount(2, $running);
            foreach ($running as $rp) {
                $this->assertTrue($rp->isRunning());
            }

            $promise->cancel();

            foreach ($running as $rp) {
                $this->assertFalse($rp->isRunning(), 'the parent canceller must stop every child pump');
            }
            $this->assertSame([], $this->asyncPumpsOf($pump), 'a cancelled run releases its pump list');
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

    /**
     * Read the private pump list runAsync() owns. The retention/canceller
     * contract is internal, so the pin reaches it by reflection rather than
     * widening the public surface.
     *
     * @return list<ReactPump>
     */
    private function asyncPumpsOf(MultiPump $pump): array
    {
        $prop = (new \ReflectionClass(MultiPump::class))->getProperty('asyncPumps');
        $prop->setAccessible(true);
        /** @var list<ReactPump> $pumps */
        $pumps = $prop->getValue($pump);
        return $pumps;
    }
}
