<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests\Posix;

use PHPUnit\Framework\TestCase;
use SugarCraft\Pty\Contract\Child;
use SugarCraft\Pty\Exception\PumpDeadlineExceededException;
use SugarCraft\Pty\Posix\MultiPump;
use SugarCraft\Pty\Posix\PosixPtySystem;

/**
 * E717 — MultiPump::run()'s optional caller-bound.
 *
 * run() without a deadline is unbounded until every session reaches its
 * done state (child exited + flush window, or master EOF) — a live-but-
 * silent child pins it forever. run($pumpDeadlineUs) is the supervisor-
 * scoped opt-in bound: expiry returns the PARTIAL exit map without
 * touching session state, so a later run() resumes draining the same
 * multiplexer. The bound hands control back; it never kills anything.
 * run(exitDeadlineSec: ...) is the loud bound: a session still not done when
 * it lapses makes run() throw PumpDeadlineExceededException, again without
 * killing or unregistering anything.
 */
final class MultiPumpBoundingTest extends TestCase
{
    use \SugarCraft\Pty\Tests\Support\RequiresPtyCapability;

    private function requirePtySyscalls(): void
    {
        $this->requireBasePtyCapability();
        if (!\is_executable('/bin/bash')) {
            $this->markTestSkipped('/bin/bash is required by the pump fixtures.');
        }
    }

    /** @var list<Child> */
    private array $children = [];

    /** @var list<resource> */
    private array $streams = [];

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
        foreach ($this->streams as $stream) {
            if (\is_resource($stream)) {
                @\fclose($stream);
            }
        }
        $this->streams = [];
    }

    public function testRunRejectsNonPositiveDeadline(): void
    {
        $pump = new MultiPump();
        $this->expectException(\InvalidArgumentException::class);
        $pump->run(0);
    }

    public function testRunRejectsNegativeDeadline(): void
    {
        $pump = new MultiPump();
        $this->expectException(\InvalidArgumentException::class);
        $pump->run(-1);
    }

    /**
     * @return iterable<string, array{float}>
     */
    public static function invalidExitDeadlines(): iterable
    {
        yield 'zero' => [0.0];
        yield 'negative' => [-1.0];
        yield 'infinite' => [\INF];
        yield 'nan' => [\NAN];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidExitDeadlines')]
    public function testRunRejectsAnInvalidExitDeadline(float $exitDeadlineSec): void
    {
        $pump = new MultiPump();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('exitDeadlineSec');
        $pump->run(null, $exitDeadlineSec);
    }

    public function testEmptyPumpWithExitDeadlineReturnsImmediately(): void
    {
        $this->assertSame([], (new MultiPump())->run(null, 1.0));
    }

    public function testExitDeadlineThrowsTypedAndLeavesTheSessionLive(): void
    {
        $this->requirePtySyscalls();

        $system = new PosixPtySystem();
        $pair = $system->open(80, 24);
        $child = $pair->slave()->spawn(
            ['/bin/bash', '-c', "printf 'first-chunk\\n'; sleep 30"],
        );
        $this->children[] = $child;
        $sink = \fopen('php://temp', 'r+');
        $this->streams[] = $sink;

        $pump = new MultiPump();
        $id = $pump->add($pair->master(), $sink, $child);

        $started = \microtime(true);
        try {
            $pump->run(null, 0.5);
            $this->fail('a live, silent child must make the exit deadline throw');
        } catch (PumpDeadlineExceededException $e) {
            $elapsed = \microtime(true) - $started;
            $this->assertLessThan(8.0, $elapsed, 'the deadline must end the run');
            $this->assertSame(0.5, $e->deadlineSec);
            $this->assertGreaterThanOrEqual(0.5, $e->elapsedSec);
            $this->assertTrue($e->childRunning);
            $this->assertGreaterThanOrEqual(\strlen("first-chunk\n"), $e->readBytes);
            $this->assertStringContainsString('1 session(s)', $e->getMessage());
        }

        // Nothing was killed or unregistered, and the bytes still arrived.
        $this->assertFalse($child->exited());
        $this->assertFalse($pump->allDone());
        $this->assertTrue($pump->has($id));
        \rewind($sink);
        $this->assertStringContainsString('first-chunk', (string) \stream_get_contents($sink));

        // The caller kills; the same multiplexer then finishes normally.
        $child->kill(Child::SIGKILL);
        $child->wait();
        $pump->run(null, 5.0);
        $this->assertTrue($pump->allDone());

        $pair->master()->close();
    }

    public function testExitDeadlineIsQuietWhenEverySessionFinishes(): void
    {
        $this->requirePtySyscalls();

        $system = new PosixPtySystem();
        $pair = $system->open(80, 24);
        $child = $pair->slave()->spawn(['/bin/bash', '-c', "printf 'done\\n'"]);
        $this->children[] = $child;
        $sink = \fopen('php://temp', 'r+');
        $this->streams[] = $sink;

        $pump = new MultiPump();
        $id = $pump->add($pair->master(), $sink, $child);

        $exits = $pump->run(null, 10.0);
        $this->assertTrue($pump->allDone());
        // Master EOF can end the session before the exit status is captured,
        // so the code may be null (run()'s documented "not captured" leg).
        $this->assertArrayHasKey($id, $exits);
        \rewind($sink);
        $this->assertStringContainsString('done', (string) \stream_get_contents($sink));

        $pair->master()->close();
    }

    public function testTheEarlierResumableBoundStillReturnsWithoutThrowing(): void
    {
        $this->requirePtySyscalls();

        $system = new PosixPtySystem();
        $pair = $system->open(80, 24);
        $child = $pair->slave()->spawn(['/bin/bash', '-c', 'sleep 30']);
        $this->children[] = $child;
        $sink = \fopen('php://temp', 'r+');
        $this->streams[] = $sink;

        $pump = new MultiPump();
        $id = $pump->add($pair->master(), $sink, $child);

        $this->assertSame([$id => null], $pump->run(200_000, 30.0));
        $this->assertFalse($pump->allDone());

        $pair->master()->close();
    }

    public function testEmptyPumpWithDeadlineStillReturnsImmediately(): void
    {
        $pump = new MultiPump();
        $started = \microtime(true);
        $this->assertSame([], $pump->run(1_000_000));
        $this->assertLessThan(1.0, \microtime(true) - $started);
    }

    public function testDeadlineReturnsPartialStateAndSecondRunResumes(): void
    {
        $this->requirePtySyscalls();

        $system = new PosixPtySystem();
        $pair = $system->open(80, 24);
        // Writes a chunk early, then stays alive and silent: the session
        // can only end via child-exit + flush, so an unbounded run() would
        // pin this test for the full sleep.
        $child = $pair->slave()->spawn(
            ['/bin/bash', '-c', "printf 'first-chunk\\n'; sleep 30"],
        );
        $this->children[] = $child;
        $sink = \fopen('php://temp', 'r+');
        $this->streams[] = $sink;

        $pump = new MultiPump();
        $id = $pump->add($pair->master(), $sink, $child);

        $started = \microtime(true);
        $first = $pump->run(300_000);
        $elapsed = \microtime(true) - $started;

        // 1. The bound fired — not the session-done path (impossible for a
        //    live child) and not any hidden clock: 30s of sleep elapsed
        //    nowhere near the ceiling.
        $this->assertLessThan(8.0, $elapsed, 'deadline must return control');
        // 2. Nothing was killed, no session was marked done: state intact.
        $this->assertFalse($child->exited());
        $this->assertFalse($pump->allDone(), 'early return must not mark sessions done');
        $this->assertTrue($pump->has($id));
        $this->assertSame([$id => null], $first, 'partial map: live child has no exit code yet');
        // 3. Bytes produced before the bound were still delivered.
        \rewind($sink);
        $this->assertStringContainsString('first-chunk', (string) \stream_get_contents($sink));

        // Now supply the event-driven exit (caller kill) and resume: the
        // SAME multiplexer finishes through its normal session-done path.
        $child->kill(Child::SIGKILL);
        $child->wait();

        $second = $pump->run(5_000_000);
        $this->assertTrue($pump->allDone(), 'resumed run must drive the dead-child flush to done');
        $this->assertArrayHasKey($id, $second);

        $pair->master()->close();
    }
}
