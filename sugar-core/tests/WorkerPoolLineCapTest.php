<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use React\Promise\Deferred;
use SugarCraft\Core\WorkerPool;
use SugarCraft\Core\WorkerState;

/**
 * sugar-core-011 (STEP-05): a child that emits stdout bytes without ever
 * terminating a line must not grow the parent's read buffer without bound.
 * MAX_WORKER_LINE_BYTES caps the unterminated remainder; past the cap the
 * frame is refused by name — redacted, length + crc32 digest only — and
 * the worker takes the standard handleWorkerDeath path.
 */
final class WorkerPoolLineCapTest extends TestCase
{
    private StreamSelectLoop $loop;

    protected function setUp(): void
    {
        $this->loop = new StreamSelectLoop();
    }

    private function cap(): int
    {
        $cap = (new \ReflectionClass(WorkerPool::class))->getConstant('MAX_WORKER_LINE_BYTES');
        $this->assertIsInt($cap);

        return $cap;
    }

    public function testARemainderAtTheCapSurvivesAndOnePastItDiesByName(): void
    {
        $pool = new WorkerPool($this->loop, 1);
        $cap = $this->cap();

        $worker = new WorkerState(id: 1, process: null, stdin: null, stdout: null, stderr: null);
        $worker->currentJobId = 'job-synthetic';
        $worker->buffer = str_repeat('A', $cap);

        $workers = new \ReflectionProperty(WorkerPool::class, 'workers');
        $workers->setValue($pool, [$worker->id => $worker]);
        $pendingProp = new \ReflectionProperty(WorkerPool::class, 'pending');
        $deferred = new Deferred();
        $rejected = null;
        $deferred->promise()->catch(function (\Throwable $e) use (&$rejected): void {
            $rejected = $e;
        });
        $pendingProp->setValue($pool, ['job-synthetic' => $deferred]);

        $guard = new \ReflectionMethod(WorkerPool::class, 'guardUnterminatedLine');

        $guard->invoke($pool, $worker);
        $this->assertNull($rejected, 'exactly cap bytes is still inside the contract');
        $this->assertArrayHasKey($worker->id, $workers->getValue($pool), 'the worker stays live under the cap');

        $worker->buffer .= 'A';
        $guard->invoke($pool, $worker);

        $this->assertInstanceOf(\RuntimeException::class, $rejected, 'one byte past the cap rejects the parked job');
        $this->assertStringContainsString('worker stdout frame exceeded', $rejected->getMessage());
        $this->assertStringContainsString('digest', $rejected->getMessage(), 'the frame is identified by digest, not bytes');
        $this->assertStringNotContainsString('AAAA', $rejected->getMessage(), 'raw frame bytes stay withheld');
        $this->assertSame([], $workers->getValue($pool), 'the oversized-frame worker took the death path');
        $this->assertSame([], $pendingProp->getValue($pool), 'nothing is left pending on a dead worker');

        $pool->stop();
    }

    public function testAChildFloodingUnterminatedBytesIsRefusedAndReaped(): void
    {
        $pool = new WorkerPool($this->loop, 1);
        $cap = $this->cap();

        $rejected = null;
        // Margin past the cap so the poll that crosses the boundary cannot
        // also carry a newline: the child never terminates the line at all.
        $promise = $pool->dispatch([new WorkerPoolLineCapFloodTask($cap + 8192), 'run']);
        $promise->catch(function (\Throwable $e) use (&$rejected): void {
            $rejected = $e;
        });

        $workers = new \ReflectionProperty(WorkerPool::class, 'workers');
        $poll = new \ReflectionMethod(WorkerPool::class, 'pollWorker');

        // Drive the poll directly instead of running the loop: the 20 Hz
        // tick would need seconds to walk 8 MiB through 8 KiB reads, while
        // a tight pump moves the same bytes in milliseconds and settles
        // the refusal deterministically.
        $deadline = microtime(true) + 20.0;
        while ($rejected === null && microtime(true) < $deadline) {
            $live = $workers->getValue($pool);
            if ($live === []) {
                break;
            }
            $poll->invoke($pool, reset($live));
            if ($rejected === null) {
                usleep(200);
            }
        }

        $this->assertInstanceOf(\RuntimeException::class, $rejected, 'the flood must be refused within the deadline');
        $this->assertStringContainsString('worker stdout frame exceeded', $rejected->getMessage());
        $this->assertStringContainsString((string) $cap, $rejected->getMessage(), 'the refusal names the cap');
        $this->assertStringNotContainsString('AAAA', $rejected->getMessage());
        $this->assertSame([], $workers->getValue($pool), 'the flooding child is gone from the pool');

        $pool->stop();
    }
}
