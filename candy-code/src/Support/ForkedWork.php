<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support;

use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Async\ForkChannel;
use SugarCraft\Async\ForkedTask;
use SugarCraft\Async\LoopDeadline;
use SugarCraft\Async\OperationCancelledException;
use SugarCraft\Async\TimeoutException;
use SugarCraft\Code\Diagnostics\RuntimeNoticeSink;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Run blocking work — git, mostly — in a forked child and hand its answer back
 * on the loop, so keys, spinners and streams keep moving meanwhile.
 *
 * It is {@see ForkedTask} with this package's rules for a child on top:
 *
 *  - THE CHILD LEAVES THROUGH {@see ForkedChild::exitNow()}, never through the
 *    plain `exit()` ForkedTask ends with, which would run the inherited `Tty`
 *    destructor and take the shared terminal out of raw mode.
 *  - A STOP IS A REQUEST FIRST. A cancel or a spent deadline sends SIGTERM,
 *    which the child turns into {@see ForkedWorkStopped}: the command it is
 *    waiting on is ended by its own 15→9 ladder and temp files are removed.
 *    Killing outright is not harmless here — `git stash create` holds the
 *    user's `.git/index.lock`, and a git that dies by SIGKILL leaves it there,
 *    which fails every later git command the user runs. Only a child still
 *    alive after {@see STOP_GRACE_SECONDS} has its whole tree killed.
 *  - NOTHING OUTLIVES THE PROCESS FOR LONG: a child still working when this
 *    process exits is asked to stop by a shutdown function.
 *  - WORK THAT ONLY LOOKS IS NOT ASKED. It has nothing to undo, and a child
 *    waiting for a disk that is gone does not hear a request. `$expendable`
 *    work is killed instead, and does not outlive this process even when that
 *    is killed itself ({@see ForkedChild::endWith()}).
 *
 * An answer that beats a stop is still delivered: the work happened.
 */
final class ForkedWork
{
    /** Seconds a child gets to unwind after a stop before its tree is killed. */
    public const STOP_GRACE_SECONDS = 2.0;

    /** The bound on work whose caller names none. */
    public const DEFAULT_DEADLINE_SECONDS = 60.0;

    private const FRAME_PID = 'P';
    private const FRAME_RESULT = 'R';
    private const FRAME_ERROR = 'E';
    private const FRAME_PROGRESS = 'S';

    /** @var array<int, int> child pid => pid of the process that forked it */
    private static array $live = [];

    /** @var array<int, true> the pids in {@see $live} that are killed instead of asked */
    private static array $expendable = [];

    /** @var \WeakMap<LoopInterface, int>|null children not reaped yet, by the loop that will reap them */
    private static ?\WeakMap $pending = null;

    private static bool $sweepArmed = false;

    private static bool $inlineForTesting = false;

    private static int $started = 0;

    private function __construct()
    {
    }

    /** Whether this PHP can run work in a child at all. */
    public static function available(): bool
    {
        return \function_exists('pcntl_fork') && \function_exists('pcntl_waitpid')
            && \function_exists('pcntl_async_signals') && \function_exists('posix_kill');
    }

    /**
     * Run $work in a child; the promise settles with what it returned.
     *
     * Where no child can be started the work runs here, blocking, and the
     * promise is settled when this returns.
     *
     * @param \Closure $work what to run, a `\Closure(): mixed`. Its result must be scalars
     *        and arrays; objects do not cross back
     * @param CancellationSource|null $cancellation stops the child; the promise
     *        then rejects with {@see OperationCancelledException} once it is gone
     * @param float $deadlineSeconds the same, with {@see TimeoutException}
     * @param (\Closure(mixed): void)|null $undelivered runs IN THE CHILD with a
     *        finished result nobody is left to receive, to undo its effects
     * @param (\Closure(mixed): void)|null $progress told what the work reports on its way, each report as a
     *        result would cross; $work is then called with the `\Closure(mixed): void` that reports
     * @param bool $expendable whether the work may be cut short anywhere: it changes nothing
     * @param (\Closure(): void)|null $reaped called once no child is left of this, however it ended; that
     *        is after the promise settled when there was an answer
     * @return PromiseInterface<mixed>
     */
    public static function run(
        \Closure $work,
        ?CancellationSource $cancellation = null,
        float $deadlineSeconds = self::DEFAULT_DEADLINE_SECONDS,
        ?\Closure $undelivered = null,
        ?\Closure $progress = null,
        bool $expendable = false,
        ?\Closure $reaped = null,
    ): PromiseInterface {
        if ($cancellation?->isCancelled() === true) {
            $reaped === null || $reaped();

            return reject(new OperationCancelledException('cancelled before it started'));
        }
        if (self::$inlineForTesting || !self::available()) {
            return self::inline($work, $progress, $reaped);
        }

        $loop = Loop::get();
        $sink = RuntimeNoticeSink::current();
        $deferred = new Deferred();
        /** @var int|null $pid */
        $pid = null;
        /** @var bool $settled */
        $settled = false;
        /** @var \Throwable|null $why what the child was asked to stop for */
        $why = null;
        /** @var string|null $error what the work itself threw */
        $error = null;
        /** @var TimerInterface|null $escalation */
        $escalation = null;

        $signal = static function () use (&$pid, &$escalation, $loop, $expendable): void {
            if ($expendable) {
                @\posix_kill($pid, 9);

                return;
            }
            @\posix_kill($pid, 15);
            $escalation = $loop->addTimer(self::STOP_GRACE_SECONDS, static function () use (&$pid): void {
                if ($pid !== null) {
                    ProcessContainment::killTreeAsync($pid);
                }
            });
        };
        $stop = static function (\Throwable $reason) use (&$why, &$settled, &$pid, $signal): void {
            if ($settled || $why !== null) {
                return;
            }
            $why = $reason;
            // Before its first frame the child's pid is not known here; the
            // frame handler sends the signal when it arrives.
            if ($pid !== null) {
                $signal();
            }
        };

        $collect = static function (string $frame) use (&$pid, &$why, &$error, &$settled, $signal, $deferred, $progress, $expendable): void {
            $body = substr($frame, 1);
            switch ($frame[0] ?? '') {
                case self::FRAME_PID:
                    $pid = (int) $body;
                    self::$live[$pid] = (int) \getmypid();
                    if ($expendable) {
                        self::$expendable[$pid] = true;
                    }
                    self::armSweep();
                    if ($why !== null) {
                        $signal();
                    }
                    break;
                case self::FRAME_RESULT:
                    // Settled on the frame, not on the exit: the answer is
                    // whole, and the reap is nobody's to wait for.
                    $settled = true;
                    $deferred->resolve(unserialize($body, ['allowed_classes' => false]));
                    break;
                case self::FRAME_PROGRESS:
                    if ($why === null && $progress !== null) {
                        $progress(unserialize($body, ['allowed_classes' => false]));
                    }
                    break;
                case self::FRAME_ERROR:
                    $error = $body;
                    break;
            }
        };

        // Longer than the parent waits, for a child whose parent no longer does.
        $alarm = $deadlineSeconds + 1.0;
        $parent = (int) \getmypid();
        try {
            $task = ForkedTask::run(
                static function (ForkChannel $channel) use ($work, $undelivered, $sink, $progress, $expendable, $parent, $alarm): void {
                    ForkedChild::enter();
                    if ($expendable) {
                        ForkedChild::endWith($parent, $alarm);
                    }
                    self::child($channel, $work, $undelivered, $sink, $progress !== null, $expendable);
                },
                $collect,
                $loop,
                // The backstop only: this class's own deadline asks first.
                deadline: $deadlineSeconds + 3 * self::STOP_GRACE_SECONDS,
            );
        } catch (\RuntimeException) {
            return self::inline($work, $progress, $reaped);
        }

        ++self::$started;
        self::count($loop, 1);
        $deadline = LoopDeadline::arm($loop, $deadlineSeconds, static function () use ($stop, $deadlineSeconds): void {
            $stop(new TimeoutException('the work exceeded its budget', seconds: $deadlineSeconds));
        });
        $registration = $cancellation?->onCancel(static function () use ($stop): void {
            $stop(new OperationCancelledException('cancelled'));
        });

        $gone = static function (?\Throwable $failure) use (&$pid, &$why, &$error, &$escalation, &$settled, $deadline, $registration, $loop, $deferred, $reaped): void {
            self::count($loop, -1);
            $deadline->disarm();
            $registration?->unsubscribe();
            if ($escalation !== null) {
                $loop->cancelTimer($escalation);
                $escalation = null;
            }
            if ($pid !== null) {
                unset(self::$live[$pid], self::$expendable[$pid]);
                $pid = null;
            }
            if (!$settled) {
                $settled = true;
                $deferred->reject($why ?? $failure ?? new \RuntimeException($error ?? 'the worker process ended without an answer'));
            }
            $reaped === null || $reaped();
        };
        $task->then(
            static function () use ($gone): void {
                $gone(null);
            },
            static function (\Throwable $failure) use ($gone): void {
                $gone($failure);
            },
        );

        return $deferred->promise();
    }

    /**
     * Run everything as a PHP without fork would. A test that starts a turn
     * and looks at the backend in the next statement is about the turn, not
     * about where its snapshot was taken.
     */
    public static function inlineForTesting(bool $inline): void
    {
        self::$inlineForTesting = $inline;
    }

    /** How many children this process has started so far. */
    public static function started(): int
    {
        return self::$started;
    }

    /** How many children the current loop still has to reap. */
    public static function pending(): int
    {
        return self::$pending[Loop::get()] ?? 0;
    }

    /**
     * The pids of this process's children that have reported in and are not
     * reaped yet.
     *
     * @return list<int>
     */
    public static function live(): array
    {
        return array_keys(array_filter(self::$live, static fn (int $owner): bool => $owner === \getmypid()));
    }

    private static function count(LoopInterface $loop, int $by): void
    {
        self::$pending ??= new \WeakMap();
        self::$pending[$loop] = (self::$pending[$loop] ?? 0) + $by;
    }

    /**
     * @param \Closure $work called with $progress when there is one
     * @param (\Closure(mixed): void)|null $progress
     * @param (\Closure(): void)|null $reaped
     * @return PromiseInterface<mixed>
     */
    private static function inline(\Closure $work, ?\Closure $progress, ?\Closure $reaped): PromiseInterface
    {
        try {
            return resolve($progress === null ? $work() : $work($progress));
        } catch (\Throwable $e) {
            return reject($e);
        } finally {
            $reaped === null || $reaped();
        }
    }

    /** The child's whole life. */
    private static function child(ForkChannel $channel, \Closure $work, ?\Closure $undelivered, \SugarCraft\Code\Diagnostics\NoticeSink $sink, bool $reports, bool $expendable): never
    {
        try {
            RuntimeNoticeSink::enterForkedChild($sink);
            // A handler, not SIG_IGN: exec resets a handler to the default, so
            // the git this child runs still ends on a SIGTERM of its own.
            // Thrown once, so a second signal cannot interrupt the unwinding.
            $asked = false;
            pcntl_signal(15, $expendable ? \SIG_DFL : static function () use (&$asked): void {
                if (!$asked) {
                    $asked = true;
                    throw new ForkedWorkStopped('asked to stop');
                }
            });
            pcntl_async_signals(true);
            $channel->send(self::FRAME_PID . \getmypid());

            $result = !$reports ? $work() : $work(static function (mixed $report) use ($channel): void {
                $channel->send(self::FRAME_PROGRESS . serialize($report));
            });
            // From here the answer is either delivered or undone, never cut
            // short halfway.
            pcntl_async_signals(false);
            try {
                $channel->send(self::FRAME_RESULT . serialize($result));
            } catch (\Throwable) {
                if ($undelivered !== null) {
                    $undelivered($result);
                }
            }
        } catch (\Throwable $e) {
            try {
                pcntl_async_signals(false);
                $channel->send(self::FRAME_ERROR . $e->getMessage());
            } catch (\Throwable) {
                // The parent is gone, and it was the only reader.
            }
        } finally {
            ForkedChild::exitNow(0);
        }
    }

    /** Ask whatever is still working to stop when this process exits. */
    private static function armSweep(): void
    {
        if (self::$sweepArmed) {
            return;
        }
        self::$sweepArmed = true;
        register_shutdown_function(static function (): void {
            foreach (self::live() as $pid) {
                @\posix_kill($pid, isset(self::$expendable[$pid]) ? 9 : 15);
            }
        });
    }
}
