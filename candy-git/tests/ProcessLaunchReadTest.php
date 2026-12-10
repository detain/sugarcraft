<?php

declare(strict_types=1);

namespace SugarCraft\Git\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Async\Await;
use SugarCraft\Git\Platform;
use SugarCraft\Git\Process;

/**
 * P4-6a (L3a): the loop-side read arm of Process. launchRead is the
 * asynchronous twin of run() — same six-key shape, same child tuning, same
 * spawn-failure contract — so the refresh lane can wait on the loop instead
 * of on the UI call stack.
 */
final class ProcessLaunchReadTest extends TestCase
{
    protected function setUp(): void
    {
        if (Platform::new()->isWindows()) {
            self::markTestSkipped('the POSIX launch arm is what these pins exercise; Windows resolves the polled runner');
        }
    }

    public function testACompletedChildResolvesThePinnedSixKeyShape(): void
    {
        $result = Await::until(Process::launchRead(['/bin/echo', 'ping'], 10.0), 10.0);

        self::assertSame(['stdout', 'stderr', 'exit', 'timedOut', 'interrupted', 'truncated'], array_keys($result));
        self::assertSame("ping\n", $result['stdout']);
        self::assertSame('', $result['stderr']);
        self::assertSame(0, $result['exit']);
        self::assertFalse($result['timedOut']);
        self::assertFalse($result['interrupted']);
        self::assertFalse($result['truncated']);
    }

    public function testADeadlineLandsAsTimedOutAndNeverAsAThrow(): void
    {
        // The child outlives its budget: the ladder kills it and the promise
        // resolves with the timed-out flag, exactly like run() reports one.
        $result = Await::until(Process::launchRead(['/bin/sleep', '5'], 0.05), 10.0);

        self::assertTrue($result['timedOut']);
    }

    public function testALaunchFailureRejectsWithTheSpawnFailureContract(): void
    {
        // run() THROWS its spawn failure; launchRead rejects with the same
        // RuntimeException, so Git::runAsync and the sync funnel map one
        // error class. A missing binary is the portable unspawnable argv.
        $rejected = null;
        $promise = Process::launchRead(['/definitely/not/here'], 5.0);
        $promise->then(
            static function (mixed $result) use (&$rejected): void {
                self::fail('a launch failure must not resolve; got ' . json_encode($result));
            },
            static function (\Throwable $error) use (&$rejected): void {
                $rejected = $error;
            },
        );

        self::assertInstanceOf(\RuntimeException::class, $rejected);
    }
}
