<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support\Directories;

use React\EventLoop\Loop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Async\LoopDeadline;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Support\ForkedWork;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Asks the disk about directories in a child process, with a time limit.
 *
 * WHY A CHILD. A network share whose server is gone does not fail, it does not
 * answer: a single `stat` below it waits for minutes, or for ever. Nothing in
 * PHP can cut that call short, so a server that asks on its own event loop
 * stands still for every client it has.
 *
 * A directory that does not answer in time is reported as
 * {@see DirectoryBrowserException::REASON_SLOW}. Its child is told to stop, but
 * one that waits for a dead share may not be able to; until it is gone, the
 * same directory is reported slow at once instead of being asked again, and
 * past {@see MAX_STUCK} such children nothing is asked.
 *
 * Where PHP cannot fork, the disk is asked right here, without a limit.
 */
final class DirectoryReads
{
    /** Seconds one question may take. */
    public const LIMIT_SECONDS = 4.0;

    /** Seconds {@see each()} waits for one of several directories before it goes on with the next. */
    public const STALL_SECONDS = 0.75;

    /** Children waiting for a disk that does not answer, before nothing more is asked. */
    public const MAX_STUCK = 24;

    /** @var array<string, int> directory => children still waiting for it, past their time */
    private static array $stuck = [];

    /** @var (\Closure(string): void)|null */
    private static ?\Closure $before = null;

    private function __construct()
    {
    }

    /**
     * What $look finds out about $path.
     *
     * @param \Closure(): mixed $look run in the child; its answer must be scalars and arrays
     * @return PromiseInterface<mixed> rejects with a {@see DirectoryBrowserException}, $look's own or a slow one
     */
    public static function one(string $path, \Closure $look, float $limitSeconds = self::LIMIT_SECONDS): PromiseInterface
    {
        if (self::isStuck($path)) {
            return reject(self::slow($path));
        }
        $deferred = new Deferred();
        $stop = new CancellationSource();
        $before = self::$before;
        $gone = ForkedWork::run(static function () use ($path, $look, $before): array {
            try {
                $before === null || $before($path);

                return [$look()];
            } catch (DirectoryBrowserException $e) {
                // An exception does not cross back as itself.
                return [null, $e->reason, $e->getMessage()];
            }
        }, $stop);
        $limit = LoopDeadline::arm(Loop::get(), $limitSeconds, static function () use ($path, $gone, $stop, $deferred): void {
            self::hold($path, $gone->catch(static fn (): mixed => null));
            $deferred->reject(self::slow($path));
            $stop->cancel();
        });
        $gone->then(
            static function (array $answer) use ($deferred): void {
                isset($answer[1])
                    ? $deferred->reject(new DirectoryBrowserException($answer[1], $answer[2]))
                    : $deferred->resolve($answer[0]);
            },
            static function (\Throwable $e) use ($deferred): void {
                $deferred->reject($e);
            },
        )->finally($limit->disarm(...));

        return $deferred->promise();
    }

    /**
     * What $look says of each of $paths, in their order, until $enough. One
     * that does not answer costs {@see STALL_SECONDS} and is left out; the
     * others beside it, likely on the same share, are then asked last. After
     * {@see LIMIT_SECONDS} the answers there are have to do.
     *
     * @param list<string> $paths
     * @param \Closure(string): mixed $look run in a child; its answer must be scalars and arrays
     * @param \Closure(array<int, mixed>): bool $enough whether these answers will do; run in the child
     * @return PromiseInterface<array<int, mixed>> by index in $paths, in ascending order
     */
    public static function each(array $paths, \Closure $look, \Closure $enough): PromiseInterface
    {
        /** @var list<int> $queue indexes still to ask */
        $queue = \array_keys(\array_filter($paths, static fn (string $path): bool => !self::isStuck($path)));
        if ($queue === []) {
            return resolve([]);
        }
        $deferred = new Deferred();
        $answers = [];
        $done = false;
        /** @var DirectoryRound|null $round */
        $round = null;
        /** @var LoopDeadline|null $limit */
        $limit = null;
        $finish = static function () use (&$done, &$answers, &$round, &$limit, $deferred): void {
            if ($done) {
                return;
            }
            $done = true;
            $limit?->disarm();
            $round?->end();
            \ksort($answers);
            $deferred->resolve($answers);
        };
        $before = self::$before;
        $ask = static function () use (&$ask, &$queue, &$answers, &$done, &$round, $finish, $paths, $look, $enough, $before): void {
            if ($queue === [] || $done) {
                $finish();

                return;
            }
            $asked = $queue;
            $so = $answers;
            $round = DirectoryRound::start(
                static function (\Closure $report) use ($asked, $so, $paths, $look, $enough, $before): void {
                    $report(null);
                    foreach ($asked as $index) {
                        $before === null || $before($paths[$index]);
                        $so[$index] = $look($paths[$index]);
                        $report([$index, $so[$index]]);
                        if ($enough($so)) {
                            return;
                        }
                    }
                },
                static function (array $answer) use (&$queue, &$answers): void {
                    [$index, $found] = $answer;
                    $answers[$index] = $found;
                    \array_shift($queue);
                },
                $finish,
                static function (PromiseInterface $gone) use (&$ask, &$queue, $paths): void {
                    $path = $paths[(int) \array_shift($queue)];
                    self::hold($path, $gone);
                    $beside = \array_filter($queue, static fn (int $index): bool => \dirname($paths[$index]) === \dirname($path));
                    $queue = [...\array_diff($queue, $beside), ...$beside];
                    $ask();
                },
            );
        };
        $limit = LoopDeadline::arm(Loop::get(), self::LIMIT_SECONDS, static function () use (&$queue, &$round, $paths, $finish): void {
            $finish();
            if ($round !== null && $queue !== []) {
                self::hold($paths[$queue[0]], $round->gone());
            }
        });
        $ask();

        return $deferred->promise();
    }

    /** Run $hook in each child before it asks about a directory, given its path: a test's directory that does not answer. */
    public static function beforeLookForTesting(?\Closure $hook): void
    {
        self::$before = $hook;
    }

    /** How many children wait past their time for a disk that does not answer. */
    public static function stuck(): int
    {
        return \array_sum(self::$stuck);
    }

    private static function isStuck(string $path): bool
    {
        return isset(self::$stuck[$path]) || self::stuck() >= self::MAX_STUCK;
    }

    /** @param PromiseInterface<mixed> $gone settles when the child waiting for $path is gone */
    private static function hold(string $path, PromiseInterface $gone): void
    {
        self::$stuck[$path] = (self::$stuck[$path] ?? 0) + 1;
        $gone->finally(static function () use ($path): void {
            if (--self::$stuck[$path] <= 0) {
                unset(self::$stuck[$path]);
            }
        });
    }

    private static function slow(string $path): DirectoryBrowserException
    {
        return new DirectoryBrowserException(DirectoryBrowserException::REASON_SLOW, Lang::t('dirs.slow', ['path' => $path]));
    }
}
