<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

/**
 * A child process that only sleeps — a stand-in for a daemon whose pid a test
 * signals. Its output goes to pipes this helper owns, so nothing it might
 * print reaches the suite's stderr.
 */
final class SleeperChild
{
    /** @var resource */
    private $process;

    /** @var array<int, resource> */
    private array $pipes = [];

    public readonly int $pid;

    public static function start(int $seconds = 30): self
    {
        $process = proc_open(['sleep', (string) $seconds], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!\is_resource($process)) {
            throw new \RuntimeException('could not start a sleeper child');
        }

        $child = new self();
        $child->process = $process;
        $child->pipes = $pipes;
        $child->pid = (int) proc_get_status($process)['pid'];

        return $child;
    }

    /**
     * The signal that ended the child, waiting at most $seconds for it to
     * end; null when it is still running.
     */
    public function endedBySignal(float $seconds = 3.0): ?int
    {
        $deadline = microtime(true) + $seconds;
        $status = proc_get_status($this->process);
        while ($status['running'] && microtime(true) < $deadline) {
            SupervisorPump::pace(0.01);
            $status = proc_get_status($this->process);
        }

        return $status['running'] ? null : (int) $status['termsig'];
    }

    /** Kill the child if it still runs and reap it. */
    public function stop(): void
    {
        if (\function_exists('posix_kill')) {
            @posix_kill($this->pid, 9);
        }
        foreach ($this->pipes as $pipe) {
            if (\is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $this->pipes = [];
        if (\is_resource($this->process)) {
            proc_close($this->process);
        }
    }
}
