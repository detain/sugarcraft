<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use React\EventLoop\Loop;
use SugarCraft\Code\Support\Directories\DirectoryReads;
use SugarCraft\Code\Support\ForkedWork;

/**
 * For tests about work that runs in a child: {@see ForkedWork} really forks
 * while one runs (the bootstrap keeps it in this process otherwise), and
 * {@see awaitForkedWork()} runs the shared loop until every child has answered
 * and been reaped. A turn with a project root starts only once the snapshot of
 * its files is complete, so a test that submits one and then looks at the
 * backend waits here first.
 */
trait AwaitsForkedWorkTrait
{
    #[Before]
    protected function workInChildren(): void
    {
        ForkedWork::inlineForTesting(false);
    }

    #[After]
    protected function workInThisProcess(): void
    {
        // A settled turn starts a snapshot that nobody in the test waits for;
        // left alone it keeps timers and a pipe on the shared loop.
        self::awaitForkedWork();
        ForkedWork::inlineForTesting(true);
    }

    /** Until no child asks about a directory and none is waited for: they are counted in this process, for the next test as well. */
    private static function awaitDirectoryReads(): void
    {
        for ($i = 0; $i < 100 && DirectoryReads::running() > 0; ++$i) {
            self::awaitForkedWork();
        }
        self::assertSame(0, DirectoryReads::running(), 'a child that asks about a directory was left behind');
    }

    private static function awaitForkedWork(float $limitSeconds = 30.0): void
    {
        $loop = Loop::get();
        $expired = false;
        $poll = $loop->addPeriodicTimer(0.005, static function () use ($loop): void {
            if (ForkedWork::pending() === 0) {
                $loop->stop();
            }
        });
        $guard = $loop->addTimer($limitSeconds, static function () use ($loop, &$expired): void {
            $expired = true;
            $loop->stop();
        });
        if (ForkedWork::pending() > 0) {
            $loop->run();
        }
        $loop->cancelTimer($poll);
        $loop->cancelTimer($guard);
        self::assertFalse($expired, 'the forked work never finished');
    }
}
