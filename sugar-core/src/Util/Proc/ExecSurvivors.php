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
 * it was started in, and only what provably comes from it is signaled. A
 * process belongs to the exec when it
 *
 *  - descends from the child, or from a process found by the next rule;
 *  - or carries the exec's mark and holds the write end of one of its capture
 *    pipes. This finds a process whose parent is gone;
 *  - or was found before, and is the same process still (its start time).
 *
 * The mark is a variable with a name of its own in the child's environment
 * ({@see mark()}), which every process below the child inherits and no other
 * has. The pipe alone proves nothing: a child can hand it to a process that ran
 * long before, as `ssh` does to the master of a shared connection and `tmux` to
 * its server. The mark alone is not enough either: a daemon keeps it.
 *
 * In doubt nothing is signaled. So what escapes is a process whose parent ended
 * and that let go of the pipes, which is how a program detaches a daemon, or
 * that runs with a cleared environment or as another user.
 *
 * Reads `/proc`, so it finds nothing on a system without one.
 */
final class ExecSurvivors
{
    /** @var array<string, true> the capture pipes, as `/proc/<pid>/fd` names them */
    private array $pipes = [];

    /** @var array<int, string> pid => start time of every process found so far */
    private array $known = [];

    private const MARK_PREFIX = 'SUGARCRAFT_EXEC_';

    /** Looks {@see kill()} takes at most; the second one normally finds nothing new. */
    private const MAX_LOOKS = 50;

    /**
     * @param int                     $child the exec's direct child, not reaped yet
     * @param array<array-key, mixed> $pipes this side of its capture pipes. They must stay open
     *                                       while this object is in use: a closed pipe's number is
     *                                       free to name somebody else's.
     * @param string                  $mark  what {@see mark()} answered; '' follows parentage only
     */
    public function __construct(private readonly int $child, array $pipes, private readonly string $mark)
    {
        foreach ($pipes as $pipe) {
            $stat = \is_resource($pipe) ? @fstat($pipe) : false;
            if ($stat !== false && $stat['ino'] > 0) {
                $this->pipes["pipe:[{$stat['ino']}]"] = true;
            }
        }
    }

    /**
     * Run $start, which starts the exec's child from this process's environment,
     * with a new mark in that environment.
     *
     * A name of its own per exec, not a value: an exec inside another one must
     * not take the outer one's mark away.
     *
     * @template T
     * @param \Closure(): T $start
     * @return array{0: T, 1: string} what $start answered, and the mark, '' where none can be read back
     */
    public static function mark(\Closure $start): array
    {
        if (!is_dir('/proc/self/fd') || !\function_exists('putenv')) {
            return [$start(), ''];
        }
        $mark = self::MARK_PREFIX . bin2hex(random_bytes(8));
        putenv($mark . '=1');
        try {
            return [$start(), $mark];
        } finally {
            putenv($mark);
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
            if (($this->known[$pid] ?? null) === $start || ($this->holdsPipe($pid) && $this->isMarked($pid))) {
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
            $this->send($pid, $signal);
        }
    }

    /**
     * End every process {@see find()} finds, at once and for good. The child is
     * left stopped: ending it is the caller's part.
     *
     * Each is stopped first, until a look finds none that is not. A process
     * started while /proc was being read is not in that reading, and with its
     * parent gone it could not be found any more.
     */
    public function kill(bool $childReaped): void
    {
        if (!\function_exists('posix_kill')) {
            return;
        }
        $stop = \defined('SIGSTOP') ? \SIGSTOP : 19;
        if (!$childReaped) {
            @posix_kill($this->child, $stop);
        }
        $stopped = [];
        for ($i = 0; $i < self::MAX_LOOKS; $i++) {
            $running = array_diff($this->find($childReaped), $stopped);
            if ($running === []) {
                break;
            }
            foreach ($running as $pid) {
                $this->send($pid, $stop);
                $stopped[] = $pid;
            }
        }
        $this->signal(9, $childReaped);
    }

    /** Looked at again right before: the pid must still be the process that was found. */
    private function send(int $pid, int $signal): void
    {
        if (self::stat($pid)[2] === $this->known[$pid]) {
            @posix_kill($pid, $signal);
        }
    }

    private function isMarked(int $pid): bool
    {
        return $this->mark !== ''
            && str_contains("\0" . @file_get_contents("/proc/{$pid}/environ"), "\0{$this->mark}=");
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
