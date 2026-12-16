<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use SugarCraft\Core\Msg\WorkerResultMsg;
use SugarCraft\Core\WorkerPool;

/**
 * Remediation tests for WorkerPool: workerId uniqueness, temp-script
 * cleanup, and unknown-function rejection.
 */
final class WorkerPoolRemediationTest extends TestCase
{
    private StreamSelectLoop $loop;

    protected function setUp(): void
    {
        $this->loop = new StreamSelectLoop();
    }

    public function testWorkerIdNotReusedAfterDeath(): void
    {
        $pool = new WorkerPool($this->loop, 1);

        // Dispatch first job — gets worker id 0.
        $promise1 = $pool->dispatch([WorkerPoolTasks::class, 'pid']);
        $id1 = $this->waitForResult($promise1);
        $this->assertSame(0, $id1->workerId);

        // Kill the worker behind the pool's back. sc-30 moved idle-death
        // discovery from the (now released when drained) 20 Hz poll to the
        // next dispatch: the pool must NOT be ticking while nothing is in
        // flight — the corpse stays parked until use, costing no CPU — and
        // the next dispatch prunes it and spawns a live replacement.
        $prop = new \ReflectionProperty(WorkerPool::class, 'workers');
        $workers = $prop->getValue($pool);
        $worker = reset($workers);
        $deadId = $worker->id;
        \proc_terminate($worker->process, 9);

        $tickProp = new \ReflectionProperty(WorkerPool::class, 'tickTimer');
        $this->assertNull($tickProp->getValue($pool), 'a drained pool does not poll (sc-30)');

        // A short spin proves nothing reaps it behind dispatch's back:
        $idleProbe = $this->loop->addTimer(0.25, function (): void {
            $this->loop->stop();
        });
        $this->loop->run();
        $this->loop->cancelTimer($idleProbe);
        $this->assertCount(1, $prop->getValue($pool), 'parked corpse survives an idle spin — discovery is at dispatch');

        // The replacement worker gets a fresh id — ids are never reused.
        $promise2 = $pool->dispatch([WorkerPoolTasks::class, 'pid']);
        $id2 = $this->waitForResult($promise2);
        $this->assertNotSame($deadId, $id2->workerId, 'prune spawned a fresh id, never reused');

        $pool->stop();
    }

    public function testWorkerTempScriptCleanedOnStop(): void
    {
        // Track the scripts THIS pool created, not a /tmp glob: any other suite
        // or worker on the host creating sc_worker_* files broke a shared count.
        // PHP caches TMPDIR, so the test cannot redirect tempnam() either.
        $pool = new WorkerPool($this->loop, 1);

        // Dispatch a job to force worker spawning.
        $promise = $pool->dispatch([WorkerPoolTasks::class, 'pid']);
        $this->waitForResult($promise);

        $workers = (new \ReflectionProperty(WorkerPool::class, 'workers'))->getValue($pool);
        $scripts = [];
        foreach ($workers as $worker) {
            if ($worker->scriptPath !== null) {
                $scripts[] = $worker->scriptPath;
            }
        }
        self::assertNotSame([], $scripts, 'the pool must have spawned a worker with a temp script');
        foreach ($scripts as $script) {
            self::assertFileExists($script);
        }

        $pool->stop();
        // After stop: every script this pool created must be gone again.
        foreach ($scripts as $script) {
            self::assertFileDoesNotExist($script, 'Temp worker scripts should be cleaned up after stop()');
        }
    }

    public function testNonCallableArrayRefusedAtTheDoor(): void
    {
        // sc-29 makes the old "unknown function name" family observable at
        // the parent instead of the pipe: PHP's own `callable|string`
        // signature refuses a [Class, 'missingMethod'] pair with a TypeError
        // before any Deferred is parked, and a plain string task throws the
        // named InvalidArgumentException (pinned in WorkerPoolTest). The
        // child keeps its is_callable/envelope guards as defense-in-depth
        // against corrupted frames, not as a user-facing contract.
        $pool = new WorkerPool($this->loop, 1);

        $this->expectException(\TypeError::class);
        try {
            $pool->dispatch([WorkerPoolTasks::class, 'thisMethodDoesNotExistAnywhere']);
        } finally {
            $pending = new \ReflectionProperty(WorkerPool::class, 'pending');
            $this->assertSame([], $pending->getValue($pool), 'a refused task parks nothing');
            $pool->stop();
        }
    }

    /**
     * Audit 2026-09-30: an ERRORED completion must still reconcile the queue. Previously
     * resolveJob() only handed the next queued job to the worker when the
     * completion carried no error, so one failing job stalled everything
     * queued behind it — nothing else pairs idle workers with queued jobs
     * (tick() only polls stdout).
     */
    public function testQueuedJobIsHandedOffAfterAnErroredCompletion(): void
    {
        $pool = new WorkerPool($this->loop, 1);

        // Job A fails inside the worker (concurrency 1, so the worker is busy).
        $pool->dispatch([WorkerPoolTasks::class, 'boom'])
            ->catch(static function (): void {
            });

        // Job B queues behind A and must run the moment A's worker frees up.
        $resolved = null;
        $pool->dispatch([WorkerPoolTasks::class, 'sapiName'])
            ->then(function (WorkerResultMsg $msg) use (&$resolved): void {
                $resolved = $msg;
                $this->loop->stop();
            })
            ->catch(function (\Throwable $e): void {
                $this->loop->stop();
                $this->fail('queued job rejected: ' . $e->getMessage());
            });

        $this->loop->addTimer(10.0, function (): void {
            $this->loop->stop();
            $this->fail('queued job stalled behind an errored completion');
        });

        $this->loop->run();

        $this->assertInstanceOf(WorkerResultMsg::class, $resolved);
        $this->assertSame('cli', $resolved->result);
        $pool->stop();
    }

    /**
     * Audit 2026-09-30: stop() must clear the started flag. Previously a later dispatch()
     * skipped start() (no tick timer re-armed) yet still spawned a worker and
     * wrote the job to its stdin — the child ran, its stdout was never polled,
     * and the promise could never settle: a resurrected pool that only looks
     * alive.
     */
    public function testDispatchAfterStopRestartsThePool(): void
    {
        $pool = new WorkerPool($this->loop, 1);
        $pool->dispatch([WorkerPoolTasks::class, 'sapiName'])->catch(static function (): void {
        });
        $pool->stop();

        $resolved = null;
        $pool->dispatch([WorkerPoolTasks::class, 'sapiName'])
            ->then(function (WorkerResultMsg $msg) use (&$resolved): void {
                $resolved = $msg;
                $this->loop->stop();
            })
            ->catch(function (\Throwable $e): void {
                $this->loop->stop();
                $this->fail('post-stop dispatch rejected: ' . $e->getMessage());
            });

        $this->loop->addTimer(10.0, function (): void {
            $this->loop->stop();
            $this->fail('post-stop dispatch never settled — the tick timer was not re-armed');
        });

        $this->loop->run();

        $this->assertInstanceOf(WorkerResultMsg::class, $resolved);
        $this->assertSame('cli', $resolved->result);
        $pool->stop();
    }

    /**
     * crush_libs.md sugar-core #1: serialize() of a Closure throws \Exception,
     * not \Error, so the old `catch (\Error)` let it escape dispatch()
     * synchronously with the job's Deferred already parked in $pending —
     * the caller got an exception instead of a promise, and the Deferred
     * could never settle. The dispatch must instead return a promise that is
     * REJECTED, leave nothing pending, and keep the (healthy) worker usable.
     */
    public function testClosureTaskRejectsInsteadOfThrowingOrLeakingPending(): void
    {
        $pool = new WorkerPool($this->loop, 1);

        $rejected = null;
        $promise = $pool->dispatch(static fn (): int => 1);
        $promise->then(
            function (): void {
                $this->fail('a closure task cannot run in a subprocess');
            },
            function (\Throwable $e) use (&$rejected): void {
                $rejected = $e;
            },
        );

        $this->assertInstanceOf(\RuntimeException::class, $rejected, 'the promise must already be rejected');
        $this->assertStringContainsString('serialization failed', $rejected->getMessage());
        $this->assertStringContainsString("Serialization of 'Closure' is not allowed", $rejected->getMessage());

        $pending = new \ReflectionProperty(WorkerPool::class, 'pending');
        $this->assertSame([], $pending->getValue($pool), 'no Deferred may be orphaned in $pending');

        // The worker never received anything — it stays alive and serves the next job.
        $next = $this->waitForResult($pool->dispatch([WorkerPoolTasks::class, 'sapiName']));
        $this->assertSame('cli', $next->result);
        $this->assertSame(0, $next->workerId, 'the same worker must be reused, not killed');

        $pool->stop();
    }

    /**
     * The same failure on a QUEUED job (handed to the worker from
     * resolveJob()) must reject that job and still drain the queue behind it.
     */
    public function testQueuedClosureTaskRejectsAndQueueKeepsDraining(): void
    {
        $pool = new WorkerPool($this->loop, 1);

        $first = $pool->dispatch([WorkerPoolTasks::class, 'sapiName']);
        $closureRejected = null;
        $pool->dispatch(static fn (): int => 2)->then(null, function (\Throwable $e) use (&$closureRejected): void {
            $closureRejected = $e;
        });
        $last = $pool->dispatch([WorkerPoolTasks::class, 'sapiName']);

        $this->waitForResult($first);
        $this->assertSame('cli', $this->waitForResult($last)->result);
        $this->assertInstanceOf(\RuntimeException::class, $closureRejected);

        $pool->stop();
    }

    /**
     * sugar-core-015: on POSIX the seed floor stays the historical '/tmp'
     * byte-for-byte, even when Windows-family vars are present in the
     * block — the old unconditional literal must not gain a Windows read
     * on the POSIX path.
     */
    public function testSeedHomeFloorKeepsThePosixTmpAnswerByteIdentical(): void
    {
        $floor = new \ReflectionMethod(WorkerPool::class, 'seedHomeFloor');
        $floor->setAccessible(true);

        self::assertSame('/tmp', $floor->invoke(null, [], false));
        self::assertSame('/tmp', $floor->invoke(null, [
            'USERPROFILE' => 'C:\\Users\\tester',
            'TEMP' => 'C:\\Temp',
        ], false), 'the POSIX floor ignores the Windows family entirely');
    }

    /**
     * sugar-core-015: under a stubbed Windows family the floor answers
     * USERPROFILE → TEMP → TMP (first non-empty wins; whitespace counts as
     * absent) and never '/tmp', which does not exist on that platform.
     * With nothing to walk, the answer is PHP's own temp dir.
     */
    public function testSeedHomeFloorWalksTheWindowsFamilyNotTmp(): void
    {
        $floor = new \ReflectionMethod(WorkerPool::class, 'seedHomeFloor');
        $floor->setAccessible(true);

        self::assertSame('C:\\Users\\tester', $floor->invoke(null, [
            'USERPROFILE' => 'C:\\Users\\tester',
            'TEMP' => 'C:\\Temp',
            'TMP' => 'C:\\Tmp',
        ], true), 'USERPROFILE wins the walk');

        self::assertSame('C:\\Temp', $floor->invoke(null, [
            'USERPROFILE' => '',
            'TEMP' => 'C:\\Temp',
            'TMP' => 'C:\\Tmp',
        ], true), 'an empty USERPROFILE falls to TEMP');

        self::assertSame('C:\\Tmp', $floor->invoke(null, [
            'USERPROFILE' => " \t",
            'TEMP' => '',
            'TMP' => 'C:\\Tmp',
        ], true), 'whitespace counts as absent; TMP is the last var walked');

        self::assertNotSame('/tmp', $floor->invoke(null, ['TEMP' => 'C:\\Temp'], true));

        self::assertSame(sys_get_temp_dir(), $floor->invoke(null, [], true),
            'with no family present the floor is PHP\'s temp dir');
    }

    /**
     * sugar-core-015 wiring pin: spawnWorker() must actually consult the
     * platform-aware floor with PHP_OS_FAMILY — a helper nothing calls is
     * the same bug renamed. Source-shape pin, house style for seams the
     * real child spawn cannot stub end-to-end.
     */
    public function testSpawnWorkerConsultsThePlatformAwareFloor(): void
    {
        $source = (string) file_get_contents(
            (new \ReflectionClass(WorkerPool::class))->getFileName(),
        );

        self::assertStringContainsString(
            'self::seedHomeFloor($env, PHP_OS_FAMILY === \'Windows\')',
            $source, 'the call site passes the live platform flag');
        self::assertStringNotContainsString(
            "\$env['HOME'] = '/tmp';",
            $source, 'the old unconditional POSIX literal is gone from the seed');
    }

    private function waitForResult(\React\Promise\PromiseInterface $promise): WorkerResultMsg
    {
        $result = null;
        $promise->then(function (WorkerResultMsg $msg) use (&$result): void {
            $result = $msg;
            $this->loop->stop();
        });
        $this->loop->addTimer(5.0, function () use (&$result): void {
            $this->fail('Test timed out');
        });
        $this->loop->run();
        $this->assertInstanceOf(WorkerResultMsg::class, $result);
        return $result;
    }
}
