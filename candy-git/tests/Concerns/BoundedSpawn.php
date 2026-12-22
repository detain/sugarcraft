<?php

declare(strict_types=1);

namespace SugarCraft\Git\Tests\Concerns;

use SugarCraft\Async\ChildRun;

/**
 * A child process that cannot outlive its test.
 *
 * stream_get_contents() on a child that waits for a key never returns, nor
 * does proc_close() on one that closed its output first, and on Windows
 * PHPUnit has no time limit either (that needs ext-pcntl): one such child
 * held the CI job until its own limit, and nothing named the test.
 */
trait BoundedSpawn
{
    /**
     * Run a command to its end, its stdin at end of file, or kill it after
     * $seconds and fail the test with the command line and what it had
     * written by then.
     *
     * @param list<string> $argv
     * @param array<string, string>|null $env when set, REPLACES the child environment
     * @return array{0: int, 1: string, 2: string} exit, stdout, stderr
     */
    private static function spawnBounded(array $argv, ?string $cwd = null, ?array $env = null, float $seconds = 60.0): array
    {
        $result = ChildRun::new($argv)
            ->withStdin('')
            ->withCwd($cwd)
            ->withEnv($env)
            ->withTimeout($seconds)
            ->run();

        if ($result->timedOut()) {
            self::fail(sprintf(
                "still running after %s s, killed: %s\nstdout: %s\nstderr: %s",
                $seconds,
                implode(' ', $argv),
                $result->stdout,
                $result->stderr,
            ));
        }

        return [$result->exitCode ?? -1, $result->stdout, $result->stderr];
    }
}
