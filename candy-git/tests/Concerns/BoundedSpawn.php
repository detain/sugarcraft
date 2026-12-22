<?php

declare(strict_types=1);

namespace SugarCraft\Git\Tests\Concerns;

use SugarCraft\Core\Util\Proc\WindowsPipes;

/**
 * A child process that cannot outlive its test.
 *
 * stream_get_contents() on a child that waits for a key never returns, and on
 * Windows PHPUnit has no time limit either (that needs ext-pcntl): one such
 * child held the CI job until its own limit, and nothing named the test.
 */
trait BoundedSpawn
{
    /**
     * Run a command to its end, or kill it after $seconds and fail the test
     * with the command line and what it had written by then.
     *
     * @param list<string> $argv
     * @param array<int, mixed> $stdin the descriptor for the child's stdin
     * @param array<string, string>|null $env when set, REPLACES the child environment
     * @return array{0: int, 1: string, 2: string} exit, stdout, stderr
     */
    private static function spawnBounded(array $argv, array $stdin, ?string $cwd = null, ?array $env = null, float $seconds = 60.0): array
    {
        $proc = proc_open($argv, [0 => $stdin, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env);
        self::assertIsResource($proc, 'could not start: ' . implode(' ', $argv));
        $out      = [1 => $pipes[1], 2 => $pipes[2]];
        $deadline = microtime(true) + $seconds;

        if (WindowsPipes::runtimeNeedsIt()) {
            $drained  = WindowsPipes::drainUntilExit($out, WindowsPipes::runningProbe($proc), $deadline);
            $buffers  = $drained['buffers'];
            $timedOut = $drained['timedOut'];
        } else {
            [$buffers, $timedOut] = self::drainUntilEof($out, $deadline);
        }

        if ($timedOut) {
            proc_terminate($proc, 9);
        }
        array_map('fclose', $out);
        $exit = proc_close($proc);
        if ($timedOut) {
            self::fail(sprintf(
                "still running after %s s, killed: %s\nstdout: %s\nstderr: %s",
                $seconds,
                implode(' ', $argv),
                $buffers[1],
                $buffers[2],
            ));
        }

        return [$exit, $buffers[1], $buffers[2]];
    }

    /**
     * @param array<int, resource> $pipes
     * @return array{0: array<int, string>, 1: bool} what each pipe carried, and whether time ran out
     */
    private static function drainUntilEof(array $pipes, float $deadline): array
    {
        $buffers = array_fill_keys(array_keys($pipes), '');
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
        while ($pipes !== []) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                return [$buffers, true];
            }
            $ready = $pipes;
            $none  = [];
            if (@stream_select($ready, $none, $none, 0, (int) min(200_000, ceil($left * 1_000_000))) === false) {
                continue;
            }
            foreach ($ready as $slot => $pipe) {
                $buffers[$slot] .= (string) fread($pipe, 65536);
                if (feof($pipe)) {
                    unset($pipes[$slot]);
                }
            }
        }

        return [$buffers, false];
    }
}
