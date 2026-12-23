<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support;

use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Providers\ClaudeCodeInvocation;
use SugarCraft\Code\Providers\CodexInvocation;

/**
 * The temp files a forked tool child hands its result back through, and the
 * only place that knows how they are named, created and cleaned up.
 *
 * Two independent dispatchers use this IPC — {@see \SugarCraft\Code\Runtime}'s
 * concurrent groups (`sc_runtime_tool_*.bin`, `serialize()`d) and
 * {@see \SugarCraft\Code\Chat}'s own tool batches (`sc_chat_tool_*.json`) —
 * and both had the same two problems, which is why the fix lives here rather
 * than twice over in each of them.
 *
 * **They were world-readable.** `file_put_contents()` creates at 0666 minus
 * the ambient umask, i.e. 0664 on a normal box, and the payload is a whole
 * {@see \SugarCraft\Code\Tools\ToolResult}: file bodies, grep hits, fetched
 * pages. `/tmp` is world-listable, so an unguessable filename is not a
 * substitute for a mode. {@see write()} creates at 0600 by narrowing the umask
 * around the create rather than `chmod()`-ing afterwards — the chmod ordering
 * leaves a window in which the payload is on disk and readable.
 *
 * **They leaked forever on cancel.** Each dispatcher unlinks a payload when it
 * collects it — and, since round 45, on its abandon paths too: the Runtime
 * discards degraded-reservation and settled-uncollected payloads in its
 * unwind, {@see \SugarCraft\Code\Runtime::executeConcurrently()} and its
 * collect side included. Collection and discards are all in-process, which is
 * the half this paragraph used to overstate as the only unlink either
 * dispatcher has (E140 corrects the wording, not the conclusion): none of it
 * runs when the completion child is SIGKILLed out from under the group — an
 * Escape-Escape cancel, or {@see \SugarCraft\Code\Backend\EngineBackend}'s
 * idle timeout — because the orphaned tool grandchildren keep running and
 * write payloads nobody is left to collect. {@see sweep()} is the reaper of
 * last resort for exactly those — and, since it is the only reaper this
 * program has, for {@see HOOK_PAYLOAD_PREFIX} as well.
 *
 * @see \SugarCraft\Code\Tools\ParallelSafe for the orphan lifecycle itself
 */
final class ToolIpcFiles
{
    /** {@see \SugarCraft\Code\Runtime::executeConcurrently()}'s payloads. */
    public const RUNTIME_PREFIX = 'sc_runtime_tool_';

    /** {@see \SugarCraft\Code\Chat::forkToolCalls()}'s payloads. */
    public const CHAT_PREFIX = 'sc_chat_tool_';

    /**
     * {@see \SugarCraft\Code\Hooks\ScriptHook}'s payload files — the same
     * class of leak from a different direction, which is why they are swept
     * here rather than given a reaper of their own.
     *
     * These are NOT written by this class: `ScriptHook` makes them with
     * `tempnam()` and deletes them in a `finally` that covers every in-process
     * exit it has, the timeout and the SIGKILL escalation included (measured:
     * zero left behind over a full suite run). What no `finally` covers is the
     * process dying under it — a SIGKILL to candy-code itself, or a PHP fatal
     * — and what is stranded then is a 0600 copy of the tool call's arguments
     * in a world-listable directory, with nothing that would ever reap it.
     */
    public const HOOK_PAYLOAD_PREFIX = 'crush-hook-payload-';

    /**
     * Written first and renamed into place, because rename(2) is atomic within
     * a filesystem: a child SIGKILLed mid-write must not leave a
     * half-serialized payload the parent could read back as a truncated
     * result.
     */
    private const PARTIAL_SUFFIX = '.partial';

    /**
     * How old an abandoned payload must be before {@see sweep()} will remove
     * it.
     *
     * The cutoff has one job: never delete a file belonging to a LIVE run,
     * including another candy-code process on the same box, whose files this
     * process cannot tell apart from its own. Age is the only signal available
     * for that, and the margin is deliberately enormous relative to the real
     * window. A payload exists from the instant its child finishes writing
     * until its parent reaps it — microseconds in the normal case, and bounded
     * above in the worst case by the dispatcher that owns it:
     * {@see \SugarCraft\Code\Runtime}'s 90s group deadline,
     * {@see \SugarCraft\Code\Chat}'s 30s tool timeout, and above both
     * `EngineBackend::COMPLETE_TIMEOUT_SECONDS` (120s of silence). An hour is
     * ~30x the largest of those — every figure in this sentence is
     * re-derived from the live constants by
     * {@see \SugarCraft\Code\Tests\Config\DocFigureProseDriftTest::testStalePayloadCutoffProseSurvivesItsConstants()},
     * so moving a budget without moving the prose reddens there. A file
     * this old cannot belong to anything
     * still waiting for it, while nothing short of an hour is ever gained by
     * sweeping sooner — these are bytes in `/tmp`, not a resource under
     * contention.
     */
    private const STALE_AFTER_SECONDS = 3600;

    /** Age at which a stranded provider spill file (system prompt, Codex schema) is reaped. */
    private const STALE_SPILL_AFTER_SECONDS = 86400;

    /**
     * S_IFMT / S_IFREG, spelled out because PHP exposes neither: a planted
     * symlink or a directory wearing one of our prefixes is left strictly
     * alone. We are cleaning up after ourselves, not policing `/tmp`.
     */
    private const STAT_TYPE_MASK = 0o170000;

    private const STAT_REGULAR_FILE = 0o100000;

    /**
     * (M-1) How long an `sc_pool_*` directory must have been untouched before
     * the liveness gate is even consulted. Mirrors
     * {@see BackgroundSupervisor::STALE_IPC_DIR_SECONDS}'s reasoning — age is
     * a courtesy filter for a shared `/tmp`, the authority is (pid, start)
     * identity — and mirrors {@see STALE_AFTER_SECONDS}'s one-hour figure so
     * the two temp sweeps an operator reasons about agree on what "ancient"
     * means.
     */
    private const STALE_POOL_DIR_SECONDS = 3600;

    /** S_IFDIR, spelled out for the same reason as {@see STAT_TYPE_MASK}. */
    private const STAT_DIRECTORY = 0o40000;

    /**
     * {@see sweepOnce()}'s latch. Per-process, and a forked child gets a fresh
     * copy — harmless, because a sweep is idempotent and the child never
     * reaches the startup path that calls it.
     */
    private static bool $swept = false;

    /**
     * Paths {@see reserve()} has handed out since {@see recordReservations()}
     * armed the ledger, or null when it is not armed -- which is production,
     * always, so a long session pays nothing for this at all.
     *
     * A payload's name is `prefix . bin2hex(random_bytes(8))`: it carries no
     * pid, no run id, nothing that ties a file to the process that reserved
     * it. {@see STALE_AFTER_SECONDS} records that as a deliberate constraint
     * rather than an oversight -- `sweep()` attributes by AGE precisely
     * because identity is not recoverable from a file lying in a shared
     * `/tmp`.
     *
     * The one place identity does exist is the parent that chose the name,
     * and that is here. A ledger written at reservation time is therefore the
     * only way a caller can ask "did the payloads *I* reserved get collected"
     * instead of the much weaker "did any `sc_chat_tool_*` file appear in the
     * temp dir while I was running", which a sibling process on the same box
     * answers yes to.
     *
     * @var list<string>|null
     */
    private static ?array $reserved = null;

    /**
     * Arm or disarm the reservation ledger, clearing it either way.
     *
     * This exists for the test suite, in the same spirit as {@see sweep()}'s
     * `$dir` parameter: {@see \SugarCraft\Code\Tests\ChatTest} strands a
     * payload if any of its tests drops the Cmd that collects one, and the
     * only honest way to detect that is to compare against the paths this
     * process actually reserved.
     *
     * Off by default and never armed in production: nothing on a real run
     * calls this, so `reserve()` keeps appending to nothing.
     */
    public static function recordReservations(bool $record): void
    {
        self::$reserved = $record ? [] : null;
    }

    /**
     * Every path handed out by {@see reserve()} since the ledger was armed,
     * collected or not.
     *
     * {@see strandedReservations()} answers "did anything leak"; this answers
     * "was there anything that COULD have leaked". A leak detector needs both,
     * because the empty-set answer is ambiguous on its own: a run that reserved
     * nothing at all -- a dispatcher that stopped forking, a fixture that
     * stopped producing parallel-safe calls, a `pcntl` skip -- is
     * indistinguishable from a run that reserved and cleaned up perfectly, and
     * only the second one is the thing under test. A caller that asserts
     * "stranded is empty" without also asserting "reservations is not" has a
     * detector that passes hardest when it is looking at nothing.
     *
     * THE SAME AMBIGUITY LIVES HERE, one level down, and saying so is the
     * point: an UNARMED ledger and an armed-but-empty one both answer `[]`, so
     * a caller who forgets {@see recordReservations()} gets an empty answer
     * from this method and from {@see strandedReservations()} alike. That is
     * why the useful assertion is a POSITIVE count -- `assertSame(3, …)` fails
     * on a forgotten arm, `assertSame([], …)` does not. Left as an ambiguity
     * rather than closed with a third method or an exception because every
     * caller is a test that arms in `setUp()` and asserts a known count, and a
     * throwing accessor would turn "this suite forgot to arm" into a fatal in
     * production code that production never calls. Pinned by
     * {@see \SugarCraft\Code\Tests\Support\ToolIpcFilesTest::testAnUnarmedLedgerAndAnEmptyArmedOneAreIndistinguishable()}.
     *
     * @return list<string>
     */
    public static function reservations(): array
    {
        return self::$reserved ?? [];
    }

    /**
     * Of the paths reserved since the ledger was armed, those still on disk --
     * either the payload itself or the `.partial` a child SIGKILLed mid-write
     * leaves beside it.
     *
     * Attribution is by identity, not by window. A file this process did not
     * reserve cannot enter this list whatever else is happening in the temp
     * dir, so a concurrent `candy-code` run (or a sibling test lane) is
     * structurally incapable of turning this into a false positive. The
     * converse residual is worth stating: this can only see payloads whose
     * path came from {@see reserve()} IN THIS PROCESS. That covers every one
     * of them today -- the two dispatchers are the only callers
     * ({@see \SugarCraft\Code\Chat::forkToolCalls()},
     * {@see \SugarCraft\Code\Runtime::executeConcurrently()}) and both go
     * through here -- and a `pcntl_fork()` child is covered too, because the
     * parent reserves the name before the fork. A payload written by a
     * SEPARATE process this suite spawns is not, and that is the deliberate
     * trade: those are exactly the files nothing can distinguish from another
     * developer's.
     *
     * @return list<string>
     */
    public static function strandedReservations(): array
    {
        $stranded = [];

        foreach (self::$reserved ?? [] as $path) {
            foreach ([$path, $path . self::PARTIAL_SUFFIX] as $candidate) {
                if (file_exists($candidate)) {
                    $stranded[] = $candidate;
                }
            }
        }

        sort($stranded);

        return $stranded;
    }

    /**
     * Reserve a payload path. Nothing is created here: the name is chosen in
     * the PARENT, before the fork, so both sides agree on it, and only the
     * child ever writes.
     *
     * The path is recorded when {@see recordReservations()} has armed the
     * ledger, so a caller can later ask which of its OWN payloads went
     * uncollected -- see {@see strandedReservations()}.
     */
    public static function reserve(string $prefix, string $extension): string
    {
        $path = sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(8)) . '.' . $extension;

        if (self::$reserved !== null) {
            self::$reserved[] = $path;
        }

        return $path;
    }

    /**
     * Write one payload, privately and atomically. Runs in the forked child.
     *
     * The umask narrowing (rather than a `chmod()` after the fact) is what
     * makes 0600 true for the whole life of the bytes; `rename()` preserves
     * the mode, so the visible file is 0600 too. Changing the umask is
     * process-global, but this runs in a child whose entire remaining job is
     * this write — and it is restored regardless, so the in-process fallback
     * path a fork failure degrades to cannot inherit it either.
     */
    public static function write(string $file, string $payload): bool
    {
        $partial = $file . self::PARTIAL_SUFFIX;

        $previous = umask(0o077);

        try {
            if (@file_put_contents($partial, $payload) === false) {
                return false;
            }
        } finally {
            umask($previous);
        }

        return @rename($partial, $file);
    }

    /**
     * Drop a payload and any partial sibling left beside it — the normal,
     * successful end of one child's IPC, called by whoever collected it.
     */
    public static function discard(string $file): void
    {
        @unlink($file);
        @unlink($file . self::PARTIAL_SUFFIX);
    }

    /**
     * Sweep at process start, at most once. Wired into
     * {@see \SugarCraft\Code\Cli\Bootstrap::backend()} /
     * {@see \SugarCraft\Code\Cli\Bootstrap::backendFor()}, which every real
     * run passes through exactly once.
     *
     * Startup is the only moment with a guarantee worth having: the files that
     * leak are the ones whose owning process was killed, so the owner can
     * never clean them up itself and no amount of in-run diligence would find
     * them.
     *
     * $dir exists for the test suite. Production passes nothing and sweeps the
     * real `sys_get_temp_dir()`; a suite whose many test files all reach
     * {@see \SugarCraft\Code\Cli\Bootstrap::backend()} would otherwise have
     * whichever of them ran first spend the process's one sweep on the
     * developer's actual `/tmp`. Spending the latch up front on a throwaway
     * directory (tests/bootstrap.php) leaves nothing for a test to spend on the
     * real one. `TMPDIR` cannot do this job — PHP resolves and caches
     * `sys_get_temp_dir()` once per process.
     */
    public static function sweepOnce(?string $dir = null): int
    {
        if (self::$swept) {
            return 0;
        }

        self::$swept = true;

        // The `/bg` daemons' private IPC directories are reaped here too
        // (audit BG-2): same moment, same reason — their owner (the TUI that
        // spawned them) may have exited before they finished, leaving nobody
        // to clean up. Kept out of sweep()'s prefix list because those are
        // DIRECTORIES with a liveness rule of their own, and sweep() never
        // touches a directory. M-1 adds the pool directories for the same
        // three reasons: also directories, also with a liveness rule of their
        // own (theirs is (pid, start) identity; age alone could strand a live
        // idle pool's results), also invisible to every other reaper until now.
        return self::sweep($dir)
            + BackgroundSupervisor::sweepStaleIpcDirs($dir)
            + self::sweepStalePoolDirs($dir)
            + UnixSocketPath::sweep();
    }

    /**
     * Remove abandoned payloads from $dir, returning how many were unlinked.
     *
     * All five prefixes — the three tool-result/hook ones (an hour) and the two
     * provider spill ones (a >64 KiB system prompt, a Codex output schema; a
     * day) — and the `.partial` siblings of the two this class writes, because
     * a cancel strands either dispatcher's shape and a killed process strands a
     * hook's. Deliberately conservative: only regular files, only ones this uid
     * owns, only ones older than $olderThanSeconds (default: the prefix's own
     * age above) — a sweep that
     * deleted a live run's payload would turn a leak into a lost tool result.
     *
     * The uid compared is the EFFECTIVE one, because that is the uid the kernel
     * itself checks when the `unlink()` below actually runs: under setuid the
     * real uid would have this filter accepting files the syscall then refuses,
     * and skipping files the syscall would happily remove. The filter is
     * skipped entirely on a posix-less build — it is a courtesy to other users
     * of a shared `/tmp`, not the safety property. That is carried by the three
     * constraints which always apply: our own prefix, older than the cutoff,
     * and a regular file by `lstat()` (so a symlink is never followed and a
     * planted one is never removed).
     */
    public static function sweep(?string $dir = null, ?int $olderThanSeconds = null): int
    {
        $dir ??= sys_get_temp_dir();
        // ROOTFIX: a sweep never runs at '/' or an unresolvable base. The flat
        // file layout needs no sentinel (production /tmp would carry none and
        // the prefix+uid+age filter is the authority here); the containment
        // check below adds the escape-proof entry test on top.
        if (!SafeDelete::baseIsSane($dir)) {
            return 0;
        }
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : null;
        $now = time();

        $removed = 0;
        // The provider spill files (a >64 KiB system prompt, a Codex output
        // schema) are handed to a long-lived child CLI by path, so they get a
        // day, not an hour: a file that old cannot belong to a live turn.
        $prefixes = [
            self::RUNTIME_PREFIX => self::STALE_AFTER_SECONDS,
            self::CHAT_PREFIX => self::STALE_AFTER_SECONDS,
            self::HOOK_PAYLOAD_PREFIX => self::STALE_AFTER_SECONDS,
            ClaudeCodeInvocation::SYSTEM_PROMPT_FILE_PREFIX => self::STALE_SPILL_AFTER_SECONDS,
            CodexInvocation::OUTPUT_SCHEMA_FILE_PREFIX => self::STALE_SPILL_AFTER_SECONDS,
        ];
        foreach ($prefixes as $prefix => $defaultCutoff) {
            $cutoff = $olderThanSeconds ?? $defaultCutoff;
            foreach (glob($dir . '/' . $prefix . '*') ?: [] as $path) {
                $stat = @lstat($path);
                if ($stat === false || ($stat['mode'] & self::STAT_TYPE_MASK) !== self::STAT_REGULAR_FILE) {
                    continue;
                }

                if ($uid !== null && $stat['uid'] !== $uid) {
                    continue;
                }

                // A future mtime (clock skew, a restored backup) reads as
                // age <= 0 and is left alone rather than treated as ancient.
                if ($now - (int) $stat['mtime'] < $cutoff) {
                    continue;
                }

                // ROOTFIX: belt-braces over the lstat regular-file check — the
                // name must resolve inside $dir. A hardlinked alias still
                // passes (it is genuinely a plain file here), which is correct.
                if (!SafeDelete::deletable($path, $dir)) {
                    continue;
                }

                if (@unlink($path)) {
                    $removed++;
                }
            }
        }

        return $removed;
    }

    /**
     * (M-1) Startup reaper for `sc_pool_*` IPC directories whose owning pool
     * process is gone, returning how many directories were removed.
     *
     * An {@see \SugarCraft\Code\Agents\AgentWorkerPool} builds these to hand
     * agent results between parent and forked children, and its destructor
     * empties them — but a SIGKILLed or fatally interrupted host process runs
     * no destructor, and until now no sweep covered the prefix: {@see sweep()}
     * only unlinks flat FILES, and
     * {@see \SugarCraft\Code\Background\BackgroundSupervisor::sweepStaleIpcDirs()}
     * only knew the `bg_*` daemons' directories. Killed daemons of THIS kind
     * stranded their IPC directories forever, one per process, in /tmp.
     *
     * Conservative in every way {@see sweepStaleIpcDirs()} is — real directory
     * by `lstat`, exact name shape, effective-uid ownership, sentinel
     * authority, all-regular entries, future-mtime immunity — plus the one
     * fact the bg walk does not need and the pool shape makes load-bearing:
     * the directory NAME carries a pid, and pids are recycled. The sentinel's
     * content is the owner's kernel start time, so liveness is judged by
     * {@see Daemonize::isSameProcess()} — the same (pid, startTicks) identity
     * idiom the daemon watchdog uses — which cannot be fooled by a stranger
     * process inheriting the dead owner's number. A live owner's directory is
     * left whole no matter how idle its mtimes look.
     *
     * @param string|null $dir The temp directory to scan; production passes
     *        nothing. Tests pass a throwaway directory, as with {@see sweep()}.
     */
    public static function sweepStalePoolDirs(?string $dir = null, ?int $olderThanSeconds = null): int
    {
        $dir ??= sys_get_temp_dir();
        if (!SafeDelete::baseIsSane($dir)) {
            return 0;
        }
        $cutoff = $olderThanSeconds ?? self::STALE_POOL_DIR_SECONDS;
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : null;
        $now = time();
        $nameShape = '/^' . preg_quote(AgentWorkerPool::RESULT_DIR_PREFIX, '/') . '(\d+)_([0-9a-f]+)$/';

        $removed = 0;
        foreach (glob($dir . '/' . AgentWorkerPool::RESULT_DIR_PREFIX . '*', GLOB_NOSORT) ?: [] as $path) {
            if (preg_match($nameShape, basename($path), $name) !== 1) {
                continue;
            }

            clearstatcache(true, $path);
            $stat = @lstat($path);
            if ($stat === false
                || ($stat['mode'] & self::STAT_TYPE_MASK) !== self::STAT_DIRECTORY
                || ($uid !== null && $stat['uid'] !== $uid)
            ) {
                continue;
            }

            // Only the creator's stamp authorises emptying the directory; a
            // pre-stamp directory (an older binary's, or a refused stamp) is
            // the disclosed leak it always was, never a prune on suspicion.
            if (!SafeDelete::carriesSentinel($path)) {
                continue;
            }

            $newest = (int) $stat['mtime'];
            $entries = [];
            $ours = true;
            foreach (@scandir($path) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $entryStat = @lstat($path . '/' . $entry);
                if ($entryStat === false
                    || ($entryStat['mode'] & self::STAT_TYPE_MASK) !== self::STAT_REGULAR_FILE
                ) {
                    $ours = false;
                    break;
                }
                $newest = max($newest, (int) $entryStat['mtime']);
                $entries[] = $path . '/' . $entry;
            }

            if (!$ours || $now - $newest < $cutoff) {
                continue;
            }

            // The age gate earned nothing on its own here: an interactive
            // pool can idle past an hour WITH its owner alive, and results in
            // flight are not a stranger's garbage. Liveness is the lock that
            // makes the age gate safe to act on.
            $marker = rtrim($path, '/') . '/' . SafeDelete::SENTINEL;
            $recordedStart = trim((string) @file_get_contents($marker));
            if (Daemonize::isSameProcess(
                (int) $name[1],
                $recordedStart === '' ? null : (int) $recordedStart,
            )) {
                continue;
            }

            foreach ($entries as $entry) {
                @unlink($entry);
            }
            if (@rmdir($path)) {
                $removed++;
            }
        }

        return $removed;
    }
}
