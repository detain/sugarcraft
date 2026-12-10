<?php

declare(strict_types=1);

namespace SugarCraft\Git;

use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Async\ChildResult;
use SugarCraft\Async\ChildRun;
use SugarCraft\Core\Util\Proc\BoundedShutdown;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Runs an external command with a wall-clock timeout.
 *
 * The synchronous {@see Git} driver shells out on the UI thread, so a git
 * invocation that wedges — a credential or pager prompt, an index lock held by
 * another process, an unreachable remote — would otherwise freeze the whole TUI
 * indefinitely. The POSIX arm rides sugar-async's {@see ChildRun} (unified
 * 2026-12-11, P4-6a): the same argv-direct, never-through-a-shell spawn, the
 * same deadline + per-stream cap drain, and the same TERM -> grace -> KILL
 * reap ladder underneath it — a reusable runner instead of a local
 * proc_open dance. {@see ChildRun::run()} blocks; the loop-scheduled form is
 * what the async refresh leg uses.
 *
 * stdin is pumped inside the same select loop rather than one blocking
 * `fwrite`: a child that never reads (an early `git apply` refusal, say) fills
 * the 64KiB pipe and a blocking write would wedge the UI thread OUTSIDE the
 * timeout budget entirely — the deadline stays authoritative over the write
 * phase too.
 *
 * Two deliberate deltas from the hand-rolled arm, recorded here because the
 * result shape is pinned both ways: candy-git-006's local select-retry cap
 * (32) becomes sugar-async's (128) — the same honest `interrupted` lane
 * (ChildResult::PIPE_FAILED) with a more generous give-up point — and the
 * library's exit-grace reads a post-exit held pipe to EOF instead of holding
 * the child to the deadline. The TERM window itself is NOT a delta: the
 * builder passes candy-git's own 2.0s explicitly (the library default is
 * 1.0s), so the grace-escalation pins own the same budget as before.
 *
 * The Windows arm keeps its temp-file ladder here: stdin there is a file the
 * child reads, and the git.cmd-shim resolution is this app's own seam, so it
 * stays until the Windows runtime check that gates the P1-5 consumers.
 *
 * Mirrors jesseduffield/lazygit pkg/utils exec command-runner — capture + bounded execution of git. */
final class Process
{
    /** How long a SIGTERMed child gets to exit before we escalate to SIGKILL. */
    public const TERMINATE_GRACE_SECONDS = 2.0;

    /**
     * A27: hard cap on bytes of child output accumulated per stream. A
     * runaway (or pathological) git invocation must not be able to balloon
     * the app's memory before the deadline fires. The head bytes are kept —
     * diff headers and error lines come first — and one visible notice is
     * appended when a stream overflowed the cap.
     */
    public const MAX_CAPTURE = 4 * 1024 * 1024;

    /**
     * Environment variables that redirect git at another repository or
     * object store (candy-git-041). Stripped from every child; -C alone
     * does not outvote them, and hooks inherit them by design.
     */
    public const GIT_REDIRECT_VARS = [
        'GIT_DIR',
        'GIT_WORK_TREE',
        'GIT_INDEX_FILE',
        'GIT_COMMON_DIR',
        'GIT_OBJECT_DIRECTORY',
        'GIT_ALTERNATE_OBJECT_DIRECTORIES',
        'GIT_NAMESPACE',
        'GIT_PREFIX',
    ];

    public const CAPTURE_NOTICE = '[candy-git: output truncated at 4 MiB]';

    /**
     * A non-positive timeout keeps its historical meaning, "no deadline". The
     * pump always carries a deadline, so that lane gets one a year out: far
     * past any child this runs, and still a bounded number for the select wait.
     */
    private const UNBOUNDED_SECONDS = 31_536_000.0;

    /**
     * Environment handed to every child: the parent's environment plus
     * git-specific overrides. Each override closes a real way a repo- or
     * user-controlled setting could block or hijack a synchronous git call
     * made from inside the TUI:
     *
     * - GIT_TERMINAL_PROMPT=0  — never prompt for credentials on our tty
     *   (a prompt would wedge the UI until the timeout kills the call).
     * - GIT_PAGER=cat          — never pipe output into an interactive pager.
     * - GIT_EDITOR / GIT_SEQUENCE_EDITOR=true — merge --continue, stash apply
     *   conflicts and rebase --continue must not claim the terminal; `true`
     *   accepts whatever message git prepared.
     * - LC_ALL / LANG=C        — the porcelain parsers in {@see Git} expect
     *   git's canonical English byte shapes; on a localized machine they are
     *   not negotiable.
     *
     * candy-git-041: the parent's GIT_ REDIRECT family is stripped before the
     * overrides land. `git -C <cwd>` does NOT outvote GIT_DIR/GIT_INDEX_FILE/
     * GIT_WORK_TREE in the environment — and git itself exports those into
     * hook children. Launched from a hook or wrapper, every operation (every
     * stage, discard, drop, reset) would silently act on ANOTHER repository
     * while the TUI browsed this one. GIT_CONFIG_GLOBAL/GIT_CONFIG_SYSTEM
     * deliberately survive the strip: they name the operator's own config
     * files, a choice the operator made in their shell, not a redirect a
     * hook inherited.
     *
     * @param array<string,string>|null $inherit parent environment to derive
     *                                           from; null reads the real one
     */
    public static function childEnv(?array $inherit = null): array
    {
        $env = $inherit ?? (getenv() ?: []);
        foreach (self::GIT_REDIRECT_VARS as $name) {
            unset($env[$name]);
        }

        return array_merge($env, [
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_PAGER' => 'cat',
            'GIT_EDITOR' => 'true',
            'GIT_SEQUENCE_EDITOR' => 'true',
            'LC_ALL' => 'C',
            'LANG' => 'C',
        ]);
    }

    /**
     * @param list<string> $argv    Command + args passed straight to proc_open (no shell).
     * @param string|null  $stdin   Pumped incrementally into the child's non-blocking stdin, closed when fully
     *                              written (or on EPIPE). Null attaches /dev/null: the child sees an
     *                              immediate EOF and can never read (or block on) our terminal.
     * @param float        $timeout Seconds before the child is killed; <= 0 disables the timeout.
     * @param Platform|null $platform OS seam; null = the host. Windows takes the polled temp-file ladder.
     *
     * @return array{stdout: string, stderr: string, exit: int, timedOut: bool, interrupted: bool, truncated: bool}
     */
    public static function run(array $argv, ?string $stdin = null, float $timeout = 30.0, ?Platform $platform = null): array
    {
        $platform ??= Platform::new();
        if ($platform->isWindows()) {
            return self::runPolled($argv, $stdin, $timeout, $platform);
        }

        // Child tuning lives in one builder shared with launchRead() — see
        // childRun() for the immediate-EOF and kill-grace rationale.
        try {
            $result = self::childRun($argv, $timeout, $stdin)->run();
        } catch (\RuntimeException $e) {
            // Only ChildRun's could-not-start lane is a spawn failure; a throw
            // out of the pump phase already ran the child through the ladder
            // inside the library and rides on unchanged (the legacy arm
            // rethrew pump throws too, after its own ladder).
            if (!str_starts_with($e->getMessage(), 'ChildRun: could not start ')) {
                throw $e;
            }

            // error_get_last() still carries the suppressed proc_open warning
            // ChildRun raised just before throwing — the same reason string the
            // hand-rolled arm reported, so the message contract is byte-stable.
            throw self::spawnFailure();
        }

        return self::fromChildResult($result);
    }

    /**
     * Launches one child over the event loop and resolves the pinned legacy
     * six-key result shape when it settles (P4-6a, the async refresh lane).
     *
     * Shares run()'s child tuning through the one childRun() builder — same
     * capture cap, same child environment, same bounded-shutdown ladder,
     * same deadline semantics — so a read launched this way observes the
     * same child the synchronous path would. The difference is only WHERE
     * the waiting happens: on the loop instead of on this call stack.
     * Launch failures reject with the same spawn-failure RuntimeException
     * run() throws (identical contract; no caller maps a spawn failure to a
     * result array on either path).
     *
     * POSIX launches through ChildRun::launch(); Windows resolves the
     * synchronous polled runner inside this call (disclosed: the polled
     * arms' async twin is a separate seat — Git stays byte-correct either
     * way because the resolved shape is the same six keys).
     *
     * @param list<string>                                   $argv
     * @param float                                          $timeout  0.0 means no deadline
     * @param Platform|null                                  $platform OS seam; null = the host (same shape as run())
     * @return PromiseInterface<array{stdout:string,stderr:string,timedOut:bool,interrupted:bool,truncated:bool,exit:int}>
     */
    public static function launchRead(array $argv, float $timeout, ?Platform $platform = null): PromiseInterface
    {
        $platform ??= Platform::new();
        if ($platform->isWindows()) {
            /** @var array{stdout:string,stderr:string,timedOut:bool,interrupted:bool,truncated:bool,exit:int} $result */
            $result = self::run($argv, null, $timeout);
            return resolve($result);
        }

        try {
            $pending = self::childRun($argv, $timeout, null)->launch(Loop::get());
        } catch (\RuntimeException $error) {
            if (!str_starts_with($error->getMessage(), 'ChildRun: could not start ')) {
                throw $error;
            }

            return reject(self::spawnFailure());
        }

        return $pending->then(
            /** @return array{stdout:string,stderr:string,timedOut:bool,interrupted:bool,truncated:bool,exit:int} */
            static fn (ChildResult $result): array => self::fromChildResult($result),
        );
    }

    /**
     * THE single POSIX child-tuning point (P4-6a fold): the synchronous run()
     * and the loop-side launchRead() build identical children through this
     * one builder, so the deadline semantics, capture cap, scrubbed child
     * environment, immediate-EOF stdin, and kill ladder can never drift
     * between the two lanes. GitHardeningTest pins that this is the only
     * ChildRun::new site in the file.
     *
     * With no stdin payload the child still must NOT inherit our stdin:
     * the TUI leaves the terminal in raw mode, so an inherited fd 0 lets a
     * child (git's credential or editor machinery, say) read — and steal
     * — the user's keystrokes. ChildRun always spawns with its own stdin
     * spec (a pipe the parent closes at once for a null payload), so the
     * immediate-EOF guarantee is the library's, not a /dev/null path here.
     *
     * candy-git's TERM window is deliberately WIDER than the library default
     * (2.0s here vs BoundedShutdown's 1.0s): the grace-escalation pins own
     * that budget, so it rides the builder explicitly instead of silently
     * drifting on the default. The KILL rung stays the library's by reference.
     */
    private static function childRun(array $argv, float $timeout, ?string $stdin): ChildRun
    {
        return ChildRun::new($argv)
            ->withTimeout($timeout > 0 ? $timeout : self::UNBOUNDED_SECONDS)
            ->withMaxBytes(self::MAX_CAPTURE)
            ->withEnv(self::childEnv())
            ->withStdin($stdin)
            ->withKillGrace(self::TERMINATE_GRACE_SECONDS, BoundedShutdown::KILL_GRACE_SECONDS);
    }

    /**
     * The pinned legacy six-key result shape, derived from a ChildResult.
     * Callers read stdout/stderr/exit/timedOut/interrupted/truncated without
     * ever seeing the async vocabulary; the async legs will hand their
     * promises' results through the SAME adapter, so both lanes answer alike.
     *
     * ChildResult folds both streams' dropped bytes into one total, so the
     * stdout share is the total minus the stderr part — each overflowing
     * stream still gets its own notice, and the flag says the same in shape
     * (candy-git-040: complete vs head-kept is told WITHOUT string-matching
     * the notice).
     */
    public static function fromChildResult(ChildResult $result): array
    {
        $stdoutDrops = $result->droppedBytes - $result->droppedStderrBytes;
        $stdout      = $result->stdout;
        $stderr      = $result->stderr;
        if ($stdoutDrops > 0) {
            $stdout .= "\n" . self::CAPTURE_NOTICE;
        }
        if ($result->droppedStderrBytes > 0) {
            $stderr .= "\n" . self::CAPTURE_NOTICE;
        }

        return [
            'stdout' => $stdout,
            'stderr' => $stderr,
            'exit'   => $result->exitCode ?? -1,
            // TIMED_OUT covers both legacy arms at once: the deadline passed,
            // or the pipes reached EOF while the child kept living and the
            // reap budget ran out (candy-git-007).
            'timedOut' => $result->timedOut(),
            // PIPE_FAILED is the select-storm lane — the EINTR/SIGWINCH
            // family (candy-git-006) — where the pump gave up on the pipes.
            'interrupted' => $result->status === ChildResult::PIPE_FAILED,
            'truncated'   => $result->truncated(),
        ];
    }

    /**
     * Windows stop: there is no SIGTERM there, so the whole tree is killed
     * through the Platform seam (git spawns helpers and hooks), then a bounded
     * liveness wait, then one last proc_terminate.
     *
     * @param resource $proc
     */
    private static function terminateWindows($proc, Platform $platform): void
    {
        $status = proc_get_status($proc);
        if (!$status['running']) {
            return; // already dead — proc_close will reap without blocking
        }

        $platform->killTree($status['pid']);
        $grace = microtime(true) + self::TERMINATE_GRACE_SECONDS;
        while (microtime(true) < $grace) {
            if (!proc_get_status($proc)['running']) {
                return;
            }
            usleep(10_000);
        }
        proc_terminate($proc);
    }

    /**
     * Windows ladder: `stream_select` cannot poll proc_open pipes there, so the
     * child writes to temp files and the parent polls `proc_get_status` with a
     * short sleep. Same contract and result shape as the pipe path: bounded by
     * the deadline, output head-capped at MAX_CAPTURE with one notice, stdin
     * delivered as a file (the child sees EOF after the payload).
     *
     * @param list<string> $argv
     *
     * @return array{stdout: string, stderr: string, exit: int, timedOut: bool, interrupted: bool, truncated: bool}
     */
    private static function runPolled(array $argv, ?string $stdin, float $timeout, Platform $platform): array
    {
        $dir = sys_get_temp_dir();
        $outFile = tempnam($dir, 'cgo');
        $errFile = tempnam($dir, 'cge');
        $inFile = $stdin !== null ? tempnam($dir, 'cgi') : false;
        $cleanup = static function () use ($outFile, $errFile, $inFile): void {
            foreach ([$outFile, $errFile, $inFile] as $f) {
                if (is_string($f)) {
                    @unlink($f);
                }
            }
        };
        if ($outFile === false || $errFile === false || ($stdin !== null && $inFile === false)) {
            $cleanup();
            throw self::spawnFailure('cannot create capture files in ' . $dir);
        }
        if ($stdin !== null) {
            file_put_contents((string) $inFile, $stdin);
        }

        $spec = [
            0 => ['file', is_string($inFile) ? $inFile : $platform->nullDevice(), 'r'],
            1 => ['file', $outFile, 'w'],
            2 => ['file', $errFile, 'w'],
        ];
        // The seam answers the difference (Platform docblock): a bare argv[0]
        // must reach proc_open the way cmd.exe would see it, or a git.cmd shim
        // is a CreateProcess error 2 on Windows. Linux-injected ladders resolve
        // nothing (their ';' PATH split matches no candidate) - argv unchanged.
        $argv = $platform->resolveSpawnProgram($argv);
        $proc = @proc_open($argv, $spec, $pipes, null, self::childEnv());
        if (!is_resource($proc)) {
            $cleanup();
            throw self::spawnFailure();
        }

        $timedOut = false;
        $exit = null;
        $deadline = $timeout > 0 ? microtime(true) + $timeout : null;
        while (true) {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                // proc_get_status reports the real exit code exactly once.
                $exit = $status['exitcode'];
                break;
            }
            if ($deadline !== null && microtime(true) >= $deadline) {
                $timedOut = true;
                self::terminateWindows($proc, $platform);
                break;
            }
            usleep(10_000);
        }
        $closed = proc_close($proc);
        $exit = $exit !== null && $exit !== -1 ? $exit : $closed;

        $capHit = false;
        $read   = static function (string $file) use (&$capHit): string {
            $h = @fopen($file, 'rb');
            if ($h === false) {
                return '';
            }
            $data = (string) stream_get_contents($h, self::MAX_CAPTURE + 1);
            fclose($h);
            if (strlen($data) > self::MAX_CAPTURE) {
                $data  = substr($data, 0, self::MAX_CAPTURE) . "\n" . self::CAPTURE_NOTICE;
                $capHit = true;
            }

            return $data;
        };
        $result = [
            'stdout'      => $read($outFile),
            'stderr'      => $read($errFile),
            'exit'        => $exit,
            'timedOut'    => $timedOut,
            // The polled ladder has no select() to interrupt: a signal cannot
            // strand this lane, only the deadline can. The key is present for
            // shape parity with the POSIX return.
            'interrupted' => false,
            'truncated'   => $capHit,
        ];
        $cleanup();

        return $result;
    }


    /** The spawn failure carries the OS reason so a launch problem is not mistaken for "git is missing". */
    private static function spawnFailure(?string $reason = null): \RuntimeException
    {
        $reason ??= trim((string) (error_get_last()['message'] ?? ''));

        return new \RuntimeException(Lang::t('git.spawn_failed', ['reason' => $reason !== '' ? $reason : 'unknown']));
    }
}
