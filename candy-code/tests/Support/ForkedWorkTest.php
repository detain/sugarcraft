<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Async\ChildRun;
use SugarCraft\Async\OperationCancelledException;
use SugarCraft\Async\TimeoutException;
use SugarCraft\Code\Support\ForkedWork;

/**
 * Blocking work in a child: the answer comes back, every way it can go wrong
 * ends the promise, and no child is left behind by any of them.
 *
 * @see ForkedWork
 */
final class ForkedWorkTest extends TestCase
{
    use AwaitsForkedWorkTrait;

    private string $dir;

    protected function setUp(): void
    {
        if (!ForkedWork::available()) {
            self::markTestSkipped('this PHP cannot fork');
        }
        $this->dir = sys_get_temp_dir() . '/sc_fwork_' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0o700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    public function testTheAnswerOfAnotherProcessComesBackWhole(): void
    {
        $bytes = random_bytes(200_000);

        [$value] = $this->settle(ForkedWork::run(static fn (): array => ['pid' => getmypid(), 'bytes' => $bytes, 'n' => null]));

        self::assertNotSame(getmypid(), $value['pid']);
        self::assertSame($bytes, $value['bytes']);
        self::assertNull($value['n']);
        self::assertSame(0, ForkedWork::pending());
        self::assertNotContains($value['pid'], ForkedWork::live());
    }

    public function testWorkThatThrowsRejectsWithItsMessage(): void
    {
        [, $error] = $this->settle(ForkedWork::run(static fn (): mixed => throw new \LogicException('no such thing')));

        self::assertInstanceOf(\RuntimeException::class, $error);
        self::assertSame('no such thing', $error->getMessage());
    }

    public function testAChildThatDiesRejectsInsteadOfHanging(): void
    {
        [, $error] = $this->settle(ForkedWork::run(static function (): never {
            posix_kill(posix_getpid(), \SIGKILL);
            exit(1);
        }));

        self::assertInstanceOf(\RuntimeException::class, $error);
        self::assertSame(0, ForkedWork::pending());
    }

    public function testACancelLetsTheCommandAndTheWorkCleanUpAndLeavesNoProcess(): void
    {
        $turn = CancellationSource::new();
        $promise = ForkedWork::run($this->lockHoldingWork(), $turn);
        $this->cancelOnceLocked($turn);

        [, $error] = $this->settle($promise);

        self::assertInstanceOf(OperationCancelledException::class, $error);
        self::assertFileDoesNotExist($this->dir . '/lock', 'the command got its SIGTERM and released its lock');
        self::assertFileExists($this->dir . '/unwound', 'the work ran its finally block');
        $this->assertGone('command');
        $this->assertGone('child');
    }

    public function testADeadlineEndsTheWorkTheSameWay(): void
    {
        [, $error] = $this->settle(ForkedWork::run($this->lockHoldingWork(), deadlineSeconds: 1.0));

        self::assertInstanceOf(TimeoutException::class, $error);
        self::assertFileDoesNotExist($this->dir . '/lock');
        $this->assertGone('child');
    }

    public function testAChildDeafToTheRequestIsKilled(): void
    {
        $turn = CancellationSource::new();
        $dir = $this->dir;
        $promise = ForkedWork::run(static function () use ($dir): void {
            pcntl_async_signals(false);
            file_put_contents($dir . '/child', (string) getmypid());
            $quiet = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, 0);
            touch($dir . '/lock');
            for (;;) {
                // Nobody writes to the other end: it blocks until it is killed.
                fread($quiet[0], 1);
            }
        }, $turn);
        $this->cancelOnceLocked($turn);

        [, $error] = $this->settle($promise);

        self::assertInstanceOf(OperationCancelledException::class, $error);
        $this->assertGone('child');
    }

    public function testWorkIsNeverStartedForASpentToken(): void
    {
        $turn = CancellationSource::new();
        $turn->cancel();

        [, $error] = $this->settle(ForkedWork::run(function (): void {
            touch($this->dir . '/ran');
        }, $turn));

        self::assertInstanceOf(OperationCancelledException::class, $error);
        self::assertFileDoesNotExist($this->dir . '/ran');
    }

    public function testAnAnswerWithNoReaderIsUndoneByTheChild(): void
    {
        // The parent dies without a word while the child works on.
        $this->runParent(<<<'PHP'
            ForkedWork::run(static function () use ($dir): string {
                $parent = posix_getppid();
                touch($dir . '/working');
                while (posix_getppid() === $parent) {
                    usleep(5_000);
                }
                return 'pinned';
            }, undelivered: static function (mixed $result) use ($dir): void {
                file_put_contents($dir . '/undone.tmp', $result);
                rename($dir . '/undone.tmp', $dir . '/undone');
            });
            Loop::addPeriodicTimer(0.005, static function () use ($dir): void {
                if (is_file($dir . '/working')) {
                    posix_kill(posix_getpid(), SIGKILL);
                }
            });
            Loop::run();
            PHP);

        $this->waitForFile('undone');
        self::assertSame('pinned', file_get_contents($this->dir . '/undone'));
    }

    public function testAProcessThatExitsAsksItsChildrenToStop(): void
    {
        $this->runParent(<<<'PHP'
            ForkedWork::run(static function () use ($dir): void {
                try {
                    touch($dir . '/working');
                    for (;;) {
                        usleep(5_000);
                    }
                } finally {
                    touch($dir . '/unwound');
                }
            });
            Loop::addPeriodicTimer(0.005, static function () use ($dir): void {
                if (is_file($dir . '/working')) {
                    exit(0);
                }
            });
            Loop::run();
            PHP);

        $this->waitForFile('unwound');
        self::assertFileExists($this->dir . '/unwound');
    }

    /** How a process with a child that only looks may end, and what is run before. */
    public static function endsOfAParent(): iterable
    {
        yield 'it exits' => ['exit(0);', []];
        yield 'it is killed' => ['posix_kill(posix_getpid(), SIGKILL);', []];
        yield 'it is killed, and no death signal can be asked for' => ['posix_kill(posix_getpid(), SIGKILL);', ['-d', 'ffi.enable=0']];
    }

    /**
     * The child waits as one does whose disk is gone, and hears nothing.
     *
     * @param list<string> $options
     *
     * @dataProvider endsOfAParent
     */
    public function testAChildThatOnlyLooksIsNotLeftBehind(string $end, array $options): void
    {
        $this->runParent(<<<'PHP'
            ForkedWork::run(static function () use ($dir): void {
                file_put_contents($dir . '/child.tmp', (string) getmypid());
                rename($dir . '/child.tmp', $dir . '/child');
                // Nobody writes to the other end.
                $quiet = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
                fread($quiet[0], 1);
            }, deadlineSeconds: 0.5, expendable: true);
            Loop::addPeriodicTimer(0.005, static function () use ($dir): void {
                if (is_file($dir . '/child')) {
                    __END__
                }
            });
            Loop::run();
            PHP, $end, $options);

        $pid = (int) file_get_contents($this->dir . '/child');
        self::assertGreaterThan(1, $pid);
        $this->waitUntil(static fn (): bool => !posix_kill($pid, 0));
        self::assertFalse(posix_kill($pid, 0), 'the child outlived its parent');
    }

    public function testAChildThatOnlyLooksIsKilledAtItsLimitAndSaysWhenItIsGone(): void
    {
        $dir = $this->dir;
        $gone = 0;
        $promise = ForkedWork::run(static function () use ($dir): void {
            pcntl_async_signals(false);
            file_put_contents($dir . '/child', (string) getmypid());
            $quiet = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, 0);
            fread($quiet[0], 1);
        }, deadlineSeconds: 0.2, expendable: true, reaped: function () use (&$gone): void {
            ++$gone;
            $this->assertGone('child');
        });

        [, $error] = $this->settle($promise);

        self::assertInstanceOf(TimeoutException::class, $error);
        self::assertSame(1, $gone);
        self::assertNotContains((int) file_get_contents($this->dir . '/child'), ForkedWork::live());
    }

    // ── harness ─────────────────────────────────────────────────────────

    /** Work that waits on a command holding a lock file only its SIGTERM trap removes. */
    private function lockHoldingWork(): \Closure
    {
        $dir = $this->dir;

        return static function () use ($dir): void {
            file_put_contents($dir . '/child', (string) getmypid());
            try {
                ChildRun::new(['sh', '-c', 'trap \'rm -f "$1/lock"; exit 143\' TERM; echo $$ > "$1/command"; : > "$1/lock"; while :; do sleep 0.05; done', 'sh', $dir])
                    ->withTimeout(60.0)
                    ->run();
            } finally {
                touch($dir . '/unwound');
            }
        };
    }

    private function cancelOnceLocked(CancellationSource $turn): void
    {
        $loop = \React\EventLoop\Loop::get();
        $timer = $loop->addPeriodicTimer(0.005, function () use ($turn, $loop, &$timer): void {
            if (is_file($this->dir . '/lock')) {
                $loop->cancelTimer($timer);
                $turn->cancel();
            }
        });
    }

    /**
     * @param PromiseInterface<mixed> $promise
     * @return array{0: mixed, 1: ?\Throwable}
     */
    private function settle(PromiseInterface $promise): array
    {
        $value = $error = null;
        $settled = false;
        $promise->then(
            static function (mixed $v) use (&$value, &$settled): void {
                $value = $v;
                $settled = true;
            },
            static function (\Throwable $e) use (&$error, &$settled): void {
                $error = $e;
                $settled = true;
            },
        );
        self::awaitForkedWork();
        self::assertTrue($settled, 'the promise settles by the time the child is reaped');

        return [$value, $error];
    }

    private function assertGone(string $pidFile): void
    {
        $pid = (int) file_get_contents($this->dir . '/' . $pidFile);
        self::assertGreaterThan(1, $pid);
        self::assertFalse(@posix_kill($pid, 0), $pidFile . ' ' . $pid . ' is still running');
    }

    /** @param list<string> $options for PHP */
    private function runParent(string $body, string $end = '', array $options = []): void
    {
        $script = $this->dir . '/parent.php';
        file_put_contents($script, "<?php\nrequire " . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ";\n"
            . "use React\\EventLoop\\Loop;\nuse SugarCraft\\Code\\Support\\ForkedWork;\n\$dir = " . var_export($this->dir, true) . ";\n"
            . "Loop::set(new React\\EventLoop\\StreamSelectLoop());\n" . str_replace('__END__', $end, $body));
        ChildRun::new([\PHP_BINARY, ...$options, $script])->withTimeout(30.0)->withExitGrace(0.05)->run();
    }

    private function waitForFile(string $name): void
    {
        $path = $this->dir . '/' . $name;
        $this->waitUntil(static function () use ($path): bool {
            clearstatcache();

            return is_file($path);
        });
    }

    /** @param \Closure(): bool $done */
    private function waitUntil(\Closure $done): void
    {
        $loop = Loop::get();
        $limit = $loop->addTimer(10.0, $loop->stop(...));
        $poll = $loop->addPeriodicTimer(0.005, static function () use ($done, $loop): void {
            if ($done()) {
                $loop->stop();
            }
        });
        $loop->run();
        $loop->cancelTimer($limit);
        $loop->cancelTimer($poll);
    }
}
