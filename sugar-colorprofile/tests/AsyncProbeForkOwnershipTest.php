<?php

declare(strict_types=1);

namespace SugarCraft\ColorProfile\Tests;

use PHPUnit\Framework\TestCase;
use React\ChildProcess\Process;
use React\EventLoop\StreamSelectLoop;
use SugarCraft\ColorProfile\AsyncProbe;
use SugarCraft\ColorProfile\ColorProfile;
use SugarCraft\ColorProfile\Probe\InfocmpBinary;

/**
 * cp-S09 (sugar-colorprofile-004 + sugar-colorprofile-005): who may touch a
 * booked child, and when the reap is allowed to happen.
 *
 * Two hazards, one file:
 *
 *  - A `pcntl_fork()`'d child inherits a COPY of {@see AsyncProbe}'s static
 *    slot table, but the children those rows name stay the parent's: a
 *    proc_open handle is a right of the process that opened it. Reclaiming an
 *    inherited row therefore signaled a process the child does not own and
 *    proc_close()'d a handle whose exit status the parent is still waiting
 *    for. Fixed by stamping every row with the booking pid and dropping
 *    foreign rows silently — proven here by a REAL fork whose parent keeps a
 *    live double under a stale row, plus the in-process plant of the same
 *    shape. (The sugar-core precedent for this duty, and for the
 *    real-fork-shaped pin, is tests/Util/Tty/PosixBackendTest.php's raw-mode
 *    child test; the prose duty line itself sits in the AsyncProbe class
 *    docblock.)
 *  - The deadline ladder released the cap slot BEFORE the grace timer reaped
 *    the child, so a caller that stopped its loop between the two rungs
 *    stranded a live, TERM'd child that no sweeper could see. Fixed by the
 *    pending-reap ledger {@see AsyncProbe} drains on the next call — proven
 *    by the third test, which stops the loop AT the ladder fire and then
 *    makes the next probe call.
 */
final class AsyncProbeForkOwnershipTest extends TestCase
{
    protected function tearDown(): void
    {
        // plantBinary() stuffs a temp file into InfocmpBinary's static path memo.
        InfocmpBinary::reset();
        AsyncProbe::resetForTesting();
        parent::tearDown();
    }

    public function testAForkedChildDropsInheritedRowsWithoutSignalingTheParentsChild(): void
    {
        $this->requireForkSemantics();

        $term = 'xterm-256color';
        $saved = $this->armCleanEnv();
        $_ENV['TERM'] = $term;
        \putenv("TERM={$term}");
        AsyncProbe::resetForTesting();
        // The memo is planted BEFORE the fork so the child's copy carries it:
        // its probe call then runs the sweeper and answers from memory without
        // booking a child of its own (which the parent could never reap).
        $this->plantMemo($term, ColorProfile::Ansi256);

        // A live child the PARENT owns, parked on a loop nobody runs, aged
        // past its deadline — exactly the row a fork would inherit.
        $double = $this->startDouble();
        $pid = $this->trackedPid($double);
        $this->assertGreaterThan(0, $pid, 'setup: the double must be a live tracked child');
        $this->plantSlot(7, $double, -1.0, \getmypid());

        $verdictPath = \tempnam(\sys_get_temp_dir(), 'cp-s09-fork');
        $this->assertIsString($verdictPath);

        try {
            $childPid = \pcntl_fork();
            $this->assertNotSame(-1, $childPid, 'pcntl_fork() failed on a host that advertises ext-pcntl');

            if ($childPid === 0) {
                // The child: a COPY of the table above, and no right to it.
                // No assertion may run here — a throw would unwind into
                // PHPUnit machinery that belongs to the parent.
                $verdict = $this->childChecks($pid);
                \file_put_contents($verdictPath, $verdict);
                // Never return into PHPUnit's shutdown path (house idiom,
                // sugar-core/tests/Util/Proc/BoundedShutdownTest.php).
                \posix_kill(\getmypid(), 9);
                exit(0);
            }

            $status = 0;
            \pcntl_waitpid($childPid, $status);

            $verdict = (string) \file_get_contents($verdictPath);
            $this->assertSame(
                'ok',
                $verdict,
                "the forked child reported [{$verdict}] — an inherited row must be dropped, never killed or reaped",
            );

            // The parent's own view: the child handle is still MINE — still
            // open, still live, and still reapable by me.
            $this->assertFileExists('/proc/' . $pid, 'a forked child must not signal the parent\'s child');
            $this->assertTrue($double->isRunning(), 'the parent must still own a running double');
            $this->assertNotNull(
                $this->handleOf($double),
                'the parent\'s proc_open handle must survive — a fork must not proc_close it',
            );

            $this->canonicalReap($double);
            $this->assertFileDoesNotExist('/proc/' . $pid, 'setup: the parent can still reap its own child');
            $double = null;
        } finally {
            if ($double !== null) {
                $this->canonicalReap($double);
            }
            @\unlink($verdictPath);
            AsyncProbe::resetForTesting();
            $this->restoreEnv($saved);
            unset($_ENV['TERM']);
            \putenv('TERM');
        }
    }

    public function testAStaleForeignPidRowIsDroppedWhileAnOwnPidRowIsReaped(): void
    {
        $this->requireLinuxProc();

        $term = 'xterm-256color';
        $saved = $this->armCleanEnv();
        $_ENV['TERM'] = $term;
        \putenv("TERM={$term}");
        AsyncProbe::resetForTesting();
        $this->plantMemo($term, ColorProfile::Ansi256);

        $foreign = $this->startDouble();
        $foreignPid = $this->trackedPid($foreign);
        $mine = $this->startDouble();
        $minePid = $this->trackedPid($mine);

        // The mutation-proved arm: a stale row naming somebody else's pid. The
        // stamped number is inert metadata — killAndReap signals through the
        // HANDLE — so what the guard has to get right is the comparison, and
        // posix_getppid() is a live pid that is provably not ours.
        $this->plantSlot(11, $foreign, -1.0, \posix_getppid());
        // Its control: the identical row naming OUR pid must still be killed
        // and reaped, or the guard would only have turned reclaim into a
        // no-op that leaks every abandoned child.
        $this->plantSlot(12, $mine, -1.0, \getmypid());
        $this->assertSame(2, \count($this->slots()));

        try {
            AsyncProbe::colorProfile(new StreamSelectLoop());

            $this->assertSame([], $this->slots(), 'both stale rows must leave the table');

            $this->assertFileExists('/proc/' . $foreignPid, 'a foreign-pid row must be dropped, not killed');
            $this->assertNotNull($this->handleOf($foreign), 'a foreign-pid row must never be proc_close-d');
            $this->assertTrue($foreign->isRunning(), 'the double behind a foreign row survives untouched');

            $this->assertFileDoesNotExist('/proc/' . $minePid, 'an own-pid stale row must still be killed AND reaped');
            $this->assertNull($this->handleOf($mine), 'the own-pid row must be reaped, not merely signaled');
            $mine = null;
        } finally {
            if ($foreign !== null) {
                $this->canonicalReap($foreign);
            }
            if ($mine !== null) {
                $this->canonicalReap($mine);
            }
            AsyncProbe::resetForTesting();
            $this->restoreEnv($saved);
            unset($_ENV['TERM']);
            \putenv('TERM');
        }
    }

    public function testTheNextProbeCallReapsTheChildAStoppedLoopLeftInTheGraceWindow(): void
    {
        $this->requireLinuxProc();

        $term = 'xterm-256color';
        $saved = $this->armCleanEnv();
        $_ENV['TERM'] = $term;
        \putenv("TERM={$term}");
        // A TERM-immune child: the deadline rung's SIGTERM cannot end it, so
        // the window between the release and the grace SIGKILL is real and
        // observable (this is the gap tests/AsyncProbeBoundedTest.php:86-98
        // only ever described in prose).
        $binary = $this->plantBinary("#!/bin/sh\ntrap '' TERM\nexec sleep 30\n");
        AsyncProbe::resetForTesting();

        $stranded = null;
        $strandedPid = 0;
        $ladderFired = false;
        $reap = null;

        try {
            AsyncProbe::setDeadlinesForTesting(1, 1);

            $loop = new StreamSelectLoop();
            AsyncProbe::colorProfile($loop)->then(static function () use ($loop, &$ladderFired): void {
                // Stop the loop AT the ladder fire: the grace timer armed one
                // second later never runs, and nothing else is left to reap
                // the TERM'd child.
                $ladderFired = true;
                $loop->stop();
            });
            $watchdog = $loop->addTimer(3.0, static function () use ($loop): void {
                $loop->stop();
            });
            $loop->run();
            $loop->cancelTimer($watchdog);

            $this->assertTrue($ladderFired, 'the deadline rung must settle the caller with the chain answer');
            $this->assertSame([], $this->slots(), 'the deadline rung still releases the cap slot');

            $pending = $this->pendingRows();
            $this->assertCount(1, $pending, 'the released child must be booked in the pending-reap ledger');
            $stranded = $pending[array_key_first($pending)]['process'];
            $this->assertSame(
                \getmypid(),
                $pending[array_key_first($pending)]['owner'],
                'the ledger row carries the owning pid like every other row',
            );
            $strandedPid = $this->trackedPid($stranded);
            $this->assertGreaterThan(0, $strandedPid);
            // The hazard, stated as an assertion: right here the child is
            // alive, unreapable through the cap table, and its loop is gone.
            $this->assertFileExists('/proc/' . $strandedPid, 'setup: the TERM-immune child is still live inside the grace window');

            // The next probe call — the sweeper is the only thing left that
            // can see this child.
            $reap = $stranded;
            AsyncProbe::colorProfile(new StreamSelectLoop());

            $this->assertSame([], $this->pendingRows(), 'the sweeper must drain the ledger it reaps');
            $this->assertFileDoesNotExist(
                '/proc/' . $strandedPid,
                'the next call must kill AND reap the child the stopped loop abandoned — a killed-but-unreaped child keeps its /proc entry as state Z',
            );
            $this->assertFalse($reap->isRunning(), 'no live child may survive the drain');
            $this->assertNull($this->handleOf($reap), 'the handle must be proc_close-d, not merely signaled');
            foreach (['stdin', 'stdout', 'stderr'] as $pipe) {
                $this->assertTrue(
                    $this->pipeClosed($reap->{$pipe}),
                    "the stranded child's {$pipe} pipe must be closed by the drain",
                );
            }
            $stranded = null;
        } finally {
            // The second call spawned its own wedged child on a loop that was
            // never run; reap everything still booked before leaving.
            foreach ($this->slots() as $row) {
                $this->canonicalReap($row['process']);
            }
            foreach ($this->pendingRows() as $row) {
                $this->canonicalReap($row['process']);
            }
            if ($stranded !== null) {
                $this->canonicalReap($stranded);
            }
            AsyncProbe::resetForTesting();
            $this->restoreEnv($saved);
            unset($_ENV['TERM']);
            \putenv('TERM');
            @\unlink($binary);
        }
    }

    // ------------------------------------------------------------------ pins

    /**
     * Runs INSIDE the forked child: no assertions, verdict as a string.
     */
    private function childChecks(int $parentChildPid): string
    {
        AsyncProbe::colorProfile(new StreamSelectLoop());

        if ($this->slots() !== []) {
            return 'row-not-dropped';
        }
        if (\file_exists('/proc/' . $parentChildPid)) {
            return 'ok';
        }

        return 'double-killed';
    }

    // --------------------------------------------------------------- fixtures

    /**
     * A live child on a loop that is never run — vendor can neither observe
     * nor reap it, which is what makes it a stand-in for an abandoned probe.
     */
    private function startDouble(): Process
    {
        $process = new Process('exec sleep 30');
        $process->start(new StreamSelectLoop());

        return $process;
    }

    /**
     * @param float $deadlineOffset seconds from now (negative = already stale)
     */
    private function plantSlot(int $token, Process $process, float $deadlineOffset, int $owner): void
    {
        $slots = $this->slots();
        $slots[$token] = ['process' => $process, 'deadline' => \microtime(true) + $deadlineOffset, 'owner' => $owner];
        $this->slotProperty()->setValue(null, $slots);
    }

    /**
     * @return array<int, array{process: Process, deadline: float, owner?: int}>
     */
    private function slots(): array
    {
        return $this->slotProperty()->getValue();
    }

    private function slotProperty(): \ReflectionProperty
    {
        return new \ReflectionProperty(AsyncProbe::class, 'inFlight');
    }

    /**
     * @return array<int, array{process: Process, owner: int}>
     */
    private function pendingRows(): array
    {
        return (new \ReflectionProperty(AsyncProbe::class, 'pendingReap'))->getValue();
    }

    private function plantMemo(string $term, ColorProfile $profile): void
    {
        $memo = new \ReflectionProperty(AsyncProbe::class, 'settledMemo');
        $current = $memo->getValue() ?? [];
        $current[\strtolower($term)] = $profile;
        $memo->setValue(null, $current);
    }

    /**
     * @return resource|null
     */
    private function handleOf(Process $process)
    {
        return (new \ReflectionProperty(Process::class, 'process'))->getValue($process);
    }

    /**
     * Whether a child pipe is closed. The vendor stream classes disagree on
     * the public spelling (ReadableResourceStream answers isOpen(),
     * WritableResourceStream has no accessor at all), so the check follows
     * the shape that exists rather than asserting on one class only.
     *
     * @param object|null $stream
     */
    private function pipeClosed(?object $stream): bool
    {
        if ($stream === null) {
            return true;
        }
        if (\method_exists($stream, 'isClosed')) {
            return (bool) $stream->isClosed();
        }
        if (\method_exists($stream, 'isOpen')) {
            return ! (bool) $stream->isOpen();
        }

        return (bool) (new \ReflectionProperty($stream, 'closed'))->getValue($stream);
    }

    private function trackedPid(Process $process): int
    {
        $resource = $this->handleOf($process);
        if (!\is_resource($resource)) {
            return -1;
        }

        return (int) (\proc_get_status($resource)['pid'] ?? -1);
    }

    /**
     * The library's own safe reap order (killAndReap, CP-28): signal, close
     * the pipes, and finish close() only if the handle is still open — a
     * test-side reap must not re-create the hazard the fix removed.
     */
    private function canonicalReap(Process $process): void
    {
        $process->terminate(\defined('SIGKILL') ? \SIGKILL : 9);
        $process->stdin?->close();
        $process->stdout?->close();
        $process->stderr?->close();
        if (\is_resource($this->handleOf($process))) {
            $process->close();
        }
    }

    /**
     * @return array<string, string|false>
     */
    private function armCleanEnv(): array
    {
        $saved = [];
        foreach ([
            'CLICOLOR_FORCE', 'FORCE_COLOR', 'NO_COLOR', 'CLICOLOR', 'COLORTERM',
            'TERM_PROGRAM', 'WT_SESSION', 'GOOGLE_CLOUD_SHELL', 'TMUX', 'STY',
        ] as $key) {
            $saved[$key] = \getenv($key);
            unset($_ENV[$key]);
            \putenv($key);
        }

        return $saved;
    }

    /**
     * @param array<string, string|false> $saved
     */
    private function restoreEnv(array $saved): void
    {
        foreach ($saved as $key => $value) {
            if ($value === false) {
                unset($_ENV[$key]);
                \putenv($key);
                continue;
            }
            $_ENV[$key] = $value;
            \putenv("{$key}={$value}");
        }
    }

    private function plantBinary(string $body): string
    {
        // House binary-stub shape (M10 precedent): tempnam script + the
        // InfocmpBinary path seam stuffed by reflection.
        $path = \tempnam(\sys_get_temp_dir(), 'cp-s09');
        self::assertIsString($path);
        \file_put_contents($path, $body);
        \chmod($path, 0755);
        (new \ReflectionProperty(InfocmpBinary::class, 'path'))->setValue(null, $path);

        return $path;
    }

    private function requireLinuxProc(): void
    {
        if (\PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('zombie accounting requires /proc');
        }
    }

    private function requireForkSemantics(): void
    {
        $this->requireLinuxProc();
        if (
            !\function_exists('pcntl_fork')
            || !\function_exists('pcntl_waitpid')
            || !\function_exists('posix_kill')
            || !\function_exists('posix_getppid')
        ) {
            self::markTestSkipped('the fork-shaped ownership pin needs ext-pcntl and ext-posix');
        }
    }
}
