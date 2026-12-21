<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use ReflectionMethod;
use ReflectionProperty;
use SugarCraft\Core\WorkerPool;
use SugarCraft\Core\WorkerState;

/**
 * E716 (round 82): the pool owns its children's lifetime.
 *
 * Pins the three shapes the sweep flagged: stop() must reject unsettled
 * jobs loudly (never leave a promise awaiting a dead pool), closing a
 * synthetic worker state must not unset the loop's fd-0 key (prophylaxis —
 * see the guard's note in WorkerPool::closeWorker), and a worker wedged
 * inside a task must die within the bounded grace→TERM→KILL ladder.
 */
final class WorkerPoolLifetimeTest extends TestCase
{
    private StreamSelectLoop $loop;

    /** @var list<string> temp artifacts to remove in tearDown */
    private array $scratch = [];

    protected function setUp(): void
    {
        $this->loop = new StreamSelectLoop();
    }

    protected function tearDown(): void
    {
        foreach ($this->scratch as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->scratch = [];
    }

    public function testStopRejectsEveryUnsettledJobLoudly(): void
    {
        $pool = new WorkerPool($this->loop, 1);

        $rejections = [];
        $capture = static function (\Throwable $e) use (&$rejections): void {
            $rejections[] = $e->getMessage();
        };

        // No loop run between dispatch and stop: both jobs are still pending
        // (one in flight on the just-spawned child, one queued) and neither
        // can have been polled.
        $pool->dispatch([\SugarCraft\Core\Tests\WorkerPoolTasks::class, 'sapiName'])->otherwise($capture);
        $pool->dispatch([\SugarCraft\Core\Tests\WorkerPoolTasks::class, 'sapiName'])->otherwise($capture);

        $pool->stop();

        $this->assertCount(2, $rejections, 'every pending job must settle on stop()');
        foreach ($rejections as $index => $message) {
            $this->assertStringContainsString('stopped', $message);
            $this->assertStringContainsString('job ' . ($index + 1), $message);
        }
    }

    public function testClosingASyntheticWorkerLeavesTheStdinWatcherRegistered(): void
    {
        if (!is_resource(STDIN)) {
            $this->markTestSkipped('STDIN is not a resource on this runner');
        }

        $pool = new WorkerPool($this->loop, 1);
        $this->loop->addReadStream(STDIN, static function (): void {
        });

        // The guarded cast is `removeReadStream((int) null)` → unset of key 0.
        // On stock React loops key 0 is UNREACHABLE by any live registration
        // (readStreams are keyed by PHP resource ID, which starts at 1 —
        // (int) STDIN === 1 measured), so the pre-fix unset was a silent
        // no-op, not a cut of the application's STDIN watcher. The pin keeps
        // prophylaxis honest for fd-keyed/custom-loop shapes where key 0
        // would be live. Some harnesses start PHP with fd 0 CLOSED (STDIN
        // then reopens at a higher number), so seed the key-0 slot explicitly
        // to keep this pin deterministic everywhere. The loop is never run()
        // again, so the stand-in value only needs to occupy the array key.
        $readStreams = new ReflectionProperty(StreamSelectLoop::class, 'readStreams');
        $seeded = $readStreams->getValue($this->loop);
        $seeded[0] = $seeded[(int) STDIN];
        $readStreams->setValue($this->loop, $seeded);

        // The spawn-failure path hands closeWorker() a WorkerState whose
        // stderr is null; the unguarded cast would unset key 0, an
        // unreachable slot on this loop type — the guard exists for
        // loop implementations where it is not.
        $closeWorker = new ReflectionMethod(WorkerPool::class, 'closeWorker');
        $closeWorker->invoke($pool, new WorkerState(id: 7, process: null, stdin: null, stdout: null, stderr: null));

        $after = $readStreams->getValue($this->loop);
        $this->assertIsArray($after);
        $this->assertArrayHasKey((int) STDIN, $after, 'closeWorker(synthetic) must not unregister the live pipe');
        $this->assertArrayHasKey(0, $after, 'closeWorker(synthetic) must never unregister fd 0');

        $pool->stop();
    }

    public function testWedgedWorkerDiesWithinBoundedReapLadder(): void
    {
        $budget = 40.0;
        if (trim((string) @shell_exec('command -v timeout 2>/dev/null')) === '') {
            $this->markTestSkipped('timeout(1) is required to bound the probe child');
        }

        $script = $this->writeProbeChild();

        // The child SIGSTOPs its own pool worker, calls stop(), and prints
        // the elapsed wall time. With the ladder the SIGSTOPped child is
        // KILLed after grace+TERM and the run finishes ≈2.5s; without it,
        // proc_close blocks forever and the outer timeout -s KILL turns the
        // regression into exit 137, never a hung suite (E716 leash).
        $process = proc_open(
            ['timeout', '-s', 'KILL', (string) (int) $budget, PHP_BINARY, $script],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $budget + 5.0;
        while (microtime(true) < $deadline) {
            $stdout .= (string) @fread($pipes[1], 4096);
            $stderr .= (string) @fread($pipes[2], 4096);
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            usleep(20_000);
        }

        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        if ($exit === 137 || $exit === -1) {
            $this->fail('the probe child outlived its wall-clock leash — stop() did not return: ' . $stderr);
        }
        $this->assertSame(0, $exit, 'probe child must exit cleanly: ' . $stderr);

        if (str_contains($stdout, 'SKIP')) {
            $this->markTestSkipped('probe child lacks posix_kill/SIGSTOP');
        }

        $this->assertMatchesRegularExpression('/ELAPSED \d+\.\d{3}/', $stdout);
        $elapsed = (float) explode(' ', trim(explode("\n", trim($stdout))[0]))[1];
        $this->assertGreaterThan(1.0, $elapsed, 'the grace window must actually be waited out');
        $this->assertLessThan(5.0, $elapsed, 'grace+TERM+KILL ladder must finish in bounded time');
    }

    /**
     * sugar-core-013 pin (acceptance): a self-SIGSTOPped worker's stop() is
     * bounded AND the child actually dies.
     *
     * The scenario the finding names: the pool worker sits in group-stop,
     * its pending TERM is never run, and the old ladder discarded whatever
     * allExited finally knew while stop() proc_close'd blind. The end-to-end
     * leash (timeout -s KILL) turns a regression into exit 137, never a hung
     * suite; the DEAD leg pins the class docblock's "no worker outlives the
     * pool" promise the CONT rung keeps on this kernel.
     */
    public function testSelfStoppedWorkerStopIsBoundedAndChildDies(): void
    {
        $budget = 40.0;
        if (trim((string) @shell_exec('command -v timeout 2>/dev/null')) === '') {
            $this->markTestSkipped('timeout(1) is required to bound the probe child');
        }

        $process = proc_open(
            ['timeout', '-s', 'KILL', (string) (int) $budget, PHP_BINARY, $this->writeProbeChild()],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $budget + 5.0;
        while (microtime(true) < $deadline) {
            $stdout .= (string) @fread($pipes[1], 4096);
            $stderr .= (string) @fread($pipes[2], 4096);
            if (!proc_get_status($process)['running']) {
                break;
            }
            usleep(20_000);
        }

        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        if ($exit === 137 || $exit === -1) {
            $this->fail('the probe child outlived its wall-clock leash — stop() did not return: ' . $stderr);
        }
        $this->assertSame(0, $exit, 'probe child must exit cleanly: ' . $stderr);

        if (str_contains($stdout, 'SKIP')) {
            $this->markTestSkipped('probe child lacks posix_kill/SIGSTOP');
        }

        $this->assertMatchesRegularExpression('/ELAPSED \d+\.\d{3}/', $stdout);
        $elapsed = (float) explode(' ', trim(explode("\n", trim($stdout))[0]))[1];
        $this->assertGreaterThan(1.0, $elapsed, 'the grace window must actually be waited out');
        $this->assertLessThan(5.0, $elapsed, 'grace+TERM+CONT/KILL ladder must finish in bounded time');
        $this->assertStringContainsString(
            'DEAD 0',
            $stdout,
            'the stopped worker must not outlive the pool — the SIGCONT rung puts it in reach of the KILL',
        );
    }

    /**
     * sugar-core-013 pin (propagation contract): reapAllBounded ANSWERS.
     *
     * The old signature was void and the final allExited() verdict went to
     * the floor — which is precisely how a give-up turned into a blind
     * blocking proc_close(). The method must now return true exactly when
     * the set is gone. Pinned on a self-SIGSTOPped child (the finding's
     * shape) spawned outside any pool, plus the empty-set edge. At the pre-
     * fix tip the reflection call returns null and assertTrue fails: this
     * is the discriminating arm.
     */
    public function testReapAllBoundedPropagatesTheAllExitedVerdict(): void
    {
        $pool = new WorkerPool($this->loop, 1);
        $reap = new ReflectionMethod(WorkerPool::class, 'reapAllBounded');

        // Empty set: nothing to wait for, nothing to skip.
        $this->assertTrue($reap->invoke($pool, []));

        if (DIRECTORY_SEPARATOR === '\\' || !is_executable('/bin/sh')) {
            $this->markTestSkipped('group-stop via /bin/sh is a POSIX shape');
        }

        // A child that stops itself: grace and TERM cannot reach a task in
        // TASK_STOPPED; the CONT rung wakes it into the KILL.
        $proc = proc_open(
            ['/bin/sh', '-c', 'kill -STOP $$; sleep 60'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        $this->assertIsResource($proc);
        usleep(200_000);
        $this->assertTrue(proc_get_status($proc)['running'], 'the probe must be alive (stopped) before the ladder');

        $started = microtime(true);
        $verdict = $reap->invoke($pool, [$proc]);
        $elapsed = microtime(true) - $started;

        $this->assertTrue($verdict, 'a stopped child the ladder ends must propagate allExited=true');
        $this->assertGreaterThanOrEqual(2.4, $elapsed, 'grace+TERM rungs must genuinely be waited out before CONT/KILL');
        $this->assertLessThan(5.0, $elapsed, 'the CONT-woken KILL must land inside the kill rung');
        $this->assertFalse(proc_get_status($proc)['running'], 'the child must be gone when the ladder says true');
        proc_close($proc);

        $pool->stop();
    }

    /**
     * sugar-core-013 pin (give-up arm, source shape): the false verdict must
     * gate BOTH proc_close call sites.
     *
     * The give-up return is unreachable with a real child on this kernel —
     * measured: SIGKILL lands on a group-stopped task — so the skip arm is
     * pinned the way ProgramExecCaptureTest pins the select-false retry: by
     * shape, not by staging an unreapable child.
     */
    public function testGiveUpSkipsTheBlindProcCloseAtBothCallSites(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__) . '/src/WorkerPool.php');

        $this->assertSame(
            1,
            preg_match('/private function reapAllBounded\(array \$processes\): bool/', $src),
            'the ladder must answer with the propagated allExited verdict',
        );
        $this->assertSame(
            1,
            preg_match('/return \$this->allExited\(\$processes, self::REAP_KILL_SECONDS\);/', $src),
            'the KILL rung must RETURN its verdict, not discard it',
        );
        $this->assertSame(
            1,
            preg_match('/@proc_terminate\(\$process, \\\\defined\(\'SIGCONT\'\) \? \\\\SIGCONT : self::SIGCONT\);\s*@proc_terminate\(\$process, self::SIGKILL\);/', $src),
            'the KILL rung must wake a group-stopped child with the platform-resolved SIGCONT before it kills',
        );
        $this->assertSame(
            2,
            preg_match_all('/if \(\$this->reapAllBounded\(\[?\$[a-z]+(?:->process)?\]?\)\) \{/', $src),
            'stop() and closeWorker() must both gate proc_close on the verdict',
        );
        $this->assertSame(
            0,
            preg_match('/\$this->reapAllBounded\([^)]*\);\s*(?:foreach|proc_close)/', $src),
            'no call site may keep the old blind close after the ladder',
        );
    }

    public function testStopReapsTheWholePoolOnOneSharedLadder(): void
    {
        // sc-32: the per-worker reap ladders in stop() used to run SERIALLY —
        // four children wedged inside tasks meant four full grace windows
        // (4 × 1.5 s floor, ≈6 s minimum, ~14 s worst-case). The ladders are
        // concurrent now: all stdins fall first, then one TERM→KILL ladder
        // polls the whole set, so wall time is the width of a single ladder.
        $pool = new WorkerPool($this->loop, 4);
        for ($i = 0; $i < 4; $i++) {
            $pool->dispatch([WorkerPoolTasks::class, 'wedged'])
                ->then(null, static function (): void {
                });
        }

        $started = microtime(true);
        $pool->stop();
        $elapsed = microtime(true) - $started;

        $this->assertGreaterThanOrEqual(1.4, $elapsed, 'the grace rung is genuinely waited out once');
        $this->assertLessThan(5.0, $elapsed, 'a serial per-worker ladder would floor at ~6 s; the shared ladder must not');
    }

    private function writeProbeChild(): string
    {
        $autoload = escapeshellarg(dirname(__DIR__) . '/vendor/autoload.php');
        $code = <<<'PHP'
<?php
require <AUTOLOAD>;
if (!function_exists('posix_kill') || !defined('SIGSTOP')) {
    echo "SKIP\n";
    exit(0);
}
$loop = new React\EventLoop\StreamSelectLoop();
$pool = new SugarCraft\Core\WorkerPool($loop, 1);
$pool->dispatch([SugarCraft\Core\Tests\WorkerPoolTasks::class, 'pid'])->otherwise(static function (): void {});

$workers = (new ReflectionProperty(SugarCraft\Core\WorkerPool::class, 'workers'))->getValue($pool);
$worker = reset($workers);
$status = proc_get_status($worker->process);
posix_kill($status['pid'], SIGSTOP);

$started = microtime(true);
$pool->stop();
printf("ELAPSED %.3f\n", microtime(true) - $started);
// sugar-core-013 leg: did the pool actually END the worker, or only stop
// waiting on it? posix_kill($pid, 0) answers false once the parent's
// proc_get_status() reap inside the ladder has taken the corpse.
printf("DEAD %d\n", posix_kill($status['pid'], 0) ? 1 : 0);
exit($status['pid'] > 0 ? 0 : 1);
PHP;
        $code = str_replace('<AUTOLOAD>', $autoload, $code);

        $path = tempnam(sys_get_temp_dir(), 'q7_reap_probe_');
        $this->assertIsString($path);
        $this->scratch[] = $path;
        $this->assertNotFalse(file_put_contents($path, $code));

        return $path;
    }
}
