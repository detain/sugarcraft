<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\Cmd\WorkerCmd;
use SugarCraft\Core\Exception\ProgramException;
use SugarCraft\Core\Msg\ExceptionMsg;
use SugarCraft\Core\Msg\WorkerResultMsg;
use SugarCraft\Core\WorkerPool;
use SugarCraft\Core\WorkerState;

final class WorkerPoolTest extends TestCase
{
    private StreamSelectLoop $loop;

    protected function setUp(): void
    {
        $this->loop = new StreamSelectLoop();
    }

    public function testWorkerResultMsgStructure(): void
    {
        $msg = new WorkerResultMsg(result: 42, error: null, workerId: 1);
        $this->assertSame(42, $msg->result);
        $this->assertNull($msg->error);
        $this->assertSame(1, $msg->workerId);
    }

    public function testWorkerResultMsgWithError(): void
    {
        $error = new \RuntimeException('task failed');
        $msg = new WorkerResultMsg(result: null, error: $error, workerId: 2);
        $this->assertNull($msg->result);
        $this->assertSame($error, $msg->error);
        $this->assertSame(2, $msg->workerId);
    }

    public function testPoolDispatchReturnsPromise(): void
    {
        $pool = new WorkerPool($this->loop, 2);
        $promise = $pool->dispatch([WorkerPoolTasks::class, 'pi']);
        $this->assertInstanceOf(\React\Promise\PromiseInterface::class, $promise);

        // stop() rejects every unsettled job (E716). Handle that rejection
        // here: a discarded rejected promise dumps an unhandled-rejection
        // stack trace over an otherwise green suite.
        $rejected = null;
        $promise->catch(function (\Throwable $e) use (&$rejected): void {
            $rejected = $e;
        });
        $pool->stop();

        $this->assertInstanceOf(\RuntimeException::class, $rejected);
        $this->assertStringContainsString('Worker pool stopped before job 1 completed', $rejected->getMessage());
    }

    public function testPoolResolvesPromiseWithResult(): void
    {
        $pool = new WorkerPool($this->loop, 2);

        // Class callables resolve in the child through the autoloader the
        // pool hands it via argv (sc-29): the fixture class below is defined
        // in this test directory, exactly where the old string channel could
        // never reach.
        $promise = $pool->dispatch([WorkerPoolTasks::class, 'sapiName']);

        $resolved = null;
        $promise->then(function (WorkerResultMsg $msg) use (&$resolved): void {
            $resolved = $msg;
            $this->loop->stop();
        })->catch(function (\Throwable $e): void {
            $this->loop->stop();
            $this->fail('dispatch rejected: ' . $e->getMessage());
        });

        $this->loop->addTimer(10.0, function (): void {
            $this->loop->stop();
            $this->fail('Test timed out waiting for worker result');
        });

        $this->spinLoop();

        $this->assertInstanceOf(WorkerResultMsg::class, $resolved);
        $this->assertSame('cli', $resolved->result);
        $this->assertNull($resolved->error);
        $pool->stop();
    }

    public function testPoolHandlesExceptionFromTask(): void
    {
        $pool = new WorkerPool($this->loop, 2);

        // A task that throws inside the worker subprocess must round-trip
        // its RuntimeException back over the pipe as an errored result.
        $promise = $pool->dispatch([WorkerPoolTasks::class, 'boom']);

        $resolved = null;
        $promise->then(function (WorkerResultMsg $msg) use (&$resolved): void {
            $resolved = $msg;
            $this->loop->stop();
        })->catch(function (\Throwable $e) use (&$resolved): void {
            $resolved = new WorkerResultMsg(result: null, error: $e, workerId: 0);
            $this->loop->stop();
        });

        $this->spinLoop();

        $this->assertInstanceOf(WorkerResultMsg::class, $resolved);
        $this->assertNull($resolved->result);
        $this->assertInstanceOf(\RuntimeException::class, $resolved->error);
        $this->assertStringContainsString('task exploded', $resolved->error->getMessage());
        $pool->stop();
    }

    public function testPoolDefaultConcurrency(): void
    {
        $pool = new WorkerPool($this->loop);
        $this->assertSame(4, $pool->concurrency());
        $pool->stop();
    }

    public function testPoolCustomConcurrency(): void
    {
        $pool = new WorkerPool($this->loop, 8);
        $this->assertSame(8, $pool->concurrency());
        $pool->stop();

        $pool2 = new WorkerPool($this->loop, 1);
        $this->assertSame(1, $pool2->concurrency());
        $pool2->stop();
    }

    public function testPoolConcurrencyIsBounded(): void
    {
        $pool = new WorkerPool($this->loop, 2);

        // Six jobs against two workers: every result is a worker PID, so the
        // distinct-PID count proves the concurrency bound.
        $promises = [];
        for ($i = 0; $i < 6; $i++) {
            $promises[] = $pool->dispatch([WorkerPoolTasks::class, 'pid']);
        }

        $results = [];
        $expectedCount = count($promises);
        foreach ($promises as $promise) {
            $promise->then(function (WorkerResultMsg $msg) use (&$results, $expectedCount): void {
                $results[] = $msg->result;
                if (count($results) === $expectedCount) {
                    $this->loop->stop();
                }
            });
        }

        $this->loop->addTimer(10.0, function () use (&$results, $expectedCount): void {
            $this->fail('Test timed out: got ' . count($results) . ' of ' . $expectedCount . ' results');
        });

        $this->spinLoop();

        $this->assertCount(6, $results);
        foreach ($results as $pid) {
            $this->assertIsInt($pid);
            $this->assertGreaterThan(0, $pid);
        }
        $this->assertLessThanOrEqual(2, count(array_unique($results)), 'no more than 2 worker processes may exist');
        $pool->stop();
    }

    public function testWorkerCmdRunReturnsClosure(): void
    {
        $pool = new WorkerPool($this->loop, 2);
        $cmd = WorkerCmd::run($pool, [WorkerPoolTasks::class, 'pi']);
        $this->assertInstanceOf(\Closure::class, $cmd);
        $pool->stop();
    }

    public function testWorkerCmdRunReturnsAsyncCmdWhenExecuted(): void
    {
        $pool = new WorkerPool($this->loop, 2);
        $cmd = WorkerCmd::run($pool, [WorkerPoolTasks::class, 'pi']);
        $result = $cmd();
        $this->assertInstanceOf(AsyncCmd::class, $result);
        $pool->stop();
    }

    public function testWorkerCmdReturnsResultViaMsg(): void
    {
        $pool = new WorkerPool($this->loop, 2);
        $asyncCmd = WorkerCmd::run($pool, [WorkerPoolTasks::class, 'sapiName'])();

        $this->assertInstanceOf(AsyncCmd::class, $asyncCmd);

        $resolved = null;
        $asyncCmd->promise->then(function ($msg) use (&$resolved): void {
            $resolved = $msg;
            $this->loop->stop();
        });

        $this->loop->addTimer(5.0, function () use ($pool): void {
            $pool->stop();
            $this->fail('Test timed out');
        });

        $this->spinLoop();

        $this->assertInstanceOf(WorkerResultMsg::class, $resolved);
        $this->assertSame('cli', $resolved->result);
        $pool->stop();
    }

    public function testWorkerStateProperties(): void
    {
        $state = new WorkerState(
            id: 5,
            process: null,
            stdin: null,
            stdout: null,
            stderr: null,
        );

        $this->assertSame(5, $state->id);
        $this->assertTrue($state->idle);
        $this->assertNull($state->currentJobId);
        $this->assertSame('', $state->buffer);
    }

    public function testStringTaskRefusedByName(): void
    {
        // sc-29: the global-function channel is removed. A string task throws
        // a named InvalidArgumentException synchronously at dispatch — no
        // promise is created, nothing is parked, no child is contacted.
        $pool = new WorkerPool($this->loop, 1);
        try {
            $pool->dispatch('strlen');
            $this->fail('string dispatch must throw');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('string worker task', $e->getMessage());
            $this->assertStringContainsString('strlen', $e->getMessage());
        }
        $pending = new \ReflectionProperty(WorkerPool::class, 'pending');
        $this->assertSame([], $pending->getValue($pool), 'refused dispatch parks nothing');
        $pool->stop();
    }

    public function testChildSeesMergedEnvironment(): void
    {
        $parentPath = getenv('PATH');
        if ($parentPath === false || $parentPath === '') {
            $this->markTestSkipped('no PATH in the parent environment to merge');
        }

        $pool = new WorkerPool($this->loop, 1);
        $promise = $pool->dispatch([WorkerPoolTasks::class, 'childPath']);

        $resolved = null;
        $promise->then(function (WorkerResultMsg $msg) use (&$resolved): void {
            $resolved = $msg;
            $this->loop->stop();
        })->catch(function (\Throwable $e): void {
            $this->loop->stop();
            $this->fail('dispatch rejected: ' . $e->getMessage());
        });
        $this->loop->addTimer(10.0, function (): void {
            $this->loop->stop();
            $this->fail('test timed out waiting for the env probe');
        });
        $this->spinLoop();

        $this->assertInstanceOf(WorkerResultMsg::class, $resolved);
        $this->assertSame($parentPath, $resolved->result, 'child PATH must be the merged parent environment');
        $pool->stop();
    }

    public function testLibraryExceptionRoundTripsRealClass(): void
    {
        // The response allow-list names sugar-core's own exception classes.
        // sc-29 proves BOTH arms: a thrown library exception rejects the
        // promise as the REAL class, and a returned exception VALUE
        // re-materialises as the real class inside the resolved message —
        // in either case never as __PHP_Incomplete_Class.
        $pool = new WorkerPool($this->loop, 1);
        $rejected = null;
        $pool->dispatch([WorkerPoolTasks::class, 'throwProgramException'])
            ->then(null, function (\Throwable $e) use (&$rejected): void {
                $rejected = $e;
                $this->loop->stop();
            });
        $this->loop->addTimer(10.0, function (): void {
            $this->loop->stop();
            $this->fail('test timed out waiting for the thrower');
        });
        $this->spinLoop();

        $this->assertInstanceOf(ProgramException::class, $rejected);
        $this->assertStringContainsString('worker-side program failure', $rejected->getMessage());

        $resolved = null;
        $pool->dispatch([WorkerPoolTasks::class, 'programException'])
            ->then(function (WorkerResultMsg $msg) use (&$resolved): void {
                $resolved = $msg;
                $this->loop->stop();
            });
        $this->loop->addTimer(10.0, function (): void {
            $this->loop->stop();
            $this->fail('test timed out waiting for the value');
        });
        $this->spinLoop();

        $this->assertInstanceOf(WorkerResultMsg::class, $resolved);
        $this->assertInstanceOf(ProgramException::class, $resolved->result);
        $this->assertSame(ProgramException::class, get_class($resolved->result));
        $pool->stop();
    }

    public function testInvokableObjectTask(): void
    {
        // An invokable object is a serializable callable (no closure inside):
        // the envelope carries its class in the allow-list and the child
        // reconstructs it from the autoloader.
        $pool = new WorkerPool($this->loop, 1);
        $promise = $pool->dispatch(new WorkerPoolTasks());

        $resolved = null;
        $promise->then(function (WorkerResultMsg $msg) use (&$resolved): void {
            $resolved = $msg;
            $this->loop->stop();
        })->catch(function (\Throwable $e): void {
            $this->loop->stop();
            $this->fail('dispatch rejected: ' . $e->getMessage());
        });
        $this->loop->addTimer(10.0, function (): void {
            $this->loop->stop();
            $this->fail('test timed out waiting for the invokable probe');
        });
        $this->spinLoop();

        $this->assertInstanceOf(WorkerResultMsg::class, $resolved);
        $this->assertSame('invoked', $resolved->result);
        $pool->stop();
    }

    public function testMalformedResponseRedactsBytes(): void
    {
        // sc-29: garbage on a worker's stdout must reject the parked job with
        // a size+digest message, never with the raw frame bytes.
        $pool = new WorkerPool($this->loop, 1);
        $rejected = null;
        $pool->dispatch([WorkerPoolTasks::class, 'pi'])
            ->then(null, function (\Throwable $e) use (&$rejected): void {
                $rejected = $e;
            });

        $workersProp = new \ReflectionProperty(WorkerPool::class, 'workers');
        $workers = $workersProp->getValue($pool);
        $worker = reset($workers);

        $handle = new \ReflectionMethod(WorkerPool::class, 'handleWorkerLine');
        $junk = 'xxNOT-A-SERIALIZED-FRAME-9f3a!';
        $handle->invoke($pool, $worker, $junk);

        $this->assertInstanceOf(\RuntimeException::class, $rejected, 'malformed line rejects the parked job');
        $this->assertStringContainsString('malformed worker response', $rejected->getMessage());
        $this->assertStringContainsString((string) strlen($junk), $rejected->getMessage(), 'frame length is disclosed');
        $this->assertStringNotContainsString('NOT-A-SERIALIZED-FRAME', $rejected->getMessage(), 'raw bytes are withheld');
        $pool->stop();
    }

    public function testLargePayloadRoundTripsThroughTheDrainLoop(): void
    {
        // sc-30 functional leg: a serialized task larger than the ~64 KiB
        // kernel pipe must drain cooperatively (partial writes + poll) and
        // still round-trip exactly.
        $pool = new WorkerPool($this->loop, 1);
        $task = new WorkerPoolTasks();
        $task->blob = str_repeat('A', 200_000);

        $resolved = null;
        $pool->dispatch($task)
            ->then(function (WorkerResultMsg $msg) use (&$resolved): void {
                $resolved = $msg;
                $this->loop->stop();
            }, function (\Throwable $e): void {
                $this->loop->stop();
                $this->fail('large dispatch rejected: ' . $e->getMessage());
            });
        $this->loop->addTimer(20.0, function (): void {
            $this->loop->stop();
            $this->fail('large payload never drained');
        });
        $this->spinLoop();

        $this->assertInstanceOf(WorkerResultMsg::class, $resolved);
        $this->assertSame('big:200000', $resolved->result);
        $pool->stop();
    }

    public function testWriteDeadlineRejectsADeafPipe(): void
    {
        // sc-30 deadline leg, made deterministic: the idle pooled worker's
        // stdin is swapped for the write end of a socketpair whose send
        // buffer is pinned small (SO_SNDBUF; the stream API's
        // stream_set_write_buffer refuses to shrink AF_UNIX pairs) and whose
        // read end is held but never drained. A blob payload then outruns
        // the buffer. P1-1: the queued writer leaves the rest pending, so
        // dispatch() returns at once and the loop keeps turning; the write
        // deadline (WRITE_DEADLINE_SECONDS, 10 s, + the bounded reap ladder)
        // then REJECTS the job with the named timeout. The old blocking fwrite
        // froze the whole event loop forever in exactly this situation.
        $pool = new WorkerPool($this->loop, 1);

        if (!function_exists('socket_import_stream')) {
            $pool->stop();
            $this->markTestSkipped('ext-sockets is needed to pin SO_SNDBUF on the deaf-pipe swap');
        }

        $first = null;
        $pool->dispatch([WorkerPoolTasks::class, 'pi'])
            ->then(function (WorkerResultMsg $msg) use (&$first): void {
                $first = $msg;
                $this->loop->stop();
            });
        $setupTimeout = $this->loop->addTimer(10.0, function (): void {
            $this->loop->stop();
            $this->fail('setup job timed out');
        });
        $this->spinLoop();
        $this->loop->cancelTimer($setupTimeout);
        $this->assertInstanceOf(WorkerResultMsg::class, $first);

        $workersProp = new \ReflectionProperty(WorkerPool::class, 'workers');
        $pooled = $workersProp->getValue($pool);
        $worker = reset($pooled);
        [$keep, $sink] = stream_socket_pair(\SugarCraft\Core\Tests\Support\LocalSocketPair::DOMAIN, STREAM_SOCK_STREAM, 0);
        $this->assertNotFalse(stream_set_blocking($sink, false));
        $sock = \socket_import_stream($sink);
        $this->assertNotFalse($sock);
        $this->assertTrue(\socket_set_option($sock, SOL_SOCKET, SO_SNDBUF, 8192));
        $oldStdin = $worker->stdin;
        $worker->stdin = $sink;

        $task = new WorkerPoolTasks();
        $task->blob = str_repeat('B', 400_000);

        $started = microtime(true);
        $rejected = null;
        $pool->dispatch($task)
            ->then(null, function (\Throwable $e) use (&$rejected): void {
                $rejected = $e;
                $this->loop->stop();
            });
        $this->assertLessThan(1.0, microtime(true) - $started, 'dispatch() returns without waiting on the deaf pipe');
        $this->assertNull($rejected, 'the deadline has not passed yet, so the job is not settled');
        $guard = $this->loop->addTimer(20.0, function (): void {
            $this->loop->stop();
        });
        $this->loop->run();
        $this->loop->cancelTimer($guard);
        $elapsed = microtime(true) - $started;

        $this->assertInstanceOf(\RuntimeException::class, $rejected, 'the write deadline settled the job');
        $this->assertStringContainsString('timed out', $rejected->getMessage());
        $this->assertStringContainsString('bytes handed off', $rejected->getMessage(), 'the partial progress is named');
        $this->assertGreaterThan(9.5, $elapsed, 'the deadline is actually waited out');
        $this->assertLessThan(16.0, $elapsed, 'the whole bounded path (deadline + reap ladder) completes');

        // The swap is surgical: the real child pipe was never written to by
        // this job; closeWorker took the sink and proc_close reclaims the
        // real stdin (it closes whatever pipes are still open), so an
        // explicit close here is a courtesy guarded by liveness.
        if (is_resource($oldStdin)) {
            fclose($oldStdin);
        }
        fclose($keep);
        $pool->stop();
    }

    public function testWriteDeadlineSparesAChildThatKeepsDraining(): void
    {
        // The write deadline is a stall window, not a budget for the whole
        // payload: a child that keeps taking bytes is never declared dead
        // for the payload's size. The swapped pipe is drained slowly (2 KiB
        // every 250 ms), so the job is still in flight past the first
        // WRITE_DEADLINE_SECONDS window. The old total-wall-clock deadline
        // rejected it at exactly that boundary.
        $pool = new WorkerPool($this->loop, 1);

        if (!function_exists('socket_import_stream')) {
            $pool->stop();
            $this->markTestSkipped('ext-sockets is needed to pin SO_SNDBUF on the slow-pipe swap');
        }

        $first = null;
        $pool->dispatch([WorkerPoolTasks::class, 'pi'])
            ->then(function (WorkerResultMsg $msg) use (&$first): void {
                $first = $msg;
                $this->loop->stop();
            });
        $setupTimeout = $this->loop->addTimer(10.0, function (): void {
            $this->loop->stop();
            $this->fail('setup job timed out');
        });
        $this->spinLoop();
        $this->loop->cancelTimer($setupTimeout);
        $this->assertInstanceOf(WorkerResultMsg::class, $first);

        $workersProp = new \ReflectionProperty(WorkerPool::class, 'workers');
        $pooled = $workersProp->getValue($pool);
        $worker = reset($pooled);
        [$keep, $sink] = stream_socket_pair(\SugarCraft\Core\Tests\Support\LocalSocketPair::DOMAIN, STREAM_SOCK_STREAM, 0);
        $this->assertNotFalse(stream_set_blocking($sink, false));
        $this->assertNotFalse(stream_set_blocking($keep, false));
        $sock = \socket_import_stream($sink);
        $this->assertNotFalse($sock);
        $this->assertTrue(\socket_set_option($sock, SOL_SOCKET, SO_SNDBUF, 8192));
        $oldStdin = $worker->stdin;
        $worker->stdin = $sink;

        $drained = 0;
        $drain = $this->loop->addPeriodicTimer(0.25, function () use ($keep, &$drained): void {
            $chunk = @fread($keep, 2048);
            if (is_string($chunk)) {
                $drained += strlen($chunk);
            }
        });

        $task = new WorkerPoolTasks();
        $task->blob = str_repeat('B', 400_000);

        $started = microtime(true);
        $rejected = null;
        $pool->dispatch($task)
            ->then(null, function (\Throwable $e) use (&$rejected): void {
                $rejected = $e;
            });
        $stop = $this->loop->addTimer(11.0, function (): void {
            $this->loop->stop();
        });
        $this->spinLoop();
        $elapsed = microtime(true) - $started;
        $this->loop->cancelTimer($stop);
        $this->loop->cancelTimer($drain);

        $this->assertGreaterThan(10.5, $elapsed, 'the first stall window expired while the child was still draining');
        $this->assertGreaterThan(0, $drained, 'the child took bytes throughout the window');
        $this->assertNull($rejected, 'a child that keeps taking bytes is not declared dead at the window boundary');

        $pool->stop();
        if (is_resource($oldStdin)) {
            fclose($oldStdin);
        }
        fclose($keep);
    }

    public function testPollTimerReleasedWhenPoolDrains(): void
    {
        // sc-30: the 20 Hz poll exists only while work is in flight. An idle
        // created-but-unused pool, and a fully drained one, must carry NO
        // periodic timer — a host that never calls stop() no longer leaks a
        // perpetual 20 Hz wake.
        $pool = new WorkerPool($this->loop, 1);
        $timerProp = new \ReflectionProperty(WorkerPool::class, 'tickTimer');
        $this->assertNull($timerProp->getValue($pool), 'construction arms nothing');

        $resolved = null;
        $pool->dispatch([WorkerPoolTasks::class, 'pi'])
            ->then(function (WorkerResultMsg $msg) use (&$resolved): void {
                $resolved = $msg;
                $this->loop->stop();
            });
        $this->loop->addTimer(10.0, function (): void {
            $this->loop->stop();
            $this->fail('timed out waiting for pi');
        });
        $this->spinLoop();

        $this->assertInstanceOf(WorkerResultMsg::class, $resolved);
        $this->assertNull($timerProp->getValue($pool), 'a drained pool releases the poll timer');

        // And it comes back for the next job, then stop() clears everything.
        $pool->dispatch([WorkerPoolTasks::class, 'pi'])->then(null, static function (): void {
        });
        $this->assertNotNull($timerProp->getValue($pool), 'dispatch re-arms the poll');
        $pool->stop();
        $this->assertNull($timerProp->getValue($pool), 'stop leaves no timer behind');
    }

    public function testChildStderrTailSurfacedOnDeath(): void
    {
        // sc-30: a child that writes diagnosis text to stderr and dies must
        // surface that text in the rejection — the old pool drained stderr
        // into the bit bucket and reported only 'died unexpectedly'.
        $pool = new WorkerPool($this->loop, 1);
        $rejected = null;
        $pool->dispatch([WorkerPoolTasks::class, 'noisyDeath'])
            ->then(null, function (\Throwable $e) use (&$rejected): void {
                $rejected = $e;
                $this->loop->stop();
            });
        $this->loop->addTimer(10.0, function (): void {
            $this->loop->stop();
            $this->fail('worker death was never noticed');
        });
        $this->spinLoop();

        $this->assertInstanceOf(\RuntimeException::class, $rejected);
        $this->assertStringContainsString('died unexpectedly', $rejected->getMessage());
        $this->assertStringContainsString('worker-noise-7c31', $rejected->getMessage(), 'child stderr rides into the rejection');
        $pool->stop();
    }

    public function testQueueCapRefusesAtTheDoor(): void
    {
        // sc-33 (ASYNC-RC-17): outstanding work is bounded visibly. Cap 2:
        // first dispatch takes the in-flight slot, second fills the queue,
        // third is refused synchronously with the named message.
        $pool = new WorkerPool($this->loop, 1, 2);
        $parked = [];
        $pool->dispatch([WorkerPoolTasks::class, 'pi'])->then(null, function (\Throwable $e) use (&$parked): void {
            $parked[] = $e;
        });
        $pool->dispatch([WorkerPoolTasks::class, 'pi'])->then(null, function (\Throwable $e) use (&$parked): void {
            $parked[] = $e;
        });

        try {
            $pool->dispatch([WorkerPoolTasks::class, 'pi']);
            $this->fail('the third dispatch must be refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('outstanding-job cap', $e->getMessage());
        }

        $pool->stop();
        $this->assertCount(2, $parked, 'stop() settles the two parked jobs loudly; the refused one never existed');
        $pool2 = new WorkerPool($this->loop, 1, 0);
        $uncapped = $pool2->dispatch([WorkerPoolTasks::class, 'pi']);
        $uncapped->then(null, static function (): void {
        });
        $this->assertInstanceOf(\React\Promise\PromiseInterface::class, $uncapped);
        $pool2->stop();
        try {
            new WorkerPool($this->loop, 1, -5);
            $this->fail('a negative cap must fail fast');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('must be 0 (unbounded) or positive', $e->getMessage());
        }
    }

    public function testIncompleteResultRejectedByName(): void
    {
        // sc-33: a task returning an instance of a class the response
        // allow-list does not name must reject with the named
        // incomplete-result error — never resolve to a half-object.
        $pool = new WorkerPool($this->loop, 1);
        $outcome = ['rejected' => null, 'resolved' => null];
        $pool->dispatch([WorkerPoolTasks::class, 'privateObject'])
            ->then(
                function (WorkerResultMsg $msg) use (&$outcome): void {
                    $outcome['resolved'] = $msg;
                    $this->loop->stop();
                },
                function (\Throwable $e) use (&$outcome): void {
                    $outcome['rejected'] = $e;
                    $this->loop->stop();
                },
            );
        $this->loop->addTimer(10.0, function (): void {
            $this->loop->stop();
            $this->fail('incomplete-result probe never settled');
        });
        $this->spinLoop();

        $this->assertInstanceOf(\RuntimeException::class, $outcome['rejected']);
        $this->assertStringContainsString('disallowed class instance', $outcome['rejected']->getMessage());
        $this->assertNull($outcome['resolved'], 'an incomplete result must never resolve');
        $pool->stop();
    }

    public function testResultTextContainingTheMarkerNameStillResolves(): void
    {
        // sc-33 false-positive guard: the rejection is an INSTANCE check,
        // not a substring ban — a legitimate task result that merely MENTIONS
        // the class name crosses untouched.
        $pool = new WorkerPool($this->loop, 1);
        $resolved = null;
        $pool->dispatch([WorkerPoolTasks::class, 'markerText'])
            ->then(function (WorkerResultMsg $msg) use (&$resolved): void {
                $resolved = $msg;
                $this->loop->stop();
            }, function (\Throwable $e): void {
                $this->loop->stop();
                $this->fail('marker-looking TEXT was rejected: ' . $e->getMessage());
            });
        $this->loop->addTimer(10.0, function (): void {
            $this->loop->stop();
            $this->fail('marker-text probe never settled');
        });
        $this->spinLoop();

        $this->assertInstanceOf(WorkerResultMsg::class, $resolved);
        $this->assertStringContainsString('__PHP_Incomplete_Class', $resolved->result);
        $pool->stop();
    }

    public function testStopSettlesParkedJobsWithoutNesting(): void
    {
        // sc-33 (ASYNC-RC-15) contract surface: one death/refill pass settles
        // every parked job exactly once — no recursive cascade, no job left
        // unsettled. stop() is the deterministic form of that drain.
        $pool = new WorkerPool($this->loop, 1);
        $settled = [];
        $capture = function (\Throwable $e) use (&$settled): void {
            $settled[] = $e->getMessage();
        };
        for ($i = 0; $i < 4; $i++) {
            $pool->dispatch([WorkerPoolTasks::class, 'pi'])->then(null, $capture);
        }
        $pool->stop();

        $this->assertCount(4, $settled, 'every parked job settled exactly once');
        foreach ($settled as $index => $message) {
            $this->assertStringContainsString('stopped before job ' . ($index + 1) . ' completed', $message);
        }
    }

    public function testWorkerCmdUsesExactlyOneChannelPerOutcome(): void
    {
        // sc-33 (finding sugar-core-032 first leg): the Cmd surface must
        // deliver success as WorkerResultMsg and failure as ExceptionMsg —
        // never both channels for one outcome.
        $pool = new WorkerPool($this->loop, 1);

        $failed = null;
        WorkerCmd::run($pool, [WorkerPoolTasks::class, 'boom'])()
            ->promise
            ->then(function ($msg) use (&$failed): void {
                $failed = $msg;
                $this->loop->stop();
            });
        $this->loop->addTimer(10.0, function (): void {
            $this->loop->stop();
            $this->fail('boom arm never settled');
        });
        $this->spinLoop();
        $this->assertInstanceOf(ExceptionMsg::class, $failed, 'a worker failure is ExceptionMsg, not a result-with-error');
        $this->assertStringContainsString('task exploded', $failed->exception->getMessage());

        $ok = null;
        WorkerCmd::run($pool, [WorkerPoolTasks::class, 'sapiName'])()
            ->promise
            ->then(function ($msg) use (&$ok): void {
                $ok = $msg;
                $this->loop->stop();
            });
        $this->loop->addTimer(10.0, function (): void {
            $this->loop->stop();
            $this->fail('success arm never settled');
        });
        $this->spinLoop();
        $this->assertInstanceOf(WorkerResultMsg::class, $ok);
        $this->assertNull($ok->error);
        $this->assertSame('cli', $ok->result);
        $pool->stop();
    }

    /**
     * sc-31 (sugar-core-012): the stats leg of the suite — internal
     * bookkeeping must match what the ledger actually saw. Six jobs
     * dispatched against a two-slot pool is two workers and six unique
     * monotonic job ids, no more, no less: every job settles exactly once,
     * pending/queue drain to empty, and the counters are never rewound or
     * over-inflated (idle workers are REUSED, so the spawn count stays at
     * the concurrency ceiling — sc-30's pruning contract keeps it honest).
     */
    public function testLedgerCountersMatchLedgeredOperations(): void
    {
        $pool = new WorkerPool($this->loop, 2);
        $settled = 0;
        $seen = [];

        for ($i = 0; $i < 6; $i++) {
            $pool->dispatch([WorkerPoolTasks::class, 'pi'])
                ->then(function (WorkerResultMsg $msg) use (&$settled, &$seen): void {
                    $settled++;
                    $seen[$msg->workerId] = true;
                    if ($settled === 6) {
                        $this->loop->stop();
                    }
                })
                ->catch(function (\Throwable $e): void {
                    $this->loop->stop();
                    $this->fail('ledger job rejected: ' . $e->getMessage());
                });
        }

        $this->loop->addTimer(20.0, function (): void {
            $this->loop->stop();
            $this->fail('ledger drain timed out');
        });
        $this->spinLoop();

        $jobCounter = (new \ReflectionProperty(WorkerPool::class, 'jobCounter'))->getValue($pool);
        $workerCounter = (new \ReflectionProperty(WorkerPool::class, 'workerCounter'))->getValue($pool);
        $pending = (new \ReflectionProperty(WorkerPool::class, 'pending'))->getValue($pool);
        $queue = (new \ReflectionProperty(WorkerPool::class, 'queue'))->getValue($pool);
        $workers = (new \ReflectionProperty(WorkerPool::class, 'workers'))->getValue($pool);

        $this->assertSame(6, $settled, 'every dispatched job settles exactly once');
        $this->assertSame(6, $jobCounter, 'job ids are one monotonic counter: 6 jobs, 6 ids');
        $this->assertSame(2, $workerCounter, 'two slots serve six jobs: workers are reused, never re-spawned per job');
        $this->assertSame([], $pending, 'a drained pool holds no deferred');
        $this->assertSame([], $queue, 'a drained pool holds no queued work');
        $this->assertCount(2, $workers, 'the live worker set matches the spawn count');
        $this->assertCount(2, $seen, 'results came from the two pooled workers only');

        $pool->stop();
        $this->assertSame([], (new \ReflectionProperty(WorkerPool::class, 'workers'))->getValue($pool),
            'stop() empties the worker ledger');
    }

    /**
     * sc-31 (sugar-core-012): stop() idempotence. The first stop pays the
     * bounded reap ladder and rejects the in-flight job exactly once; a
     * second stop on the stopped pool must be a NO-OP — no second ladder
     * (that was the sc-32 serial-wait disease), no second rejection, no
     * throw. The destructor runs stop() too, so every real shutdown is
     * exactly this second call.
     */
    public function testStopIsIdempotentAndRejectsEachJobOnce(): void
    {
        $pool = new WorkerPool($this->loop, 1);
        $rejections = 0;
        $pool->dispatch([WorkerPoolTasks::class, 'pi'])
            ->then(null, function (\Throwable $e) use (&$rejections): void {
                $rejections++;
            });

        $pool->stop();
        $this->assertSame(1, $rejections, 'the unsettled job is rejected once by the first stop');

        $started = microtime(true);
        $pool->stop();
        $elapsed = microtime(true) - $started;

        $this->assertSame(1, $rejections, 'a second stop must not re-reject anything');
        $this->assertLessThan(0.5, $elapsed, 'the second stop runs no reap ladder on an empty pool');
        $this->assertSame([], (new \ReflectionProperty(WorkerPool::class, 'pending'))->getValue($pool));
    }

    private function spinLoop(): void
    {
        $this->loop->run();
    }
}
