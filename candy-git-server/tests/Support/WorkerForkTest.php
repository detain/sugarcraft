<?php

declare(strict_types=1);

namespace SugarCraft\GitServer\Tests\Support;

use PHPUnit\Framework\TestCase;
use SugarCraft\GitServer\Support\WorkerFork;

/**
 * Owner ruling 8b: the fork-per-request pool behind the HTTP listener.
 *
 * The pool's load-bearing contracts, each pinned here: the handler runs
 * in a separate process and its output reaches the client; capacity
 * refuses NEWCOMERS (established workers are never cut); terminateAll()
 * ends even a SIGTERM-ignoring worker inside the KILL ladder; and — the
 * one no in-process test can fake — a worker whose parent was SIGKILLed
 * exits on its own via the parent-death pipe (driver script below, the
 * daemon-e2e-child pattern).
 */
final class WorkerForkTest extends TestCase
{
    protected function setUp(): void
    {
        if (!WorkerFork::supported()) {
            $this->markTestSkipped('pcntl fork pool needs POSIX with pcntl_*');
        }
    }

    public function testWorkerRunsTheHandlerAndItsBytesReachTheClient(): void
    {
        $pool = new WorkerFork();
        [$near, $far] = $this->pair();

        $spawned = $pool->fork(static function ($client): bool {
            \fwrite($client, 'served-by-worker');

            return false; // request finished
        }, $far);
        \fclose($far);
        $this->assertTrue($spawned, 'a free pool must spawn');

        $got = '';
        \stream_set_blocking($near, false);
        $until = \microtime(true) + 5.0;
        while (\microtime(true) < $until && !\str_contains($got, 'served-by-worker')) {
            $chunk = \fread($near, 4096);
            if ($chunk === false || ($chunk === '' && \feof($near))) {
                break;
            }
            $got .= $chunk;
            \usleep(10_000);
        }
        \fclose($near);

        $this->assertSame('served-by-worker', $got);

        // And the worker must EXIT (not linger) once its handler is done.
        $until = \microtime(true) + 5.0;
        while (\microtime(true) < $until && $pool->live() > 0) {
            \usleep(10_000);
        }
        $this->assertSame(0, $pool->live(), 'a finished worker must reap out of the pool');
        $this->assertSame(1, $pool->totalSpawned());
    }

    public function testCapacityRefusesTheNewcomerNotAnEstablishedWorker(): void
    {
        $pool = new WorkerFork(maxWorkers: 1);
        [$near1, $far1] = $this->pair();
        [$near2, $far2] = $this->pair();

        $first = $pool->fork(static fn (): bool => true, $far1); // forever worker
        $this->assertTrue($first);
        $second = $pool->fork(static fn (): bool => true, $far2);
        $this->assertFalse($second, 'a full pool refuses the newcomer');
        $this->assertSame(1, $pool->live(), 'the established worker kept its seat');

        $pool->terminateAll();
        $this->assertSame(0, $pool->live(), 'terminateAll ends every worker, TERM ladder first');

        \fclose($far1);
        \fclose($far2);
        \fclose($near1);
        \fclose($near2);
    }

    public function testTerminateAllEndsEvenATermIgnoringWorker(): void
    {
        $pool = new WorkerFork();
        [$near, $far] = $this->pair();

        // A worker that re-arms SIGTERM to ignore: only the KILL rung can
        // end it, exactly the case the ladder exists for.
        $spawned = $pool->fork(static function ($client): bool {
            \pcntl_signal(\SIGTERM, \SIG_IGN);

            return true; // never finishes on its own
        }, $far);
        $this->assertTrue($spawned);

        $started = \microtime(true);
        $pool->terminateAll();
        $elapsed = \microtime(true) - $started;

        $this->assertSame(0, $pool->live(), 'the KILL rung must clear a TERM-immune worker');
        $this->assertLessThan(6.0, $elapsed, 'TERM grace + KILL wait stay bounded');

        \fclose($far);
        \fclose($near);
    }

    /**
     * Foreign-descriptor release: everything the parent passes in $foreign
     * is closed inside the worker at entry — a wedged worker must never
     * keep the LISTEN port or a neighbour's stream alive. Pinned with a
     * captured resource the handler inspects from inside the child.
     */
    public function testForeignDescriptorsAreClosedInsideTheWorker(): void
    {
        $pool = new WorkerFork();
        [$near, $far] = $this->pair();
        [$foreignNear, $foreignFar] = $this->pair();

        $spawned = $pool->fork(static function ($client) use ($foreignFar): bool {
            // The child reports what its own copy of the foreign stream
            // became: runWorker() closes $foreign BEFORE the first tick,
            // so is_resource must read false in the child.
            \fwrite($client, \is_resource($foreignFar) ? 'still-open' : 'foreign-closed');

            return false;
        }, $far, [$foreignFar]);
        $this->assertTrue($spawned);
        \fclose($far);
        $this->assertTrue(\is_resource($foreignFar), 'the parent copy is untouched');

        $got = '';
        \stream_set_blocking($near, false);
        $until = \microtime(true) + 5.0;
        while (\microtime(true) < $until && !\str_contains($got, 'closed')) {
            $chunk = \fread($near, 4096);
            if ($chunk === false || ($chunk === '' && \feof($near))) {
                break;
            }
            $got .= $chunk;
            \usleep(10_000);
        }

        $this->assertStringContainsString('foreign-closed', $got);
        \fclose($near);
        \fclose($foreignNear);
        @\fclose($foreignFar); // parent end: closed here, not by the child
    }

    /**
     * THE orphan gate (brief-mandated, run synchronously in this test's
     * turn): a pool host process is SIGKILLed while one of its workers
     * owns a connection; the worker must exit within the bounded teardown
     * window via the parent-death pipe — no orphans survive the pool host.
     *
     * SIGKILL is the ONLY realistic way to test this (a clean exit always
     * runs stop/terminateAll first), and it is also the worst case:
     * inherited SIG_IGN dispositions, un-runnable loops, no shutdown
     * handlers.
     */
    public function testKilledPoolHostLeavesNoOrphanWorkers(): void
    {
        $driver = __DIR__ . '/worker-fork-death-driver.php';
        $this->assertFileExists($driver);

        $proc = \proc_open(
            [\PHP_BINARY, $driver],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($proc);
        \stream_set_blocking($pipes[1], false);

        // Wait for "WORKER <pid>" on the driver's stdout (5 s boot budget).
        $workerPid = 0;
        $line = '';
        $until = \microtime(true) + 5.0;
        while (\microtime(true) < $until) {
            $chunk = \fread($pipes[1], 1024);
            if ($chunk === false) {
                break;
            }
            $line .= $chunk;
            if (\preg_match('/WORKER (\d+)/', $line, $m)) {
                $workerPid = (int) $m[1];

                break;
            }
            \usleep(20_000);
        }
        $this->assertGreaterThan(0, $workerPid, 'driver must report its worker pid: ' . $line);
        $this->assertFileExists('/proc/' . $workerPid, 'the worker is alive while its pool host runs');

        // SIGKILL the host: no handler runs, no terminateAll happens.
        \proc_terminate($proc, 9);
        $this->assertGreaterThanOrEqual(0, \proc_close($proc));

        // Bounded teardown window (census ceiling): the death-pipe EOF is
        // the worker's cue. Poll until /proc forgets it.
        $deadline = \microtime(true) + 8.0;
        $orphanSeen = true;
        while (\microtime(true) < $deadline) {
            if (!\file_exists('/proc/' . $workerPid)) {
                $orphanSeen = false;

                break;
            }
            // A zombie is already dead (exit_releases getResources first —
            // the death pipe closed at the instant of death); only a live
            // process counts as an orphan.
            $state = $this->processState($workerPid);
            if ($state === 'Z') {
                $orphanSeen = false;

                break;
            }
            \usleep(20_000);
        }
        $this->assertFalse($orphanSeen, 'worker ' . $workerPid . ' outlived its SIGKILLed pool host — the parent-death pipe is broken');
    }

    /**
     * GS-001: a worker cut by its own alarm ceiling used to vanish and
     * leave the client staring at a bare FIN — the death was invisible on
     * the wire and a client mid-request could read the truncation as a
     * hang. The bye handler now writes a minimal 503 through the client
     * socket it owns before exiting; this pins the ceiling arm with a
     * 1-second pool bound and a forever handler.
     */
    public function testAlarmCeilingCutLeavesA503OnTheClientSocket(): void
    {
        $pool = new WorkerFork(maxWorkers: 64, ceilingSeconds: 1.0);
        [$near, $far] = $this->pair();

        $spawned = $pool->fork(static fn (): bool => true, $far); // never finishes on its own
        $this->assertTrue($spawned);
        \fclose($far);

        $got = '';
        \stream_set_blocking($near, false);
        $until = \microtime(true) + 8.0;
        while (\microtime(true) < $until && !\str_contains($got, "\r\n\r\n")) {
            $chunk = \fread($near, 4096);
            if ($chunk === false || ($chunk === '' && \feof($near))) {
                break;
            }
            $got .= $chunk;
            \usleep(10_000);
        }

        $this->assertStringStartsWith('HTTP/1.1 503 Service Unavailable', $got, 'the ceiling-cut worker must answer before dying');
        \fclose($near);

        $until = \microtime(true) + 5.0;
        while (\microtime(true) < $until && $pool->live() > 0) {
            \usleep(10_000);
        }
        $this->assertSame(0, $pool->live(), 'the alarmed-out worker must reap out of the pool');
    }

    /**
     * GS-021: a stream_select FAILURE (false) used to take the same break as
     * a clean idle and exit 0 — a poll error reported itself as a healthy
     * shutdown: no status for the supervisor, no farewell for the client,
     * nothing for the operator. The arm now writes the 503 on step 3's
     * channel, names the errno on STDERR, and exits
     * WorkerFork::POLL_FAILURE_EXIT_STATUS.
     *
     * Determinism: the failure is FORCED through the signal seam the pool
     * already drives. The worker's first tick replaces the ceiling alarm's
     * exiting $bye with a handler that re-arms and RETURNS; PHP's
     * stream_select does not restart on EINTR (probed: a delivered signal
     * whose handler returns yields false), so the alarm edge landing inside
     * the 1 s poll — the worker's steady state — is a poll FAILURE, not a
     * cooperative death. The forever-handler returns true, so ONLY the
     * select-false arm can end this worker; the re-armed alarm guarantees
     * the edge arrives within ~2 s. The pcntl_waitpid below is an event
     * wait, and the 5 s read bound is a safety ceiling, not the race.
     */
    public function testFailedPollExitsNonZeroAndLeavesA503OnTheClientSocket(): void
    {
        $pool = new WorkerFork(maxWorkers: 64, ceilingSeconds: 1.0);
        [$near, $far] = $this->pair();

        $spawned = $pool->fork(static function ($client): bool {
            \pcntl_signal(\SIGALRM, static function (): void {
                \pcntl_alarm(1); // knock again until an edge lands inside select
            });
            // fork() does not surface the child pid; the worker reports its
            // own through the connection (the death-driver's pattern).
            \fwrite($client, 'ARMED ' . \getmypid() . "\n");
            \fflush($client);

            return true; // never finishes on its own
        }, $far);
        $this->assertTrue($spawned);
        \fclose($far);

        $got = '';
        \stream_set_blocking($near, false);
        $until = \microtime(true) + 5.0;
        while (\microtime(true) < $until && !\str_contains($got, "\n")) {
            $chunk = \fread($near, 4096);
            if ($chunk === false || ($chunk === '' && \feof($near))) {
                break;
            }
            $got .= $chunk;
            \usleep(10_000);
        }
        if (!\preg_match('/^ARMED (\d+)\n/', $got, $m)) {
            $pool->terminateAll();
            \fclose($near);
            $this->fail('the worker must announce itself before the induced failure: ' . $got);
        }
        $pid = (int) $m[1];

        // The poisoned poll ends the worker; wait for THAT event, not a clock.
        $status = 0;
        $reaped = \pcntl_waitpid($pid, $status);
        $this->assertSame($pid, $reaped, 'the failed-poll worker must exit on its own alarm edge');
        $this->assertTrue(\pcntl_wifexited($status), 'the worker must exit, not die on a signal');
        $this->assertSame(
            WorkerFork::POLL_FAILURE_EXIT_STATUS,
            \pcntl_wexitstatus($status),
            'a poll FAILURE must not report the exit(0) of a clean idle'
        );

        // And the client it left must hold step 3's wire answer, not a bare FIN.
        $body = \substr($got, \strlen($m[0]));
        $until = \microtime(true) + 5.0;
        while (\microtime(true) < $until && !\str_contains($body, "\r\n\r\n")) {
            $chunk = \fread($near, 4096);
            if ($chunk === false || ($chunk === '' && \feof($near))) {
                break;
            }
            $body .= $chunk;
            \usleep(10_000);
        }
        \fclose($near);
        $this->assertStringStartsWith('HTTP/1.1 503 Service Unavailable', $body, 'the failed-poll worker must farewell before dying');

        $until = \microtime(true) + 5.0;
        while (\microtime(true) < $until && $pool->live() > 0) {
            \usleep(10_000);
        }
        $this->assertSame(0, $pool->live(), 'a non-zero exit must still reap out of the pool');
    }

    /**
     * GS-021's other leg: the CLEAN idle path is untouched. A silent
     * connection whose handler finishes on a select TIMEOUT (0, not false)
     * still exits 0 and still sends NOTHING — a 503 on a completed request
     * would be its own defect. Default 300 s ceiling: no alarm edge can fire
     * inside this window, so the only expiry the worker sees is the loop's
     * own clean 1 s poll timeout; the pcntl_waitpid is an event wait.
     */
    public function testCleanIdleExpiryStillExitsZeroAndSendsNothing(): void
    {
        $pool = new WorkerFork();
        [$near, $far] = $this->pair();

        $ticks = 0; // mutated in the CHILD's copy only; the parent never reads it
        $spawned = $pool->fork(static function ($client) use (&$ticks): bool {
            $ticks++;
            if ($ticks === 1) {
                \fwrite($client, 'ARMED ' . \getmypid() . "\n");
                \fflush($client);

                return true; // hold the seat through one clean expiry
            }

            return false; // request finished on the timeout tick
        }, $far);
        $this->assertTrue($spawned);
        \fclose($far);

        $got = '';
        \stream_set_blocking($near, false);
        $until = \microtime(true) + 5.0;
        while (\microtime(true) < $until && !\str_contains($got, "\n")) {
            $chunk = \fread($near, 4096);
            if ($chunk === false || ($chunk === '' && \feof($near))) {
                break;
            }
            $got .= $chunk;
            \usleep(10_000);
        }
        if (!\preg_match('/^ARMED (\d+)\n/', $got, $m)) {
            $pool->terminateAll();
            \fclose($near);
            $this->fail('the worker must announce itself: ' . $got);
        }

        $status = 0;
        $reaped = \pcntl_waitpid((int) $m[1], $status);
        $this->assertSame((int) $m[1], $reaped, 'the finished worker must exit on its own');
        $this->assertTrue(\pcntl_wifexited($status));
        $this->assertSame(0, \pcntl_wexitstatus($status), 'a clean idle must keep exit 0');

        // Everything after the announce line is what the idle path SENT: nothing.
        $after = '';
        $until = \microtime(true) + 5.0;
        while (\microtime(true) < $until) {
            $chunk = \fread($near, 4096);
            if ($chunk === false || ($chunk === '' && \feof($near))) {
                break;
            }
            if ($chunk === '') {
                \usleep(10_000);
                continue;
            }
            $after .= $chunk;
        }
        \fclose($near);
        $this->assertSame('', $after, 'the clean idle path must not farewell — that is the failure arm alone');

        $until = \microtime(true) + 5.0;
        while (\microtime(true) < $until && $pool->live() > 0) {
            \usleep(10_000);
        }
        $this->assertSame(0, $pool->live(), 'the manually-waited worker must drop its seat via the ECHILD branch');
    }

    /**
     * GS-008: the ceiling used to be a suggestion — its ONLY enforcer was
     * the worker's own pcntl_alarm, so a worker that disarmed its signal
     * dispositions (a handler installing SIG_IGN over the pool's $bye, or
     * any wedged state that stops running PHP signal handlers) lived past
     * the bound forever while the config claimed its life was bounded.
     * The pool now escalates parent-side in reap(): at the ceiling TERM
     * (the cooperative rung it missed), and after the same
     * TERM_GRACE_SECONDS terminateAll() grants, KILL.
     *
     * Determinism: the worker makes itself deaf to TERM/INT/ALRM in its
     * first handler tick (installed AFTER the pool armed $bye, so it wins
     * the disposition), returns true forever, and the parent's death pipe
     * stays open — nothing but the reap() escalation can end this worker.
     * Removing the escalation branch leaves live() pinned at 1 for the
     * whole 8 s census window and reddens exactly this test; an
     * escalation that fired before the ceiling (e.g. comparing against a
     * constant 0) trips the elapsed floor below instead.
     */
    public function testCeilingEscalatesParentSideEvenWhenTheWorkerIgnoresSignals(): void
    {
        $pool = new WorkerFork(maxWorkers: 64, ceilingSeconds: 1.0);
        [$near, $far] = $this->pair();

        $spawned = $pool->fork(static function ($client): bool {
            // Installed over the pool's $bye: the alarm edge and every
            // terminateAll TERM land on deaf ears from here on.
            \pcntl_signal(\SIGTERM, \SIG_IGN);
            \pcntl_signal(\SIGINT, \SIG_IGN);
            \pcntl_signal(\SIGALRM, \SIG_IGN);
            \fwrite($client, 'DEAF ' . \getmypid() . "\n");
            \fflush($client);

            return true; // never finishes on its own
        }, $far);
        $this->assertTrue($spawned);
        \fclose($far);

        $got = '';
        \stream_set_blocking($near, false);
        $until = \microtime(true) + 5.0;
        while (\microtime(true) < $until && !\str_contains($got, "\n")) {
            $chunk = \fread($near, 4096);
            if ($chunk === false || ($chunk === '' && \feof($near))) {
                break;
            }
            $got .= $chunk;
            \usleep(10_000);
        }
        if (!\preg_match('/^DEAF (\d+)\n/', $got, $m)) {
            $pool->terminateAll();
            \fclose($near);
            $this->fail('the deaf worker must announce itself: ' . $got);
        }
        $pid = (int) $m[1];

        // The parent's reap() is the only execution available to the
        // escalation, and live() is its public door — sweep until the
        // seat frees or the census window closes.
        $start = \microtime(true);
        $deadline = $start + 8.0;
        while (\microtime(true) < $deadline && $pool->live() > 0) {
            \usleep(20_000);
        }
        $elapsed = \microtime(true) - $start;
        \fclose($near);

        $this->assertSame(0, $pool->live(), 'a worker deaf to every cooperative cue must still die at its ceiling — parent-side escalation');
        $this->assertNull($this->processState($pid), 'the escalated worker must be gone, not merely unreaped');
        // Earliest honest death for a deaf worker: the ceiling (1.0 s,
        // measured from the fork, so ~from this announce) PLUS the
        // TERM_GRACE the ladder owes before KILL — minus slack. A
        // mutation that escalates early (a zeroed ceiling) or skips the
        // TERM rung and KILLs at the bound dies inside this floor; one
        // that never escalates trips the live() assertion above.
        $this->assertGreaterThanOrEqual(
            1.0 + WorkerFork::TERM_GRACE_SECONDS - 0.3,
            $elapsed,
            'the escalation must honour the ceiling and the TERM grace — cutting a healthy worker early is its own defect'
        );
    }

    /** @return array{0: resource, 1: resource} */
    private function pair(): array
    {
        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);

        return $pair;
    }

    private function processState(int $pid): ?string
    {
        $stat = @\file_get_contents('/proc/' . $pid . '/stat');
        if ($stat === false) {
            return null;
        }
        $close = \strrpos($stat, ')');

        return $close === false ? null : \trim(\substr($stat, $close + 1))[0] ?? null;
    }
}
