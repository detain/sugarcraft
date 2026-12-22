<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support\Directories;

use React\EventLoop\Loop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Async\LoopDeadline;
use SugarCraft\Code\Support\ForkedWork;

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
 * {@see DirectoryBrowserException::REASON_SLOW} and its child killed, which
 * ends all but one that hangs in the kernel; until it is gone, the same
 * directory is reported slow at once instead of being asked again. No child
 * outlives this process. How many there may be is up to {@see DirectorySlots};
 * the same question asked again meanwhile gets the same answer.
 *
 * Where PHP cannot fork, the disk is asked right here, without a limit.
 */
final class DirectoryReads
{
    /** Seconds one question may take. */
    public const LIMIT_SECONDS = 4.0;

    /** Seconds {@see each()} waits for one of several directories before it goes on with the next. */
    public const STALL_SECONDS = 0.75;

    private static ?DirectorySlots $slots = null;

    /** @var array<string, PromiseInterface<mixed>> question => its answer, while it is waited for */
    private static array $asking = [];

    /** @var (\Closure(string): void)|null */
    private static ?\Closure $before = null;

    private function __construct()
    {
    }

    /**
     * What $look finds out about $path.
     *
     * @param \Closure(): mixed $look run in the child; its answer must be scalars and arrays
     * @param string $question what $look asks; the same one about the same path is asked once at a time
     * @param string $client who asks, for its share of the children
     * @return PromiseInterface<mixed> rejects with a {@see DirectoryBrowserException}: $look's own, a slow or a busy one
     */
    public static function one(string $path, \Closure $look, string $question = '', string $client = '', float $limitSeconds = self::LIMIT_SECONDS): PromiseInterface
    {
        return self::shared("one\0" . $path . "\0" . $question, static function (Deferred $deferred) use ($path, $look, $client, $limitSeconds): void {
            self::slots()->take($path, $client, static function (DirectorySlot $slot) use ($path, $look, $limitSeconds, $deferred): void {
                self::ask($slot, $path, $look, $limitSeconds, $deferred);
            }, $deferred->reject(...));
        });
    }

    /** @param Deferred<mixed> $deferred */
    private static function ask(DirectorySlot $slot, string $path, \Closure $look, float $limitSeconds, Deferred $deferred): void
    {
        $stop = new CancellationSource();
        $before = self::$before;
        $gone = ForkedWork::run(
            static function () use ($path, $look, $before): array {
                try {
                    $before === null || $before($path);

                    return [$look()];
                } catch (DirectoryBrowserException $e) {
                    // An exception does not cross back as itself.
                    return [null, $e->reason, $e->getMessage()];
                }
            },
            $stop,
            $limitSeconds + 1.0,
            expendable: true,
            reaped: static fn () => self::slots()->release($slot),
        );
        $limit = LoopDeadline::arm(Loop::get(), $limitSeconds, static function () use ($path, $slot, $stop, $deferred): void {
            // Late before anybody is told: who asks again at once must not get a second child.
            self::slots()->late($slot);
            $deferred->reject(DirectorySlots::slow($path));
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
    }

    /**
     * What $look says of each of $paths, in their order, until $enough. One
     * that does not answer costs {@see STALL_SECONDS} and is left out; the
     * others beside it, likely on the same share, are then asked last. After
     * {@see LIMIT_SECONDS} the answers there are have to do.
     *
     * @param list<string> $paths
     * @param \Closure(string): mixed $look run in a child; its answer must be scalars and arrays
     * @param \Closure(array<int, mixed>): bool $enough whether these answers will do; must not ask the disk
     * @param string $question what all this asks; the same one is asked once at a time
     * @param string $client who asks, for its share of the children
     * @return PromiseInterface<array<int, mixed>> by index in $paths, in ascending order; rejects with a
     *         busy {@see DirectoryBrowserException} when it was never its turn
     */
    public static function each(array $paths, \Closure $look, \Closure $enough, string $question, string $client = ''): PromiseInterface
    {
        /** @var list<int> $queue indexes still to ask */
        $queue = \array_keys(\array_filter($paths, static fn (string $path): bool => !self::slots()->isLate($path)));

        return $queue === [] ? resolve([]) : self::shared("each\0" . $question, static function (Deferred $deferred) use ($paths, $look, $enough, $client, $queue): void {
            self::askEach($paths, $look, $enough, $client, $queue, $deferred);
        });
    }

    /**
     * @param list<string> $paths
     * @param list<int> $queue
     * @param Deferred<array<int, mixed>> $deferred
     */
    private static function askEach(array $paths, \Closure $look, \Closure $enough, string $client, array $queue, Deferred $deferred): void
    {
        $answers = [];
        $began = false;
        $done = false;
        /** @var DirectoryRound|null $round */
        $round = null;
        /** @var DirectorySlot|null $slot the round's */
        $slot = null;
        /** @var LoopDeadline|null $limit */
        $limit = null;
        $finish = static function (?DirectoryBrowserException $refused = null) use (&$done, &$answers, &$round, &$limit, $deferred): void {
            if ($done) {
                return;
            }
            $done = true;
            $limit?->disarm();
            $round?->end();
            \ksort($answers);
            $refused === null ? $deferred->resolve($answers) : $deferred->reject($refused);
        };
        $before = self::$before;
        $ask = static function () use (&$ask, &$queue, &$answers, &$began, &$done, &$round, &$slot, $finish, $paths, $look, $enough, $client, $before): void {
            // Those another child asks about come last, when that one may know.
            $asked = \array_filter($queue, static fn (int $index): bool => self::slots()->isAsked($paths[$index]));
            $queue = [...\array_diff($queue, $asked), ...$asked];
            if ($queue === []) {
                $finish();

                return;
            }
            $start = static function (DirectorySlot $mine) use (&$ask, &$queue, &$answers, &$began, &$done, &$round, &$slot, $finish, $paths, $look, $enough, $before): void {
                if ($done) {
                    self::slots()->release($mine);

                    return;
                }
                $began = true;
                $slot = $mine;
                $first = \array_shift($queue);
                $free = \array_values(\array_filter($queue, static fn (int $index): bool => !self::slots()->isAsked($paths[$index])));
                self::slots()->claim($mine, \array_map(static fn (int $index): string => $paths[$index], $free));
                $asked = [$first, ...$free];
                $later = \array_values(\array_diff($queue, $free));
                $queue = [...$asked, ...$later];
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
                    static function (array $answer) use (&$queue, &$answers, $mine): void {
                        [$index, $found] = $answer;
                        $answers[$index] = $found;
                        \array_shift($queue);
                        self::slots()->advance($mine);
                    },
                    static function () use (&$ask, &$queue, &$answers, $later, $finish, $enough): void {
                        // One that ended before its last question had enough, or died.
                        $queue === $later && !$enough($answers) ? $ask() : $finish();
                    },
                    static function () use (&$ask, &$queue, $mine, $paths): void {
                        self::slots()->late($mine);
                        $path = $paths[(int) \array_shift($queue)];
                        $beside = \array_filter($queue, static fn (int $index): bool => \dirname($paths[$index]) === \dirname($path));
                        $queue = [...\array_diff($queue, $beside), ...$beside];
                        $ask();
                    },
                    static fn () => self::slots()->release($mine),
                );
            };
            self::slots()->take($paths[$queue[0]], $client, $start, static function (DirectoryBrowserException $refused) use (&$ask, &$queue, &$began, &$done, $finish): void {
                if (!$done && $refused->reason === DirectoryBrowserException::REASON_SLOW) {
                    \array_shift($queue);
                    $ask();

                    return;
                }
                $finish($began ? null : $refused);
            });
        };
        $limit = LoopDeadline::arm(Loop::get(), self::LIMIT_SECONDS, static function () use (&$queue, &$began, &$slot, $paths, $finish): void {
            if ($slot !== null && $queue !== [] && $slot->path === $paths[$queue[0]]) {
                self::slots()->late($slot);
            }
            $finish($began || $queue === [] ? null : DirectorySlots::busy($paths[$queue[0]]));
        });
        $ask();
    }

    /**
     * The answer to $question that is already waited for, else the one $start settles.
     *
     * @param \Closure(Deferred<mixed>): void $start
     * @return PromiseInterface<mixed>
     */
    private static function shared(string $question, \Closure $start): PromiseInterface
    {
        if (isset(self::$asking[$question])) {
            return self::$asking[$question];
        }
        $deferred = new Deferred();
        $forget = static function () use ($question): void {
            unset(self::$asking[$question]);
        };
        // First in line, so whoever hears the answer and asks again asks anew.
        $answer = $deferred->promise();
        $answer->then($forget, $forget);
        self::$asking[$question] = $answer;
        $start($deferred);

        return $answer;
    }

    private static function slots(): DirectorySlots
    {
        return self::$slots ??= DirectorySlots::new();
    }

    /** Run $hook in each child before it asks about a directory, given its path: a test's directory that does not answer. */
    public static function beforeLookForTesting(?\Closure $hook): void
    {
        self::$before = $hook;
    }

    /** How many children there are now. */
    public static function running(): int
    {
        return self::slots()->taken();
    }

    /** How many of them wait past their time for a disk that does not answer. */
    public static function stuck(): int
    {
        return self::slots()->lateOnes();
    }
}
