<?php

declare(strict_types=1);

namespace SugarCraft\Core\Util\Proc;

/**
 * The processes an exec child started that are still running, found so they can
 * be ended together with it.
 *
 * Why not a process group: the child shares the terminal, and the terminal
 * belongs to one group at a time. A child in a group of its own is stopped by
 * its first read from the terminal, and handing the terminal over and back
 * would change what Ctrl+C and Ctrl+Z reach. So the child stays in the group
 * it was started in, and is followed by what cannot be a coincidence instead.
 * A process belongs to the exec when it
 *
 *  - holds the write end of one of the exec's own capture pipes, which only the
 *    child could have passed on. This finds a process whose parent is gone;
 *  - or descends from the child, or from a process found by the first rule;
 *  - or was found before, and is the same process still (its start time).
 *
 * What escapes on purpose is a process that let go of both: its parent ended
 * and its output goes elsewhere, which is how a program detaches a daemon.
 *
 * Reads `/proc`, so it finds nothing on a system without one.
 */
final class ExecSurvivors
{
    /** @var array<string, true> the capture pipes, as `/proc/<pid>/fd` names them */
    private array $pipes = [];

    /** @var array<int, string> pid => start time of every process found so far */
    private array $known = [];

    /**
     * @param int                       $child the exec's direct child, not reaped yet
     * @param array<array-key, mixed>   $pipes this side of its capture pipes. They must stay open
     *                                  while this object is in use: a closed pipe's number is free
     *                                  to name somebody else's.
     */
    public function __construct(private readonly int $child, array $pipes)
    {
        foreach ($pipes as $pipe) {
            $stat = \is_resource($pipe) ? @fstat($pipe) : false;
            if ($stat !== false && $stat['ino'] > 0) {
                $this->pipes["pipe:[{$stat['ino']}]"] = true;
            }
        }
    }

    /**
     * The surviving processes, without the child itself.
     *
     * @param bool $childReaped the child was waited for, so its pid may be
     *                          somebody else's by now
     * @return list<int>
     */
    public function find(bool $childReaped): array
    {
        if (!is_dir('/proc/self/fd')) {
            return [];
        }
        $found = $childReaped ? [] : [$this->child => ''];
        $children = [];
        $started = [];
        foreach (@scandir('/proc') ?: [] as $name) {
            $pid = (int) $name;
            if ($pid <= 1 || (string) $pid !== $name || $pid === getmypid()) {
                continue;
            }
            [$state, $parent, $start] = self::stat($pid);
            if ($state === '' || $state === 'Z') {
                continue;
            }
            $started[$pid] = $start;
            $children[$parent][] = $pid;
            if (($this->known[$pid] ?? null) === $start || $this->holdsPipe($pid)) {
                $found[$pid] = $start;
            }
        }
        $open = array_keys($found);
        while ($open !== []) {
            foreach ($children[array_pop($open)] ?? [] as $pid) {
                if (!isset($found[$pid])) {
                    $found[$pid] = $started[$pid];
                    $open[] = $pid;
                }
            }
        }
        if (!$childReaped) {
            unset($found[$this->child]);
        }
        $this->known = $found;

        return array_keys($found);
    }

    /** Send $signal to every process {@see find()} finds. */
    public function signal(int $signal, bool $childReaped): void
    {
        if (!\function_exists('posix_kill')) {
            return;
        }
        foreach ($this->find($childReaped) as $pid) {
            // Looked at again right before: the pid must still be that process.
            if (self::stat($pid)[2] === $this->known[$pid]) {
                @posix_kill($pid, $signal);
            }
        }
    }

    private function holdsPipe(int $pid): bool
    {
        if ($this->pipes === []) {
            return false;
        }
        $dir = "/proc/{$pid}/fd";
        foreach (@scandir($dir) ?: [] as $fd) {
            if (isset($this->pipes[(string) @readlink("{$dir}/{$fd}")])) {
                // The link's own mode is how the descriptor was opened. Only the
                // write end went to the child.
                return ((@lstat("{$dir}/{$fd}") ?: ['mode' => 0])['mode'] & 0o200) !== 0;
            }
        }

        return false;
    }

    /** @return array{0: string, 1: int, 2: string} state, parent pid and start time; '' for a process that is gone */
    private static function stat(int $pid): array
    {
        // The second field is the program's name in parentheses and may hold anything.
        $stat = (string) @file_get_contents("/proc/{$pid}/stat");
        $fields = explode(' ', substr($stat, (int) strrpos($stat, ')') + 2));

        return isset($fields[19]) ? [$fields[0], (int) $fields[1], $fields[19]] : ['', 0, ''];
    }
}
