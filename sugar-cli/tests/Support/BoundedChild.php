<?php

declare(strict_types=1);

namespace SugarCraft\Cli\Tests\Support;

/**
 * Wall-clock-bounded child spawn shared by the suite's four probe sites.
 *
 * WHY: the sites hard-depended on GNU coreutils `timeout` — on a host
 * without it proc_open could not start the child at all, so every probe
 * died on the missing binary instead of testing anything. Where `timeout`
 * is present the wrap stays byte-equivalent to the old literal
 * `timeout -s KILL <n>` argv; where it is absent the helper falls back to
 * a direct spawn plus a proc_terminate teardown ladder (TERM → grace →
 * KILL), so no child runs unbounded and none is orphaned.
 *
 * Child discipline is identical on both arms: every pipe descriptor is
 * drained to EOF before proc_close (an undrained stderr pipe is a
 * deadlock, and proc_close is the wait).
 *
 * Availability is probed once per effective PATH (static memo) by walking
 * the PATH directories for an executable `timeout` — no `which`
 * subprocess. Passing a PATH without `timeout` via $env is the sanctioned
 * way to force the fallback arm; the fallback pins do exactly that.
 */
final class BoundedChild
{
    /** @var array<string, bool> effective PATH => timeout(1) discoverable */
    private static array $availabilityMemo = [];

    /** Grace a SIGTERMed child gets before the ladder escalates to SIGKILL. */
    private const TERM_GRACE_SECONDS = 2.0;

    /** Drain cap after SIGKILL; a grandchild holding a pipe must not hang the suite. */
    private const KILL_GRACE_SECONDS = 5.0;

    /** Raw signal number: ext-pcntl is not guaranteed in the test runtime. */
    private const SIGKILL = 9;

    private const POLL_MICROSECONDS = 20000;

    /**
     * Run $command bounded by $budgetSeconds and drain every pipe descriptor.
     *
     * @param list<string> $command child argv, unwrapped (the helper adds the budget arm)
     * @param array<int, array{string, string, string}> $descriptors proc_open descriptor spec
     * @param array<string, string>|null $env full child environment (null = inherit)
     * @return array{exit: int, streams: array<int, string>} exit code and drained contents per pipe fd
     */
    public static function run(array $command, array $descriptors, int $budgetSeconds, ?string $cwd = null, ?array $env = null): array
    {
        if (self::hasTimeout($env)) {
            [$process, $pipes] = self::spawn(
                ['timeout', '-s', 'KILL', (string) $budgetSeconds, ...$command],
                $descriptors,
                $cwd,
                $env,
            );

            // The wrap guarantees the child dies inside the budget, so a blocking drain is bounded.
            $streams = [];
            foreach ($pipes as $fd => $stream) {
                $streams[$fd] = (string) stream_get_contents($stream);
                fclose($stream);
            }

            return ['exit' => proc_close($process), 'streams' => $streams];
        }

        return self::runFallback($command, $descriptors, $budgetSeconds, $cwd, $env);
    }

    /**
     * Is an executable `timeout` discoverable on the effective PATH?
     * Memoised per PATH value; the fallback pins scrub PATH to answer false.
     */
    public static function hasTimeout(?array $env): bool
    {
        $path = (string) ($env['PATH'] ?? (getenv('PATH') ?: ''));
        if (isset(self::$availabilityMemo[$path])) {
            return self::$availabilityMemo[$path];
        }

        $found = false;
        foreach (explode(PATH_SEPARATOR, $path) as $dir) {
            if ($dir !== '' && is_executable($dir . \DIRECTORY_SEPARATOR . 'timeout')) {
                $found = true;
                break;
            }
        }

        return self::$availabilityMemo[$path] = $found;
    }

    /**
     * Fallback arm: direct spawn, then poll-drain the pipes while enforcing
     * the TERM → grace → KILL ladder, so the child is bounded without
     * timeout(1) and the drain cannot block the runner forever.
     *
     * @param list<string> $command
     * @param array<int, array{string, string, string}> $descriptors
     * @param array<string, string>|null $env
     * @return array{exit: int, streams: array<int, string>}
     */
    private static function runFallback(array $command, array $descriptors, int $budgetSeconds, ?string $cwd, ?array $env): array
    {
        [$process, $pipes] = self::spawn($command, $descriptors, $cwd, $env);

        $streams = [];
        foreach ($pipes as $fd => $stream) {
            $streams[$fd] = '';
            stream_set_blocking($stream, false);
        }

        $phase = 'budget';
        $phaseDeadline = microtime(true) + $budgetSeconds;

        while ($pipes !== []) {
            $now = microtime(true);
            if ($now >= $phaseDeadline) {
                if ($phase === 'budget') {
                    proc_terminate($process);
                    $phase = 'term';
                    $phaseDeadline = $now + self::TERM_GRACE_SECONDS;
                } elseif ($phase === 'term') {
                    proc_terminate($process, self::SIGKILL);
                    $phase = 'kill';
                    $phaseDeadline = $now + self::KILL_GRACE_SECONDS;
                } else {
                    // Dead past the KILL grace: whatever still holds a pipe is
                    // not our direct child; abandon the drain rather than hang.
                    break;
                }
            }

            foreach ($pipes as $fd => $stream) {
                $chunk = fread($stream, 65536);
                if ($chunk !== false && $chunk !== '') {
                    $streams[$fd] .= $chunk;
                }
                if (feof($stream)) {
                    fclose($stream);
                    unset($pipes[$fd]);
                }
            }

            if ($pipes !== []) {
                usleep(self::POLL_MICROSECONDS);
            }
        }

        foreach ($pipes as $stream) {
            fclose($stream);
        }

        return ['exit' => proc_close($process), 'streams' => $streams];
    }

    /**
     * @param list<string> $argv
     * @param array<int, array{string, string, string}> $descriptors
     * @param array<string, string>|null $env
     * @return array{0: resource, 1: array<int, resource>}
     */
    private static function spawn(array $argv, array $descriptors, ?string $cwd, ?array $env): array
    {
        $process = proc_open($argv, $descriptors, $pipes, $cwd, $env);
        if (!is_resource($process)) {
            throw new \RuntimeException('could not start child: ' . implode(' ', $argv));
        }

        return [$process, $pipes];
    }
}
