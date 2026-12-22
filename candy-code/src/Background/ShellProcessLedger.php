<?php

declare(strict_types=1);

namespace SugarCraft\Code\Background;

use SugarCraft\Code\Support\ProcessTree;

/**
 * The on-disk record of which processes the background shells of ONE launch
 * directory are, for the cases where the shell table that knew them is gone.
 *
 * {@see BackgroundShellRegistry} owns its shells through an in-memory table.
 * Two things lose that table while the processes live on: a forked agent that
 * is killed before its rows reach its parent, and a launch that dies without
 * its teardown. Both leave the directory, so each spawn writes `<id>.proc`
 * there: the wrapper's pid, its start time, the exit file its environment
 * names, and the agent run it was started for.
 *
 * A PID ALONE IS NEVER ENOUGH TO SIGNAL. Pids are recycled, so
 * {@see verified()} accepts a process only when all of these hold: its own
 * environment names this shell's exit file (which carries the launch
 * directory), it runs in the session the recorded wrapper leads, it started
 * no earlier than that wrapper, and it belongs to this user. The session test
 * is what keeps a daemon safe that was itself started from a background
 * shell: it inherited the variable, but it left the session. Each check is
 * repeated immediately before the signal. A command that hides its
 * environment (`env -i`) or leaves the session therefore survives a sweep;
 * missing one is the right way to be wrong here.
 *
 * WHO STILL USES A DIRECTORY is answered by a lease, not by the pid in its
 * name. A process forked from a launch keeps the launch's table, and so keeps
 * starting shells under `launch-<pid>`, after that pid has died. Every
 * process that starts or adopts a shell holds a shared lock on
 * {@see LEASE_FILE}; forks inherit it, an exec does not, and the kernel drops
 * it with the last holder. {@see claimAbandoned()} takes the exclusive lock,
 * which fails while anyone is left.
 *
 * LINUX ONLY: without `/proc` there is no way to verify a process, so nothing
 * is recorded and nothing is signalled.
 */
final class ShellProcessLedger
{
    /** The lock file whose shared holders are the directory's live users. */
    public const LEASE_FILE = '.lease';

    /** Suffix of the per-shell process record, beside `<id>.exit`. */
    public const RECORD_SUFFIX = '.proc';

    /** Times a kill pass is repeated: a member may fork while it is being read. */
    private const KILL_PASSES = 5;

    /** @var resource|null */
    private $lease = null;

    /** Whether {@see $lease} is the exclusive one {@see claimAbandoned()} takes. */
    private bool $exclusive = false;

    /**
     * @param (\Closure(int, int): bool)|null $signal kill seam, `posix_kill` when null
     */
    public function __construct(
        private readonly string $directory,
        private readonly ?\Closure $signal = null,
    ) {
    }

    public static function supported(): bool
    {
        return ProcessTree::available() && \function_exists('posix_kill') && \function_exists('posix_geteuid');
    }

    /**
     * Take this process's share of the directory's lease, once. A copy
     * inherited through a fork already holds it.
     */
    public function hold(): void
    {
        if ($this->lease !== null || !self::supported()) {
            return;
        }
        $path = $this->directory . '/' . self::LEASE_FILE;
        // Retried because a sweep may delete the file between the open and
        // the lock, which would leave this process holding a lock on a file
        // nobody else can find.
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            // 'e' is close-on-exec: without it every shell started later
            // would hold the lease and keep its own directory alive.
            $handle = @\fopen($path, 'ce');
            if ($handle === false) {
                return;
            }
            @\chmod($path, BackgroundShellRegistry::FILE_MODE);
            if (@\flock($handle, \LOCK_SH) && self::sameFile($handle, $path)) {
                $this->lease = $handle;

                return;
            }
            \fclose($handle);
        }
    }

    /**
     * The ledger of a directory no live process uses, holding its exclusive
     * lease until {@see release()}; null while somebody still does, or when
     * that cannot be told.
     *
     * A directory with no lease file was written by a version that took none.
     * Its processes cannot be told from those of a surviving fork, so the
     * answer is a ledger whose {@see reapAll()} does nothing.
     *
     * @param (\Closure(int, int): bool)|null $signal
     */
    public static function claimAbandoned(string $directory, ?\Closure $signal = null): ?self
    {
        $ledger = new self($directory, $signal);
        $path = $directory . '/' . self::LEASE_FILE;
        if (!self::supported() || !\is_file($path)) {
            return $ledger;
        }
        $handle = @\fopen($path, 'ce');
        if ($handle === false) {
            return null;
        }
        if (!@\flock($handle, \LOCK_EX | \LOCK_NB)) {
            \fclose($handle);

            return null;
        }
        $ledger->lease = $handle;
        $ledger->exclusive = true;

        return $ledger;
    }

    /** Give the lease up; $delete also removes its file, for a directory about to go. */
    public function release(bool $delete = false): void
    {
        if ($this->lease === null) {
            return;
        }
        if ($delete) {
            @\unlink($this->directory . '/' . self::LEASE_FILE);
        }
        \fclose($this->lease);
        $this->lease = null;
        $this->exclusive = false;
    }

    /**
     * Write down which process shell $id is. $scope names the agent run it
     * was started for, null outside one.
     */
    public function record(string $id, int $pid, string $exitPath, ?string $scope): void
    {
        if (!self::supported()) {
            return;
        }
        $start = ProcessTree::stat($pid)['startTicks'] ?? null;
        if ($start === null) {
            return;
        }
        $path = $this->directory . '/' . $id . self::RECORD_SUFFIX;
        $json = \json_encode(['pid' => $pid, 'start' => $start, 'exit' => $exitPath, 'scope' => $scope], \JSON_UNESCAPED_SLASHES);
        if (!\is_string($json) || @\file_put_contents($path . '.tmp', $json) === false) {
            return;
        }
        @\chmod($path . '.tmp', BackgroundShellRegistry::FILE_MODE);
        @\rename($path . '.tmp', $path);
    }

    /**
     * Kill what is left of one shell.
     *
     * @return list<int> the pids signalled
     */
    public function reap(string $id): array
    {
        $record = $this->read($id);

        return $record === null ? [] : $this->kill([$record]);
    }

    /**
     * Kill every shell started for agent run $scope, or for a run nested in it.
     *
     * @return list<int> the pids signalled
     */
    public function reapScope(string $scope): array
    {
        return $this->kill(\array_filter(
            $this->records(),
            static fn (array $record): bool => $record['scope'] !== null
                && ($record['scope'] === $scope || \str_starts_with($record['scope'], $scope . '/')),
        ));
    }

    /**
     * Kill every shell this directory records. Only through
     * {@see claimAbandoned()}: without the exclusive lease the shells may
     * belong to a process that is still using them.
     *
     * @return list<int> the pids signalled
     */
    public function reapAll(): array
    {
        return $this->exclusive ? $this->kill($this->records()) : [];
    }

    /**
     * @param array<array-key, array{pid: int, start: int, exit: string, scope: ?string, pty: ?int}> $records
     *
     * @return list<int>
     */
    private function kill(array $records): array
    {
        $signalled = [];
        for ($pass = 0; $records !== [] && $pass < self::KILL_PASSES; ++$pass) {
            $hit = false;
            foreach (ProcessTree::snapshot() ?? [] as $pid => $stat) {
                foreach ($records as $record) {
                    if (!self::verified($stat, $record)) {
                        continue;
                    }
                    // Read again: the number may have changed hands since the
                    // snapshot, and the snapshot is a whole /proc walk old.
                    $now = ProcessTree::stat($pid);
                    if ($now === null || $now['startTicks'] !== $stat['startTicks'] || !self::verified($now, $record)) {
                        continue;
                    }
                    $hit = $this->signal($pid) || $hit;
                    $signalled[$pid] = true;
                    break;
                }
            }
            if (!$hit) {
                break;
            }
        }

        return \array_keys($signalled);
    }

    /**
     * @param array{pid: int, state: string, ppid: int, pgid: int, sid: int, startTicks: int|null} $stat
     * @param array{pid: int, start: int, exit: string, scope: ?string, pty: ?int}                 $record
     */
    private static function verified(array $stat, array $record): bool
    {
        if ($stat['state'] === 'Z' || $stat['state'] === 'X' || $stat['startTicks'] === null || $stat['pid'] === \getmypid()) {
            return false;
        }
        if ($stat['sid'] !== $record['pid'] && $stat['sid'] !== $record['pty']) {
            return false;
        }
        if ($stat['startTicks'] < $record['start'] || ($stat['pid'] === $record['pid'] && $stat['startTicks'] !== $record['start'])) {
            return false;
        }
        $proc = '/proc/' . $stat['pid'];
        \clearstatcache(true, $proc);
        if (@\fileowner($proc) !== \posix_geteuid()) {
            return false;
        }
        $environ = @\file_get_contents($proc . '/environ');

        return \is_string($environ)
            && \in_array(BackgroundShellRegistry::EXIT_CODE_FILE_ENV . '=' . $record['exit'], \explode("\0", $environ), true);
    }

    private function signal(int $pid): bool
    {
        return $this->signal === null ? @\posix_kill($pid, 9) : ($this->signal)($pid, 9);
    }

    /** @return list<array{pid: int, start: int, exit: string, scope: ?string, pty: ?int}> */
    private function records(): array
    {
        $records = [];
        foreach (@\scandir($this->directory) ?: [] as $entry) {
            if (!\str_ends_with($entry, self::RECORD_SUFFIX)) {
                continue;
            }
            $record = $this->read(\substr($entry, 0, -\strlen(self::RECORD_SUFFIX)));
            if ($record !== null) {
                $records[] = $record;
            }
        }

        return $records;
    }

    /** @return array{pid: int, start: int, exit: string, scope: ?string, pty: ?int}|null */
    private function read(string $id): ?array
    {
        if (\preg_match('/^sh-[0-9a-f]{8}$/', $id) !== 1) {
            return null;
        }
        $raw = @\file_get_contents($this->directory . '/' . $id . self::RECORD_SUFFIX);
        $data = \is_string($raw) ? \json_decode($raw, true) : null;
        if (!\is_array($data)
            || !\is_int($data['pid'] ?? null) || $data['pid'] <= 1
            || !\is_int($data['start'] ?? null)
            || !\is_string($data['exit'] ?? null)
            // The record has to describe a shell of THIS directory; the path
            // before that may be spelled differently (a symlinked home).
            || !\str_ends_with($data['exit'], '/' . \basename($this->directory) . '/' . $id . '.exit')
        ) {
            return null;
        }
        // An interactive shell runs in a second session, led by the pid its
        // relay wrote down.
        $pty = (int) \trim((string) @\file_get_contents($this->directory . '/' . $id . '.pid'));

        return [
            'pid' => $data['pid'],
            'start' => $data['start'],
            'exit' => $data['exit'],
            'scope' => \is_string($data['scope'] ?? null) ? $data['scope'] : null,
            'pty' => $pty > 1 ? $pty : null,
        ];
    }

    /** @param resource $handle */
    private static function sameFile($handle, string $path): bool
    {
        \clearstatcache(true, $path);
        $opened = @\fstat($handle);
        $named = @\stat($path);

        return $opened !== false && $named !== false && $opened['ino'] === $named['ino'] && $opened['dev'] === $named['dev'];
    }
}
