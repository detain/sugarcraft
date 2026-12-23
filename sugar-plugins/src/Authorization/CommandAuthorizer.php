<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

use React\EventLoop\LoopInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Async\ChildResult;
use SugarCraft\Async\ChildRun;
use SugarCraft\Async\Semaphore;

use function React\Promise\reject;

/**
 * Asks a program of the operator's: one JSON object on its stdin, one on its
 * stdout, exit status 0.
 *
 * The program is run from an argument list, never through a shell, away from the
 * workspace and with an environment that holds a search path and nothing of the
 * bot's own. It is killed at the deadline, by {@see close()}, and when PHP ends by
 * itself. A signal that the host doesn't handle ends PHP without that, so a host has
 * to call close() then. What the program started is killed with it as far as it stayed
 * in its process group, see {@see DetachedCommand}.
 */
final class CommandAuthorizer implements AuthorizerInterface
{
    /** Programs running at the same moment; more people than this wait their turn. */
    public const MAX_RUNNING = 8;

    /** People waiting for their turn. Beyond this the answer is "try again". */
    public const MAX_WAITING = 64;

    /** How long a program may take to die at its deadline. */
    private const GRACE_SECONDS = 1.0;

    private readonly Semaphore $slots;

    private bool $closed = false;

    /** @var array<int, \Closure(): void> what ends each lookup, running or waiting */
    private array $lookups = [];

    /** @param list<string> $argv with an absolute path as its first entry */
    public function __construct(
        private readonly array $argv,
        private readonly float $timeoutSeconds,
        private readonly LoopInterface $loop,
    ) {
        $this->slots = Semaphore::new(self::MAX_RUNNING, $loop, self::MAX_WAITING);
    }

    /** The longest a person can wait for an answer: until everybody before them had their turn, and their own. */
    public static function longestSeconds(float $timeoutSeconds): float
    {
        return (\intdiv(self::MAX_WAITING, self::MAX_RUNNING) + 1) * ($timeoutSeconds + self::GRACE_SECONDS);
    }

    public function authorize(PersonIdentity $person, ?string $pinnedAccount): PromiseInterface
    {
        if ($this->closed) {
            return reject(new AuthorizerException(AuthorizerFailure::Stopped));
        }
        $request = (new AuthorizerRequest($person, $pinnedAccount))->toJson();
        $stop = new CancellationSource();
        $program = null;

        try {
            $work = $this->slots->with(function () use ($request, $stop, &$program): PromiseInterface {
                // Its turn may come right after it was stopped.
                return $stop->token()->isCancelled()
                    ? reject(new AuthorizerException(AuthorizerFailure::Stopped))
                    : $this->ask($request, $stop, $program);
            });
        } catch (\OverflowException) {
            return reject(new AuthorizerException(AuthorizerFailure::Busy));
        }

        $id = \spl_object_id($stop);
        $end = static function () use (&$deferred, &$program, $stop, $work): void {
            // First of all, because the loop may not turn again after this.
            $program?->kill();
            $deferred->reject(new AuthorizerException(AuthorizerFailure::Stopped));
            $stop->cancel();
            $work->cancel();
        };
        // The caller can give up too, by cancelling the promise.
        $deferred = new Deferred($end);
        $this->lookups[$id] = $end;
        $work->finally(function () use ($id): void {
            unset($this->lookups[$id]);
        })->then($deferred->resolve(...), $deferred->reject(...));

        return $deferred->promise();
    }

    public function close(): void
    {
        $this->closed = true;
        foreach ($this->lookups as $end) {
            $end();
        }
    }

    /** @return PromiseInterface<AuthorizerAnswer> */
    private function ask(#[\SensitiveParameter] string $request, CancellationSource $stop, ?StartedProgram &$program): PromiseInterface
    {
        [$argv, $leadsGroup] = DetachedCommand::wrap($this->argv);
        $received = 0;

        return ChildRun::new($argv)
            ->withTimeout($this->timeoutSeconds)
            ->withKillGrace(self::GRACE_SECONDS / 2, self::GRACE_SECONDS / 2)
            ->withMaxBytes(AuthorizerAnswer::MAX_BYTES)
            ->withStdin($request)
            ->withEnv(self::environment())
            ->withCwd(\DIRECTORY_SEPARATOR === '\\' ? \sys_get_temp_dir() : '/')
            ->withSetsidWrapped($leadsGroup)
            ->withCancellation($stop->token())
            ->withOnSpawn(static function (int $pid) use (&$program, $leadsGroup): void {
                $program = StartedProgram::track($pid, $leadsGroup);
            })
            ->withOnChunk(static function (int|string $stream, string $chunk) use (&$received, $stop): void {
                // Stop a flood at the limit instead of reading it until the deadline.
                if ($stream === 1 && ($received += \strlen($chunk)) > AuthorizerAnswer::MAX_BYTES) {
                    $stop->cancel();
                }
            })
            ->launch($this->loop)
            ->then(
                static function (ChildResult $result) use (&$program): AuthorizerAnswer {
                    $program?->finished();

                    return self::read($result);
                },
                static function () use (&$program): never {
                    $program?->finished();

                    // The reason names the program, which is configuration.
                    throw new AuthorizerException(AuthorizerFailure::NotStarted);
                },
            );
    }

    private static function read(ChildResult $result): AuthorizerAnswer
    {
        $failure = match (true) {
            $result->cancelled(), $result->droppedBytes > $result->droppedStderrBytes => AuthorizerFailure::TooLong,
            $result->timedOut() => AuthorizerFailure::TimedOut,
            $result->status !== ChildResult::EXITED, $result->exitCode !== 0 => AuthorizerFailure::Failed,
            $result->abandonedPipes() => AuthorizerFailure::LeftProcesses,
            default => null,
        };
        if ($failure !== null) {
            throw new AuthorizerException($failure, $failure === AuthorizerFailure::Failed ? $result->exitCode : null);
        }

        try {
            return AuthorizerAnswer::fromJson($result->stdout);
        } catch (InvalidShapeException) {
            throw new AuthorizerException(AuthorizerFailure::Malformed);
        }
    }

    /** @return array<string, string> */
    private static function environment(): array
    {
        if (\DIRECTORY_SEPARATOR === '\\') {
            // Windows programs cannot open a socket without SystemRoot.
            return \array_filter(['PATH' => (string) \getenv('PATH'), 'SystemRoot' => (string) \getenv('SystemRoot')]);
        }
        // The PHP that runs the bot comes first, so that a PHP program is run by it.
        $php = \PHP_BINARY === '' ? '' : \dirname(\PHP_BINARY) . ':';

        return ['PATH' => $php . '/usr/local/bin:/usr/bin:/bin', 'LANG' => 'C.UTF-8'];
    }
}
