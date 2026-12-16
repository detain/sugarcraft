<?php

declare(strict_types=1);

namespace SugarCraft\Top\Collect;

use SugarCraft\Core\Concerns\Mutable;

/**
 * The process table from /proc/[pid]/{stat,status,cmdline}.
 *
 * Mirrors aristocratos/btop Proc::collect (src/linux/btop_collect.cpp):
 *  - the denominator is the aggregate /proc/stat line's first 8 fields
 *    (user..steal, guest excluded), so cpu% = 100 × Δ(utime+stime) /
 *    Δcputimes is a share of the WHOLE machine; proc_per_core multiplies
 *    by the core count so one saturated thread reads 100%;
 *  - a pid seen for the first time has no previous cpu time and reads 0%
 *    (btop seeds cpu_t with the current value); the collector's very first
 *    scan has no interval at all and reads UNMEASURED;
 *  - mem = RSS pages × page size (btop: "can be inaccurate, but parsing
 *    smaps increases total cpu usage by ~20x");
 *  - name/cmd/user are read once per process and cached — only stat is
 *    re-read each tick. The cache key includes starttime so a recycled pid
 *    is recognised as a new process, not inherited history;
 *  - proc_filter_kernel drops kthreadd (pid 2) and its children.
 *
 * Races: any per-pid file that vanishes or comes back
 * malformed mid-scan skips that pid silently; the next scan re-snapshots.
 * The process name comes from stat's parenthesised comm, split on the LAST
 * ')' — a name may itself contain spaces and parentheses.
 *
 * User names: posix_getpwuid behind function_exists, cached
 * per uid for the collector's lifetime; without ext-posix (or for a uid
 * with no passwd entry) the numeric uid is shown, as btop does.
 *
 * Known risk, shared with btop/htop/ps: reading /proc/[pid]/cmdline takes
 * the target's mmap lock, so a process stuck holding it (e.g. in D state
 * mid page-fault on dead NFS) can block that read. It is paid once per
 * process lifetime here (cached with name/user), not every scan, which
 * bounds the exposure but cannot remove it from userspace. The blast
 * radius is NOT the same as btop's though (candy-top-037): btop wedges a
 * dedicated collector thread while its UI keeps ticking, this scan blocks
 * the single loop thread — no off-thread collector exists yet. What the
 * first-sight budget (candy-top-032) does bound is how many such reads a
 * tick volunteers into; removing the block itself needs the loop-driven
 * AsyncCommand lane, recorded as deferred work.
 *
 * Additions from open btop upstream PRs:
 *  - #1859: argv[0]'s basename offset is computed from the first
 *    NUL-delimited cmdline segment, before flattening (basenameOffset()).
 *    Deliberate deviation: when the whole cmdline is ONE segment
 *    containing a space and it is a rewritten title rather than a path —
 *    it does not start with '/', or its first space-delimited token ends
 *    with ':' (nginx "nginx: master process /usr/sbin/nginx", sshd
 *    "sshd: joe@pts/0") — only that first token is treated as the path;
 *    btop would cut those at the last '/' of the title ("0"). An absolute
 *    single segment is a path, possibly with a space in it: it is cut
 *    before its first " -" option when there is one (chrome joins its argv
 *    with spaces: "/opt/google/chrome/chrome --type=renderer
 *    --user-data-dir=/home/x" → "chrome"), else the whole segment gets the
 *    plain last-'/' rule (an argument-less "/opt/My App/app" → "app"). A
 *    space-joined absolute argv with a slashed non-option argument still
 *    cuts at that argument's last '/', as btop does;
 *  - #1823: /proc/[pid]/io read_bytes / write_bytes rates over the
 *    /proc/uptime delta (btop: Δbytes / max(0.1, Δuptime)). One extra
 *    open per pid per scan, so it is opt-in (withIo) — the view turns it
 *    on only when an IO column, an io sort or the detail view needs it.
 *    Unreadable (EACCES for other uids) → UNMEASURED, never 0;
 *  - #1873: the container from /proc/[pid]/cgroup (Cgroup::fromProcFile),
 *    cached with cmd/user — a process moved to another cgroup later keeps
 *    the first value, as in btop. KVM/QEMU guests too (engine
 *    "kvm", ContainerRef::$vm), from the same cgroup read plus the cmdline
 *    already read — no extra file per process.
 */
final class ProcList implements TunableProcList
{
    use Mutable;

    // Opt-ins (withPerCore / withFilterKernel / withDetail): the proc
    // panel re-applies proc_per_core, proc_filter_kernel and the detailed
    // pid from the CURRENT config before every scan; withDetail reads
    // /proc/[pid]/cwd (#1546), the io counters and the start time for that
    // one pid only (ProcSnapshot::$detail), and every scan reports MemTotal
    // (ProcSnapshot::$memTotal, the Mem% denominator).

    private const int KTHREADD = 2;

    /**
     * @param \Closure(int): ?string $userLookup uid → login name
     * @param array<int, array{start: int, cpuT: int, cmd: string, user: string, uid: int, argv0: int, container: ?ContainerRef, ioR?: int, ioW?: int}> $known
     * @param array<int, string> $users uid → resolved name cache
     * @param list<string>|null $pidNames raw /proc listing of the last scan (delta memo, candy-top-003)
     * @param list<int> $pidList filtered, sorted pids matching $pidNames
     */
    private function __construct(
        private readonly Paths $paths,
        private readonly \Closure $userLookup,
        private readonly bool $perCore,
        private readonly bool $filterKernel,
        private readonly int $pageSize,
        private readonly int $clkTck,
        private readonly ?int $previousTotal,
        private readonly array $known,
        private readonly array $users,
        private readonly bool $readIo = false,
        private readonly ?float $previousUptime = null,
        private readonly ?int $detailPid = null,
        private readonly int $scanBudgetUs = self::SCAN_BUDGET_US,
        private readonly array $pending = [],
        private readonly ?array $pidNames = null,
        private readonly array $pidList = [],
    ) {
    }

    /**
     * First-sight static reads (candy-top-032) may cost a scan at most this
     * many microseconds; stat/cpu/rss are ALWAYS read, so a budget-bitten
     * tick shows a real row with blank cmd/user for one tick, not a
     * missing one. $users/$known/pending are pid- and uid-space-bound:
     * monotonic but capped by the kernel's pid_max (candy-top-049).
     */
    public const int SCAN_BUDGET_US = 25_000;

    /** Test seam and tuning knob: rename the first-sight budget. */
    public function withScanBudget(int $microseconds): self
    {
        return $microseconds === $this->scanBudgetUs
            ? $this
            : $this->copy(['scanBudgetUs' => max(0, $microseconds)]);
    }

    /**
     * @param int|null $pageSize bytes per RSS page; null detects it from
     *                           /proc/self/smaps (btop: sysconf(_SC_PAGE_SIZE)), else 4096
     * @param (\Closure(int): ?string)|null $userLookup defaults to posix_getpwuid when ext-posix is loaded
     * @param bool $readIo read /proc/[pid]/io each scan (see withIo())
     */
    public static function new(
        ?Paths $paths = null,
        bool $perCore = false,
        bool $filterKernel = false,
        ?int $pageSize = null,
        int $clkTck = 100,
        ?\Closure $userLookup = null,
        bool $readIo = false,
    ): self {
        $paths ??= Paths::system();

        return new self(
            $paths,
            $userLookup ?? self::posixLookup(...),
            $perCore,
            $filterKernel,
            max(1, $pageSize ?? self::detectPageSize($paths)),
            max(1, $clkTck),
            null,
            [],
            [],
            $readIo,
        );
    }

    /**
     * Toggle the per-pid /proc/[pid]/io read (btop #1823). Off costs
     * nothing; on, rates appear from the second scan that reads io.
     */
    public function withIo(bool $readIo): self
    {
        return $readIo === $this->readIo ? $this : $this->copy(['readIo' => $readIo]);
    }

    /**
     * btop proc_per_core (the `c` key): cpu as a share of ONE core instead
     * of the whole machine. Takes effect from the next scan; the per-pid
     * baselines carry over, so there is no unmeasured gap.
     */
    public function withPerCore(bool $perCore): self
    {
        return $perCore === $this->perCore ? $this : $this->copy(['perCore' => $perCore]);
    }

    /** btop proc_filter_kernel: drop kthreadd (pid 2) and its children. */
    public function withFilterKernel(bool $filterKernel): self
    {
        return $filterKernel === $this->filterKernel ? $this : $this->copy(['filterKernel' => $filterKernel]);
    }

    /**
     * Read the detailed-view extras ({@see ProcDetail}: cwd #1546, elapsed,
     * io totals) for `$pid` on every scan; null stops. Only that one pid
     * pays the extra reads (btop Proc::_collect_details).
     */
    public function withDetail(?int $pid): self
    {
        return $pid === $this->detailPid ? $this : $this->copy(['detailPid' => $pid]);
    }

    /**
     * @return array{0: ProcSnapshot, 1: self}
     */
    public function sample(): array
    {
        [$total, $coreCount] = $this->readCpuTimes();
        $uptime = $this->readUptime();
        $interval = $total !== null && $this->previousTotal !== null ? max(1, $total - $this->previousTotal) : null;
        $ioSeconds = $this->readIo && $uptime >= 0.0 && $this->previousUptime !== null ? max(0.1, $uptime - $this->previousUptime) : null;
        $multiplier = $this->perCore ? max(1, $coreCount) : 1;

        $known = [];
        $users = $this->users;
        $processes = [];
        $detail = null;

        $root = $this->paths->proc();
        $scanStart = hrtime(true);
        $budgetSpent = false;
        $pendingNew = [];
        [$pidNames, $pidList] = $this->scanPids($root);
        foreach ($pidList as $i => $pid) {
            $dir = $root . '/' . $pid;

            $stat = self::parseStat(Read::file($dir . '/stat'));
            if ($stat === null) {
                continue; // exited between scandir and open, or truncated
            }
            if ($this->filterKernel && ($pid === self::KTHREADD || $stat['ppid'] === self::KTHREADD)) {
                continue;
            }

            $cached = $this->known[$pid] ?? null;
            if ($cached === null || $cached['start'] !== $stat['start'] || isset($this->pending[$pid])) {
                // The self-budget (candy-top-032): at a thousand-plus pids
                // the first-sight reads pushed scans past the project's
                // own 50 ms frame budget, so static columns are read at
                // most SCAN_BUDGET_US per scan and everything the budget
                // could not pay for is deferred to a later tick — the row
                // itself is never dropped (cpu/rss come from stat).
                if (!$budgetSpent && ($i & 63) === 63 && (hrtime(true) - $scanStart) / 1000 >= $this->scanBudgetUs) {
                    $budgetSpent = true;
                }
                if ($budgetSpent) {
                    $pendingNew[$pid] = true;
                    $cached = ['start' => $stat['start'], 'cpuT' => $stat['cpuT'],
                        'cmd' => '', 'user' => '', 'uid' => -1, 'argv0' => 0, 'container' => null];
                } else {
                    $info = $this->readStatic($dir, $users);
                    if ($info === null) {
                        continue;
                    }
                    $cached = ['start' => $stat['start'], 'cpuT' => $stat['cpuT']] + $info;
                }
            }

            $cpu = Sentinel::UNMEASURED;
            if ($interval !== null) {
                $raw = round($multiplier * 1000.0 * ($stat['cpuT'] - $cached['cpuT']) / $interval) / 10.0;
                $cpu = max(0.0, min(100.0 * max(1, $coreCount), $raw));
            }
            $lifetime = $uptime >= 0.0 ? $uptime * $this->clkTck - $stat['start'] : -1.0;
            $cumulative = $uptime >= 0.0 ? 100.0 * $stat['cpuT'] / max(1.0, $lifetime) : Sentinel::UNMEASURED;

            $io = [Sentinel::UNMEASURED, Sentinel::UNMEASURED, Sentinel::UNMEASURED_INT, Sentinel::UNMEASURED_INT];
            if ($this->readIo) {
                [$ioR, $ioW] = self::parseIo(Read::file($dir . '/io'));
                $io = [
                    self::rate($ioR, $cached['ioR'] ?? null, $ioSeconds),
                    self::rate($ioW, $cached['ioW'] ?? null, $ioSeconds),
                    $ioR,
                    $ioW,
                ];
                $cached['ioR'] = $ioR;
                $cached['ioW'] = $ioW;
            } else {
                unset($cached['ioR'], $cached['ioW']);
            }

            if ($pid === $this->detailPid) {
                $detail = $this->readDetail($pid, $dir, $stat['start'], $uptime, $this->readIo ? [$io[2], $io[3]] : null);
            }

            $known[$pid] = ['cpuT' => $stat['cpuT']] + $cached;
            $processes[] = new Process(
                $pid,
                $stat['ppid'],
                $stat['name'],
                $cached['cmd'],
                $cached['user'],
                $cached['uid'],
                $stat['state'],
                $stat['threads'],
                $stat['nice'],
                $stat['rss'] * $this->pageSize,
                $cpu,
                $cumulative,
                $cached['argv0'],
                $io[0],
                $io[1],
                $io[2],
                $io[3],
                $cached['container'],
            );
        }

        return [
            new ProcSnapshot($processes, $coreCount, $this->readMemTotal(), $detail),
            $this->copy([
                'previousTotal' => $total ?? $this->previousTotal,
                'known' => $known,
                'users' => $users,
                'previousUptime' => $uptime >= 0.0 ? $uptime : null,
                'pending' => $pendingNew,
                'pidNames' => $pidNames,
                'pidList' => $pidList,
            ]),
        ];
    }

    /**
     * @param array{0: int, 1: int}|null $io the io counters this scan already read, null to read them here
     */
    private function readDetail(int $pid, string $dir, int $start, float $uptime, ?array $io): ProcDetail
    {
        $cwd = @readlink($dir . '/cwd');
        [$read, $write] = $io ?? self::parseIo(Read::file($dir . '/io'));

        return new ProcDetail(
            $pid,
            $cwd === false ? null : $cwd,
            $uptime >= 0.0 ? max(0.0, $uptime - $start / $this->clkTck) : Sentinel::UNMEASURED,
            $read,
            $write,
        );
    }

    /** MemTotal in bytes — the Mem% denominator (btop Mem::get_totalMem). */
    private function readMemTotal(): int
    {
        $raw = Read::file($this->paths->proc('meminfo'));

        return $raw !== null && preg_match('/^MemTotal:\s+(\d+)\s*kB/m', $raw, $m) === 1
            ? (int) $m[1] * 1024
            : Sentinel::UNMEASURED_INT;
    }

    /**
     * @param array<string, mixed> $o constructor arguments to override
     */
    private function copy(array $o): self
    {
        return $this->mutate($o);
    }

    /**
     * The numeric /proc entries in ascending pid order. Cheaper than
     * Read::entries (no natsort over every entry, no array_filter closure),
     * which matters at a thousand-plus pids per scan. The filtered, sorted
     * list is additionally memoized across scans (candy-top-003): when the
     * raw directory listing replays unchanged — the steady state the proc
     * box sees on most ticks — the digit-filter walk and the numeric sort
     * are skipped. The memo covers the LIST only; the scan law is
     * untouched: stat/cpu/rss are still read for every live pid on every
     * tick, so no column can go stale on a reused scan. A changed readdir
     * order merely misses the memo — the rebuilt list is sorted from the
     * raw names, so ordering never depends on replay history.
     *
     * @return array{0: list<string>|null, 1: list<int>} raw names (null on unreadable dir) + sorted pids
     */
    private function scanPids(string $root): array
    {
        $names = @scandir($root, SCANDIR_SORT_NONE);
        if ($names === false) {
            return [null, []];
        }
        if ($names === $this->pidNames) {
            return [$names, $this->pidList];
        }
        $pids = [];
        foreach ($names as $name) {
            if (ctype_digit($name)) {
                $pids[] = (int) $name;
            }
        }
        sort($pids, SORT_NUMERIC);

        return [$names, $pids];
    }

    /**
     * @return array{name: string, state: string, ppid: int, cpuT: int, nice: int, threads: int, start: int, rss: int}|null
     */
    private static function parseStat(?string $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        $open = strpos($raw, '(');
        $close = strrpos($raw, ')');
        if ($open === false || $close === false || $close < $open) {
            return null;
        }
        // Fields after "pid (comm) ": state is field 3, so index = field − 3.
        $f = explode(' ', trim(substr($raw, $close + 2)));
        if (count($f) < 22) {
            return null;
        }

        return [
            'name' => substr($raw, $open + 1, $close - $open - 1),
            'state' => $f[0],
            'ppid' => (int) $f[1],
            'cpuT' => (int) $f[11] + (int) $f[12],
            'nice' => (int) $f[16],
            'threads' => (int) $f[17],
            'start' => (int) $f[19],
            'rss' => max(0, (int) $f[21]),
        ];
    }

    /**
     * btop #1859 Tools::command_basename_offset over the raw argv[0]:
     * "" / "firefox" / "/" / "/usr/bin/" → 0, "./firefox" → 2,
     * "../bin/firefox" → 7, "/usr/bin/firefox" → 9. Byte offset.
     */
    public static function basenameOffset(string $argv0): int
    {
        $slash = strrpos($argv0, '/');
        if ($slash === false || $slash === strlen($argv0) - 1) {
            return 0;
        }

        return $slash + 1;
    }

    /**
     * read_bytes / write_bytes from a /proc/[pid]/io body; UNMEASURED_INT
     * for each one missing or the file unreadable.
     *
     * @return array{0: int, 1: int}
     */
    private static function parseIo(?string $raw): array
    {
        if ($raw === null) {
            return [Sentinel::UNMEASURED_INT, Sentinel::UNMEASURED_INT];
        }
        return [self::ioField($raw, 'read_bytes:'), self::ioField($raw, 'write_bytes:')];
    }

    /** One `key: N` counter at a line start (no regex: this runs per pid per scan). */
    private static function ioField(string $raw, string $key): int
    {
        if (str_starts_with($raw, $key)) {
            $at = strlen($key);
        } elseif (($line = strpos($raw, "\n" . $key)) !== false) {
            $at = $line + 1 + strlen($key);
        } else {
            return Sentinel::UNMEASURED_INT;
        }
        $digits = ltrim(substr($raw, $at, 24), " \t");
        $len = strspn($digits, '0123456789');

        return $len === 0 ? Sentinel::UNMEASURED_INT : (int) substr($digits, 0, $len);
    }

    /** Δcounter / Δseconds; a counter that went backwards reads 0 (btop). */
    private static function rate(int $now, ?int $before, ?float $seconds): float
    {
        if ($seconds === null || $before === null || $before < 0 || $now < 0) {
            return Sentinel::UNMEASURED;
        }

        return $now >= $before ? ($now - $before) / $seconds : 0.0;
    }

    /**
     * cmdline + Uid + cgroup, read once per process lifetime.
     *
     * @param array<int, string> $users uid → name cache, extended in place
     * @return array{cmd: string, user: string, uid: int, argv0: int, container: ?ContainerRef}|null
     */
    private function readStatic(string $dir, array &$users): ?array
    {
        $cmdline = Read::file($dir . '/cmdline');
        $status = Read::file($dir . '/status');
        if ($cmdline === null || $status === null || preg_match('/^Uid:\s+(\d+)/m', $status, $m) !== 1) {
            return null;
        }
        $uid = (int) $m[1];
        if (!isset($users[$uid])) {
            $users[$uid] = ($this->userLookup)($uid) ?? (string) $uid;
        }
        // NUL-separated argv; kernel threads have an empty cmdline. btop caps at 1000.
        $cmd = substr(rtrim(str_replace("\0", ' ', $cmdline)), 0, 1000);
        $segments = explode("\0", rtrim($cmdline, "\0"));
        $argv0 = $segments[0];
        if (count($segments) === 1 && str_contains($argv0, ' ')) {
            $first = explode(' ', $argv0, 2)[0];
            if (!str_starts_with($argv0, '/') || str_ends_with($first, ':')) {
                $argv0 = $first; // rewritten argv: a title, not a path
            } elseif (($dash = strpos($argv0, ' -')) !== false) {
                $argv0 = substr($argv0, 0, $dash); // space-joined argv (chrome): the path ends before the first option
            }
        }
        $offset = self::basenameOffset($argv0);

        return [
            'cmd' => $cmd,
            'user' => $users[$uid],
            'uid' => $uid,
            'argv0' => $offset < strlen($cmd) ? $offset : 0,
            'container' => Cgroup::fromProcFile(Read::file($dir . '/cgroup'), $cmdline),
        ];
    }

    /**
     * @return array{0: int|null, 1: int} [aggregate cputimes (first 8 fields), core count]
     */
    private function readCpuTimes(): array
    {
        $raw = Read::file($this->paths->proc('stat'));
        if ($raw === null) {
            return [null, 0];
        }
        $total = null;
        $cores = 0;
        foreach (explode("\n", $raw) as $line) {
            if (str_starts_with($line, 'cpu ')) {
                $fields = preg_split('/\s+/', trim(substr($line, 4))) ?: [];
                $total = array_sum(array_map('intval', array_slice($fields, 0, 8)));
            } elseif (str_starts_with($line, 'cpu') && isset($line[3]) && ctype_digit($line[3])) {
                $cores++;
            }
        }

        return [$total, $cores];
    }

    private function readUptime(): float
    {
        $first = explode(' ', Read::line($this->paths->proc('uptime')) ?? '')[0];

        return is_numeric($first) ? (float) $first : Sentinel::UNMEASURED;
    }

    /**
     * PHP has no sysconf(), and RSS in /proc/[pid]/stat is in pages: 4096
     * is wrong on 16K/64K-page arm64 and ppc64 kernels, inflating or
     * shrinking every MEM column. The first mapping in our own smaps names
     * the kernel page size; only its head is read, never the whole file.
     */
    private static function detectPageSize(Paths $paths): int
    {
        $handle = @fopen($paths->proc('self/smaps'), 'r');
        if ($handle === false) {
            return 4096;
        }
        try {
            for ($i = 0; $i < 64 && ($line = fgets($handle)) !== false; $i++) {
                if (preg_match('/^KernelPageSize:\s+(\d+)\s+kB/', $line, $m) === 1 && (int) $m[1] > 0) {
                    return (int) $m[1] * 1024;
                }
            }
        } finally {
            fclose($handle);
        }

        return 4096;
    }

    private static function posixLookup(int $uid): ?string
    {
        if (!function_exists('posix_getpwuid')) {
            return null;
        }
        $entry = @posix_getpwuid($uid);

        return is_array($entry) && $entry['name'] !== '' ? $entry['name'] : null;
    }
}
