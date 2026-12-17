<?php

declare(strict_types=1);

namespace SugarCraft\GitServer\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use SugarCraft\GitServer\Config;
use SugarCraft\GitServer\HttpSmartProtocol\HttpListener;
use SugarCraft\GitServer\HttpSmartProtocol\Server;
use SugarCraft\GitServer\Support\WorkerFork;

/**
 * GS-009: the shutdown path pinned as ONE sequence.
 *
 * The pool's individual rungs already have owners in this suite — the KILL
 * rung on a TERM-immune worker, the parent-side ceiling escalation, the
 * alarm and failed-poll farewells, the idle-dropped seat — and the listener
 * level has its own "stop() terminates the pool" one-liner. What nothing
 * pinned was the graceful-shutdown PATH itself, in the order a supervisor
 * actually depends on:
 *
 *   1. the DRAIN SIGNAL lands — a cooperative worker is the one rung that
 *      must answer its client before dying, and the farewell on its socket
 *      is the only observable proof the SIGTERM rung ran at all (a worker
 *      cleared by KILL leaves a bare EOF, indistinguishable to the peer
 *      from a hang);
 *   2. every seat is ACCOUNTED, both rungs, in one pool — deregistration
 *      is not death, so the census is /proc, not just live();
 *   3. the listener stops ACCEPTING before it drains, so no newcomer can
 *      fork a fresh worker into a shutdown already in progress, and the
 *      post-shutdown state is quiet: no address, no seats, no live workers,
 *      and a second stop() that does nothing.
 *
 * Mutation teeth, measured by hand: dropping the `posix_kill($pid, SIGTERM)`
 * rung out of terminateAll() leaves the cooperative worker to the KILL rung
 * — the farewell never appears and the elapsed ceiling trips; re-arming
 * SIGTERM to SIG_IGN in the worker's own setup (i.e. never installing the
 * drain handler) costs the same farewell while the elapsed figure still
 * looks healthy, which is why both assertions sit on the same leg.
 */
final class ShutdownSequenceTest extends TestCase
{
    private string $tmpDir;

    private ?StreamSelectLoop $loop = null;

    protected function setUp(): void
    {
        if (!WorkerFork::supported()) {
            $this->markTestSkipped('the drain legs drive the real fork pool (POSIX with pcntl_*)');
        }
        $this->tmpDir = \sys_get_temp_dir() . '/cgs-shutdown-' . \uniqid('', true);
        \mkdir($this->tmpDir . '/repositories', 0755, true);
    }

    protected function tearDown(): void
    {
        $this->loop = null;
        $this->removeDirectory($this->tmpDir);
    }

    // -------------------------------------------------------------------------
    // 1. The drain signal: terminateAll() reaches a cooperative worker, and
    //    the worker's farewell proves the TERM rung (not the KILL rung) ended
    //    it.
    // -------------------------------------------------------------------------

    public function testTerminateAllDrainsACooperativeWorkerThatAnswersItsSeatBeforeDying(): void
    {
        $pool = new WorkerFork();
        [$near, $far] = $this->pair();

        // An in-flight connection: the handler never finishes on its own, so
        // only the pool's drain can end this worker. The announce is
        // once-only because the pool re-calls the handler on every select
        // expiry — a repeat would land on the same socket as the farewell
        // and blur the byte read below.
        $announced = false;
        $spawned = $pool->fork(static function ($client) use (&$announced): bool {
            if (!$announced) {
                $announced = true;
                \fwrite($client, 'ALIVE ' . \getmypid() . "\n");
                \fflush($client);
            }

            return true;
        }, $far);
        $this->assertTrue($spawned, 'a free pool must take the seat');
        \fclose($far);

        $announced = $this->readLine($near);
        $this->assertMatchesRegularExpression('/^ALIVE \d+\n$/', $announced, 'the worker must announce itself');
        $pid = (int) \substr($announced, 6);
        $this->assertSame(1, $pool->live(), 'the in-flight seat is a live worker before the shutdown');

        $started = \microtime(true);
        $pool->terminateAll();
        $elapsed = \microtime(true) - $started;

        $farewell = $this->readAll($near);
        \fclose($near);

        $this->assertStringStartsWith(
            'HTTP/1.1 503 Service Unavailable',
            $farewell,
            'the drain signal must run the worker\'s handler, which answers the seat it owns — a worker cleared by KILL leaves a bare EOF and the client cannot tell shutdown from a hang'
        );
        $this->assertSame(0, $pool->live(), 'the drained worker leaves the pool');
        $this->assertLessThan(
            WorkerFork::TERM_GRACE_SECONDS,
            $elapsed,
            'a cooperative worker dies on the TERM rung, well inside the grace; waiting the grace out means the drain signal never landed and the KILL rung did the work'
        );
        $this->assertNull($this->processState($pid), 'the drain accounts for the child: it is gone, not merely deregistered');
        $this->assertSame(1, $pool->totalSpawned(), 'the drain ends the seat without erasing the pool\'s history');

        // The empty-pool early return: a second drain has nothing to signal
        // and must not throw, hang, or resurrect a seat.
        $again = \microtime(true);
        $pool->terminateAll();
        $this->assertSame(0, $pool->live());
        $this->assertLessThan(0.5, \microtime(true) - $again, 'terminateAll on a drained pool returns at once');
    }

    // -------------------------------------------------------------------------
    // 2. One drain, both rungs: a mixed pool (cooperative + TERM-deaf) ends
    //    completely, and the two seats differ exactly where the ladder says
    //    they should.
    // -------------------------------------------------------------------------

    public function testTerminateAllClearsAMixedPoolAcrossBothRungsOfTheLadder(): void
    {
        $pool = new WorkerFork();
        [$nearA, $farA] = $this->pair();
        [$nearB, $farB] = $this->pair();

        // Both announces are once-only: the pool re-calls a handler on every
        // 1 s select expiry, and the deaf seat lives through the whole TERM
        // grace — a repeat write would blur the per-rung byte reads below.
        $saidA = false;
        $saidB = false;
        $this->assertTrue($pool->fork(static function ($client) use (&$saidA): bool {
            if (!$saidA) {
                $saidA = true;
                \fwrite($client, 'ALIVE ' . \getmypid() . "\n");
                \fflush($client);
            }

            return true;
        }, $farA));
        \fclose($farA);

        // The deaf seat re-arms SIGTERM over the pool's handler: only the
        // KILL rung can end it, which is the ladder's whole reason to exist.
        $this->assertTrue($pool->fork(static function ($client) use (&$saidB): bool {
            \pcntl_signal(\SIGTERM, \SIG_IGN);
            if (!$saidB) {
                $saidB = true;
                \fwrite($client, 'DEAF ' . \getmypid() . "\n");
                \fflush($client);
            }

            return true;
        }, $farB));
        \fclose($farB);

        $pidA = (int) \substr($this->readLine($nearA), 6);
        $pidB = (int) \substr($this->readLine($nearB), 5);
        $this->assertSame(2, $pool->live(), 'both seats occupy the pool before the drain');

        $pool->terminateAll();

        $this->assertSame(0, $pool->live(), 'one drain clears the whole pool, both rungs');
        $this->assertNull($this->processState($pidA), 'the cooperative worker is dead');
        $this->assertNull($this->processState($pidB), 'the TERM-deaf worker is dead, not merely deregistered');

        $this->assertStringStartsWith(
            'HTTP/1.1 503 Service Unavailable',
            $this->readAll($nearA),
            'the rung that ran the handler answered its seat'
        );
        $this->assertSame(
            '',
            $this->readAll($nearB),
            'the KILL rung answers nothing — a farewell here would mean the deaf worker was not deaf after all'
        );
        \fclose($nearA);
        \fclose($nearB);
    }

    // -------------------------------------------------------------------------
    // 3. The listener's graceful order: stop accepting, THEN drain.
    // -------------------------------------------------------------------------

    /**
     * Structural half of the order law. `stop()` must retire the listen
     * socket before it calls terminateAll(): with the socket still answering
     * during the drain, every connection that arrives inside the TERM grace
     * forks a fresh worker into a shutdown already in progress, and the
     * supervisor's one orderly end quietly leaks a seat. Behaviour alone
     * cannot discriminate the two orderings (both end with the socket
     * closed), so the sequence is pinned where it is written.
     */
    public function testStopRetiresTheListenSocketBeforeItDrainsThePool(): void
    {
        $file = (new \ReflectionClass(HttpListener::class))->getFileName();
        $this->assertIsString($file, 'the listener must resolve to a source file');

        $body = $this->functionBody((string) $file, 'stop');
        $this->assertIsString($body, 'HttpListener::stop() must exist to be ordered');

        $unwatch = \strpos($body, 'removeReadStream($this->serverStream)');
        $close = \strpos($body, 'fclose($this->serverStream)');
        $drain = \strpos($body, 'terminateAll()');

        $this->assertIsInt($unwatch, 'the listener stops watching its accept socket somewhere in stop()');
        $this->assertIsInt($close, 'the listener closes its accept socket somewhere in stop()');
        $this->assertIsInt($drain, 'stop() must reach the pool drain');
        $this->assertLessThan($drain, $unwatch, 'stop accepting BEFORE the drain');
        $this->assertLessThan($drain, $close, 'the listen socket is gone BEFORE the drain');
    }

    public function testStopEndsTheInFlightSeatAndLeavesThePortRefusingNewcomers(): void
    {
        $pool = new WorkerFork();
        $loop = new StreamSelectLoop();
        $this->loop = $loop;
        $listener = new HttpListener($this->makeServer(), '127.0.0.1', 0, $loop, workers: $pool);
        $listener->start();
        $address = (string) $listener->listenAddress();

        // One in-flight seat: connected, silent, owned by a worker.
        $seat = @\stream_socket_client('tcp://' . $address, $errno, $errstr, 2.0);
        $this->assertIsResource($seat, "connect {$address}: {$errstr}");
        $this->runLoopFor(0.4);
        $this->assertSame(1, $pool->live(), 'the silent seat is a live worker before the shutdown');

        $listener->stop();

        $this->assertNull($listener->listenAddress(), 'the bound address is retired');
        $this->assertSame(0, $pool->live(), 'stop() drains the pool it was handed');
        $this->assertSame(0, $listener->activeConnectionCount(), 'no seat survives the shutdown');

        \stream_set_blocking($seat, false);
        $answered = $this->readAll($seat);
        \fclose($seat);
        $this->assertStringStartsWith(
            'HTTP/1.1 503 Service Unavailable',
            $answered,
            'the seat the shutdown ended is answered, not dropped mid-stream'
        );

        // Nothing is listening any more: a newcomer is refused at the socket,
        // so it can never fork a worker into a finished shutdown.
        $late = @\stream_socket_client('tcp://' . $address, $lateErrno, $lateErrstr, 1.0);
        $this->assertFalse($late, 'a post-shutdown connection must be refused, not served: ' . $lateErrstr);

        // Idempotent: the second stop() sees no socket and does nothing.
        $listener->stop();
        $this->assertSame(0, $pool->live(), 'a repeated stop() neither resurrects nor stalls the pool');
    }

    /**
     * Structural pin on the drain itself, so the ladder's first rung cannot
     * vanish quietly. The cooperative legs above already reddened under a
     * mutation that deletes the `posix_kill($pid, SIGTERM)` loop from
     * terminateAll() (measured: the farewell disappeared and the elapsed
     * ceiling tripped), but that evidence lives in a scratch worktree, not
     * in the suite — a later refactor that drops the rung leaves this
     * byte-order pin as the in-tree witness, and it is the only place the
     * TERM rung's position (inside the grace window, before the KILL rung)
     * is asserted.
     */
    public function testTerminateAllSendsTheDrainSignalBeforeItEscalatesToKill(): void
    {
        $file = (new \ReflectionClass(WorkerFork::class))->getFileName();
        $this->assertIsString($file, 'the pool must resolve to a source file');

        $body = $this->functionBody((string) $file, 'terminateAll');
        $this->assertIsString($body, 'WorkerFork::terminateAll() must exist to be pinned');

        $term = \strpos($body, '@\\posix_kill($pid, \\SIGTERM)');
        $kill = \strpos($body, '@\\posix_kill($pid, \\SIGKILL)');

        $this->assertIsInt($term, 'the TERM rung vanished from terminateAll(): a drain that never signals leaves cooperative workers to the KILL rung, and their clients to a bare EOF');
        $this->assertIsInt($kill, 'the KILL rung vanished from terminateAll(): a TERM-deaf worker would then live forever');
        $this->assertLessThan($kill, $term, 'the drain signal precedes the escalation');
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function makeServer(): Server
    {
        \file_put_contents(
            $this->tmpDir . '/config.yaml',
            "name: \"Shutdown\"\ngit: { max_timeout: 1, allow_anonymous_read: true }\n"
        );

        return new Server(Config::load($this->tmpDir . '/config.yaml'));
    }

    /** @return array{0: resource, 1: resource} */
    private function pair(): array
    {
        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);

        return $pair;
    }

    /**
     * One newline-terminated line, bounded. Never blocking: a leg that loses
     * its worker must fail an assertion, not stall the suite.
     *
     * @param resource $stream
     */
    private function readLine($stream): string
    {
        \stream_set_blocking($stream, false);
        $got = '';
        $until = \microtime(true) + 5.0;
        while (\microtime(true) < $until && !\str_contains($got, "\n")) {
            $chunk = \fread($stream, 4096);
            if ($chunk === false || ($chunk === '' && \feof($stream))) {
                break;
            }
            $got .= $chunk;
            \usleep(10_000);
        }

        return $got;
    }

    /**
     * Everything the peer sends until it closes, bounded.
     *
     * @param resource $stream
     */
    private function readAll($stream): string
    {
        \stream_set_blocking($stream, false);
        $got = '';
        $until = \microtime(true) + 5.0;
        while (\microtime(true) < $until) {
            $chunk = \fread($stream, 8192);
            if ($chunk === false || ($chunk === '' && \feof($stream))) {
                break;
            }
            if ($chunk !== '') {
                $got .= $chunk;
            }
            \usleep(10_000);
        }

        return $got;
    }

    private function runLoopFor(float $seconds): void
    {
        $loop = $this->loop;
        $this->assertIsObject($loop);
        $loop->addTimer($seconds, static function () use ($loop): void {
            $loop->stop();
        });
        $safety = $loop->addTimer($seconds + 5.0, static function () use ($loop): void {
            $loop->stop();
        });
        $loop->run();
        $loop->cancelTimer($safety);
    }

    /** @return array{0: int, 1: float}|null the pid's state letter, or null once /proc has it not */
    private function processState(int $pid): ?string
    {
        $stat = @\file_get_contents('/proc/' . $pid . '/stat');
        if ($stat === false) {
            return null;
        }
        $close = \strrpos($stat, ')');

        return $close === false ? null : (\trim(\substr($stat, $close + 1))[0] ?? null);
    }

    /** The body of one method of the given source file, or null when absent. */
    private function functionBody(string $file, string $method): ?string
    {
        $source = \file_get_contents($file);
        $this->assertIsString($source, $file . ' must be readable');

        $matched = \preg_match(
            '/public function ' . \preg_quote($method, '/') . '\s*\(.*?\n    \}/s',
            (string) $source,
            $m
        );

        return $matched === 1 ? $m[0] : null;
    }

    private function removeDirectory(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                @\rmdir($item->getPathname());
                continue;
            }
            @\unlink($item->getPathname());
        }
        @\rmdir($dir);
    }
}
