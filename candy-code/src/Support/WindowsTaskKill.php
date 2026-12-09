<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support;

use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Async\ChildPump;
use SugarCraft\Async\WindowsPipes;
use SugarCraft\Async\Clock;

use function React\Promise\resolve;

/**
 * The Windows tree-kill: `taskkill /T /F /PID <pid>` as a short-lived child.
 *
 * WHY THIS EXISTS (C-TUI-6.a). Every kill path in {@see ProcessContainment}
 * ends in `posix_kill()` behind a `function_exists` guard, and ext-posix is
 * absent on stock Windows builds — so the guards returned early and NOTHING
 * was signalled: `terminate()` fell to `proc_terminate()`, which on Windows
 * only reaches the direct child handle, and a `Bash` command's whole
 * process tree — the `bash.exe` it exec'd, every compiler, test runner or
 * `git push` it started — outlived its "killed" parent. {@see killTree()}'s
 * freeze-walk needs `/proc` and process groups, both POSIX concepts;
 * {@see ProcessTree} is Linux-only by construction, and this file never
 * consults it.
 *
 * `taskkill /T /F` is the Windows primitive that matches what the POSIX
 * group kill MEANS on Linux: `/T` walks the child tree — the one thing
 * `proc_terminate` cannot do — and `/F` forces the close, the semantic floor
 * of SIGKILL. There is no second rung to escalate through, and $signal is
 * not consulted: Windows offers no tree-reaching soft signal a console child
 * can act on, so promising a graceful TERM before the force would be a
 * ladder made of one rung. Every child this class starts is a force kill,
 * which is why the grace parameter of the kill paths is not consulted here
 * (no soft signal precedes it). The kill is not instant: under Git bash an
 * MSYS group-kill step (possibly a cold powershell.exe query) runs before the
 * walk, so {@see self::tree()} can hold its caller for seconds and a
 * loop-side caller uses {@see self::treeAsync()} instead.
 *
 * The taskkill child runs through {@see ProcessContainment::spawnSpec()}:
 * on a Windows host the detach probe returns no prefix (there is no
 * `setsid(1)` to probe), so the argv rides the array form UNCHANGED — which
 * is exactly the shape PHP hands CreateProcess, quoted by its rules, never
 * through cmd.exe. {@see self::tree()} is the public entry point; the
 * default runner bounds each killer child so a wedged one can never extend
 * a teardown past its declared window: the taskkill child at
 * {@see CHILD_BOUND_SECONDS}, the MSYS group-kill bash (when the host has
 * Git bash) at {@see msysStepBoundSeconds()}, and the taskkill that reaps a
 * timed-out MSYS step's own tree at {@see REAP_BOUND_SECONDS}. One call can
 * run all three back to back (a timed-out MSYS step has its tree reaped,
 * then falls through to the plain walk), so that window is
 * {@see TREE_BOUND_SECONDS}. These are walls the killer children get, not a
 * blanket timeout on anything user-facing.
 *
 * That window is about 41 s (5 + 15 + 5 + 10 for the MSYS step, the last
 * 10 its settle wait, 1 for the reap, then 5 for the walk) at worst,
 * against about 10 s before the PowerShell child query existed, and it
 * reaches every synchronous caller: the deadline kills of
 * {@see \SugarCraft\Code\Tools\Concerns\CapturesProcessOutput} and
 * {@see \SugarCraft\Code\Hooks\ScriptHook} call tree() from ChildRun's kill
 * seam, before its 0.5 s ladder, so a timed-out command can be reported up
 * to about 41 s past its declared deadline. The extra time is spent only
 * when the pid is (or cannot be ruled out as) Git's native `bash.exe`
 * launcher and the cold powershell.exe query is that slow. The trade-off is
 * accepted: a shorter bound fails into the plain walk, which leaves the
 * backgrounded MSYS children alive, and an overrun that kills is preferred
 * to a prompt return that does not. A loop-side caller
 * ({@see ProcessContainment::killTreeAsync()}) pays none of it on the loop
 * thread: {@see treeAsync()} polls every child on a timer.
 *
 * The class is seam-testable as data on any host — {@see self::tree()}
 * routes through {@see self::setRunnerForTesting()} — so the argv table and
 * the refusal edges EXEC on Linux, and the real-child path is exercised
 * against two binaries that exist HERE (`/bin/true`, `/bin/false` stand in
 * for taskkill's exit-code contract) without pretending to be Windows.
 */
final class WindowsTaskKill
{
    /**
     * Upper bound on the plain taskkill child's own life: drain windows ×
     * poll is how long a teardown may wait on the killer ITSELF before it is
     * terminated and the kill judged failed. taskkill answers in
     * milliseconds; this exists for the wedged-host edge, bounded by
     * declaration rather than grown from a timer nobody owns. The MSYS step
     * gets this bound on each side of its query
     * ({@see msysStepBoundSeconds()}).
     */
    public const CHILD_BOUND_SECONDS = 5.0;

    /**
     * Bound on the MSYS step's PowerShell child query, enforced inside the
     * script by MSYS timeout(1) because PHP's own bound cannot reach that
     * grandchild on Windows (see {@see MSYS_GROUP_KILL_SCRIPT}). It is a cold
     * powershell.exe and WMI start, which on a loaded CI runner (Defender
     * scanning the image, WMI service spin-up) can run past 5 s; a query
     * killed by this bound prints nothing, the step exits
     * {@see STEP_UNDETERMINED}, and the plain walk that follows is reported
     * as a failed kill because the backgrounded sleeps it cannot reach may
     * be alive. So the bound is generous: it costs time only when the query
     * is actually that slow, and only for a native `bash.exe` pid. The bash
     * it runs under is bounded by
     * {@see msysStepBoundSeconds()}, which puts this bound between two
     * {@see CHILD_BOUND_SECONDS} allowances: one for bash startup and
     * `ps -W` before the query, one for the taskkill and the group kill
     * after it, so the bash is judged wedged only when one of those overruns.
     */
    public const CHILD_QUERY_BOUND_SECONDS = 15;

    /**
     * Upper bound on the taskkill that reaps a timed-out MSYS step's own tree
     * before the step is terminated ({@see self::reapWedgedKiller()}). It is a
     * plain taskkill, which answers in milliseconds; the bound is kept short
     * because it sits inside {@see TREE_BOUND_SECONDS}.
     */
    public const REAP_BOUND_SECONDS = 1.0;

    /**
     * How long the MSYS step waits, after its signals, for every process it
     * signalled to leave the Windows process table, enforced inside the
     * script on bash's own SECONDS clock (see {@see MSYS_GROUP_KILL_SCRIPT}).
     * A SIGKILL and a TerminateProcess both return once termination is
     * requested, not once the target is gone, so a step that exited at once
     * answered "killed" while the targets still ran (CI run 48209200983).
     * Whole seconds, like {@see CHILD_QUERY_BOUND_SECONDS}: it is a literal
     * in the script.
     *
     * The figure is not measured. That run shows only that both sleeps were
     * still listed when the step had answered and gone by the next leg's
     * census a few seconds later. On the synchronous path this wait is the
     * one that decides: a target still listed at its end exits 2, tree()
     * answers false and the Bash timeout reports the kill unconfirmed, so a
     * census wait in a caller never gets to extend it. It is therefore set
     * with room over those few seconds. It costs time only while a target is
     * still listed, since the wait ends at the first listing without them.
     */
    public const KILL_SETTLE_SECONDS = 10;

    /**
     * The longest one {@see self::tree()} call can hold a teardown: the MSYS
     * step at its bound ({@see msysStepBoundSeconds()}: a child bound on each
     * side of {@see CHILD_QUERY_BOUND_SECONDS}, plus
     * {@see KILL_SETTLE_SECONDS}), the reap of its tree, then the plain walk
     * at its own bound. Every other path is shorter.
     */
    public const TREE_BOUND_SECONDS = 3 * self::CHILD_BOUND_SECONDS
        + self::CHILD_QUERY_BOUND_SECONDS
        + self::KILL_SETTLE_SECONDS
        + self::REAP_BOUND_SECONDS;

    /**
     * The status the default runner reports for a killer stopped at its bound
     * instead of exiting on its own. Negative so it never collides with a real
     * exit code; for the MSYS step it means the group kill may not have run.
     */
    public const STEP_TIMED_OUT = -1;

    /**
     * The status the default runner reports for a killer that could not be
     * started at all (proc_open failed). Negative like {@see STEP_TIMED_OUT},
     * and never 1, because for the MSYS step 1 is the proven verdict "no MSYS
     * process at or under the pid": a step that never ran proved nothing, so
     * the plain walk that follows must not be narrated as the whole kill.
     */
    public const STEP_NOT_STARTED = -2;

    /**
     * The MSYS step's exit for "could not determine": the pid is no MSYS
     * process, but the PowerShell child query failed or timed out, `ps -W`
     * showed the pid as a bash launcher and no MSYS child of it was found, or
     * `ps -W` showed the pid under a non-bash image and the query was
     * skipped, so its children were never listed. Distinct from exit 1, which
     * only a listing that proves it may give, so the plain walk that follows
     * is reported as a failed kill.
     */
    public const STEP_UNDETERMINED = 3;

    /**
     * The poll interval of {@see treeAsync()}'s step timer: short against the
     * step's own cost (a bash start at least), long enough that a cold
     * PowerShell query costs the loop a few dozen cheap status reads.
     */
    public const ASYNC_POLL_SECONDS = 0.05;

    /**
     * Test-only argv runner; null runs the real short-lived child. The seam
     * is called as `(array $argv, float $bound)` and answers the killer's
     * exit status as an int ({@see STEP_TIMED_OUT} for a killer stopped at
     * its bound), or a bool shorthand: true for exit 0, false for exit 1.
     * When the MSYS step is active (a Git bash on a Windows host, or
     * {@see setMsysBashForTesting()}), the first call carries
     * {@see self::msysGroupKillArgv()} with {@see msysStepBoundSeconds()},
     * and {@see self::treeArgv()} with {@see childBoundSeconds()} follows
     * unless that call answered 0; with the step off, the only call is the
     * treeArgv() one. For the children {@see treeAsync()} starts (the MSYS
     * step, the plain walk, and the reap of a timed-out step) the answer may
     * also be a promise of either, which is how a test holds a child open and
     * proves the loop is not waiting on it.
     */
    private static ?\Closure $runner = null;

    /**
     * Test-only override of {@see CHILD_BOUND_SECONDS} and
     * {@see REAP_BOUND_SECONDS} (and so of the two child-bound allowances in
     * {@see msysStepBoundSeconds()}) so the wedge legs can EXEC on a tick
     * scale instead of costing the suite seconds; null keeps the declared
     * bounds.
     */
    private static ?float $boundOverride = null;

    /**
     * Children {@see startStepAsync()} has started and not yet settled; each
     * value settles its child synchronously (a settled step then starts its
     * walk, which registers here in turn).
     *
     * @var array<int, \Closure(): bool>
     */
    private static array $pendingSteps = [];

    private static int $pendingStepSeq = 0;

    /** The pid that registered {@see $pendingSteps}' shutdown sweep. */
    private static ?int $pendingStepOwner = null;

    /**
     * Point the child bound at $seconds (tests), or at null to restore the
     * declared {@see CHILD_BOUND_SECONDS}.
     */
    public static function setChildBoundForTesting(?float $seconds): void
    {
        self::$boundOverride = $seconds;
    }

    /**
     * The bound the default runner enforces on the plain taskkill child — the
     * declared constant unless a test has re-set it.
     */
    public static function childBoundSeconds(): float
    {
        return self::$boundOverride ?? self::CHILD_BOUND_SECONDS;
    }

    /**
     * The bound the default runner enforces on the MSYS group-kill bash:
     * {@see CHILD_QUERY_BOUND_SECONDS} for the PowerShell query it may wait
     * on, plus one child bound for the work before the query (bash startup,
     * `ps -W`) and one for the work after it (the taskkill walk, the group
     * kill). With a single child bound shared by both sides, a slow start
     * plus a query that answered late (or ran to its own timeout) ended the
     * bash before its taskkill and group-kill lines, which fell back to the
     * plain walk and left the backgrounded MSYS children alive. The
     * {@see KILL_SETTLE_SECONDS} wait after the signals is added on top, so
     * a slow teardown is answered by the script's own verdict, not by this
     * bound cutting the bash short.
     */
    public static function msysStepBoundSeconds(): float
    {
        return 2 * self::childBoundSeconds() + self::CHILD_QUERY_BOUND_SECONDS + self::KILL_SETTLE_SECONDS;
    }

    /**
     * The bound on the taskkill that reaps a wedged MSYS killer's tree — the
     * declared {@see REAP_BOUND_SECONDS} unless a test has re-set the bounds.
     */
    public static function reapBoundSeconds(): float
    {
        return self::$boundOverride ?? self::REAP_BOUND_SECONDS;
    }

    /**
     * The argv that kills $pid and every descendant: taskkill's own tree
     * walk, force-close, one pid. Built as a LIST so the spawn never passes
     * through a shell — the pid is an argument, never part of a command
     * string that would need quoting at all.
     *
     * @return non-empty-list<string>
     */
    public static function treeArgv(int $pid): array
    {
        return ['taskkill', '/T', '/F', '/PID', (string) $pid];
    }

    /**
     * Route the kill through $runner (tests: record argv, answer an exit
     * status or a bool), or pass null to run the real child again.
     */
    public static function setRunnerForTesting(?\Closure $runner): void
    {
        self::$runner = $runner;
    }

    /**
     * Kill $pid's whole tree — the Windows twin of the group kill
     * {@see ProcessContainment::terminate()} performs on POSIX.
     *
     * Refuses $pid <= 0 WITHOUT touching the runner: a kill(0) means
     * "every process the caller may signal" on POSIX and something
     * similarly vast is not what a teardown ever meant here.
     *
     * Synchronous: it holds the caller for the MSYS step and the walk, up to
     * {@see TREE_BOUND_SECONDS}. A kill issued from an event-loop callback
     * goes through {@see treeAsync()} instead.
     *
     * @return bool true when the tree kill reported success
     */
    public static function tree(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }

        $run = self::runner();

        // Git-for-Windows bash first, when the host has one. Its fork
        // emulation leaves backgrounded commands with no living Windows
        // parent, so taskkill's walk cannot reach them. Measured on Windows
        // 11: `sleep 40 & sleep 40 & wait` under a 2 s Bash timeout left both
        // sleep.exe running, their parents being fork stubs that had already
        // exited. The MSYS group kill reaches them; it also runs the taskkill
        // walk itself, first and while bash is still alive, for native
        // descendants. The pid may be Git's native bin\bash.exe launcher, so
        // the step also looks one Windows level down for the MSYS bash it
        // started. A pid with no MSYS process at or under it falls through
        // to the plain walk below.
        $bash = self::msysBash();
        $step = 1;
        if ($bash !== '') {
            $step = self::exitStatus($run(self::msysGroupKillArgv($pid, $bash), self::msysStepBoundSeconds()));
        }

        return self::afterMsysStep($pid, $step, $run);
    }

    /**
     * {@see tree()} without holding the caller's thread for the MSYS step:
     * the spelling for a kill issued from an event-loop callback
     * ({@see ProcessContainment::killTreeAsync()}, the Chat cancel of every
     * running Bash job).
     *
     * The MSYS step can start powershell.exe for a CIM query, which costs
     * seconds cold and up to {@see msysStepBoundSeconds()}. Run through
     * tree(), that wait sat on the loop thread once per killed job. Here
     * every child the kill needs is started and left running, and a loop
     * timer polls it every {@see ASYNC_POLL_SECONDS} until it exits or its
     * bound passes: the MSYS step, then the plain walk after it, and, for a
     * step that passes its bound, the taskkill that reaps the step's own
     * tree. No tick waits on a child, so a wedged taskkill costs the loop
     * status reads, not its {@see CHILD_BOUND_SECONDS}. The verdicts are
     * {@see tree()}'s. The promise resolves once the walk has answered, or
     * at once when the step confirmed the kill and no walk is needed.
     *
     * A loop that stops before a child exits would leave the kill unfinished,
     * so every child in flight is registered and a shutdown function settles
     * each one synchronously, to the same bound, before this process exits,
     * including a walk that only starts during that sweep.
     *
     * @return PromiseInterface<bool> true when the tree kill reported success
     */
    public static function treeAsync(int $pid, ?LoopInterface $loop = null): PromiseInterface
    {
        if ($pid <= 0) {
            return resolve(false);
        }

        $bash = self::msysBash();
        $step = $bash === ''
            ? resolve(1)
            : self::runAsync(self::msysGroupKillArgv($pid, $bash), self::msysStepBoundSeconds(), $loop);

        return $step->then(static function (bool|int $answer) use ($pid, $loop): PromiseInterface {
            $step = self::exitStatus($answer);
            if ($step === 0) {
                return resolve(true);
            }

            return self::runAsync(self::treeArgv($pid), self::childBoundSeconds(), $loop)->then(
                static fn (bool|int $walk): bool => self::walkVerdict($step, self::exitStatus($walk)),
            );
        });
    }

    /**
     * Settle every async killer child still in flight, synchronously: the
     * shutdown backstop, so a loop that stopped mid-step still runs the walk.
     * Public for tests that stop a loop on purpose; only the process that
     * started the steps acts.
     */
    public static function finishPendingSteps(): void
    {
        if (self::$pendingStepOwner !== (int) \getmypid()) {
            return;
        }
        // A step settled here can start its walk, which registers a new
        // entry, so the sweep runs until nothing is left rather than over a
        // copy taken at the start.
        while (self::$pendingSteps !== []) {
            $key = \array_key_first(self::$pendingSteps);
            $finish = self::$pendingSteps[$key];
            unset(self::$pendingSteps[$key]);
            $finish();
        }
    }

    /**
     * One killer child for {@see treeAsync()}: the seam's answer when a test
     * has set one (a value or a promise), or the real child polled on $loop.
     *
     * @param non-empty-list<string> $argv
     * @return PromiseInterface<bool|int>
     */
    private static function runAsync(array $argv, float $bound, ?LoopInterface $loop): PromiseInterface
    {
        if (self::$runner !== null) {
            return resolve((self::$runner)($argv, $bound));
        }

        return self::startStepAsync($argv, $bound, $loop ?? Loop::get());
    }

    /**
     * The kill after the MSYS step answered $step. A confirmed step (exit 0)
     * already ran the taskkill walk itself, so nothing else goes out.
     * Otherwise the walk still runs, because it reaches the native
     * descendants. Its success speaks for the whole tree only when the step
     * proved there is no MSYS process (exit 1, or no step at all). After
     * exit 2 (a group member or recorded descendant still listed after its
     * signal failed), {@see STEP_UNDETERMINED} (the
     * MSYS child could not be determined), {@see STEP_NOT_STARTED} or a
     * timeout, the fork-orphaned members the walk cannot reach may be alive,
     * so the kill is reported as failed.
     *
     * @param \Closure(non-empty-list<string>, float): (bool|int) $run
     */
    private static function afterMsysStep(int $pid, int $step, \Closure $run): bool
    {
        if ($step === 0) {
            return true;
        }

        return self::walkVerdict($step, self::exitStatus($run(self::treeArgv($pid), self::childBoundSeconds())));
    }

    /**
     * The kill's verdict once the plain walk answered $walk after an
     * unconfirmed step $step: see {@see afterMsysStep()}.
     */
    private static function walkVerdict(int $step, int $walk): bool
    {
        return $walk === 0 && $step === 1;
    }

    /**
     * The seam runner, or the default one: the real bounded child through
     * {@see runTreeKill()}.
     *
     * @return \Closure(non-empty-list<string>, float): (bool|int)
     */
    private static function runner(): \Closure
    {
        return self::$runner ?? static function (array $argv, float $bound): int {
            self::runTreeKill($argv, $bound, $status);

            return $status;
        };
    }

    /**
     * The MSYS step's bash, or '' for no step. The real runtime, not the
     * injectable family: MSYS and its /proc winpid map exist only on an
     * actual Windows host.
     */
    private static function msysBash(): string
    {
        return self::$msysBashOverride ?? (\PHP_OS_FAMILY === 'Windows' ? WindowsShell::bash() : '');
    }

    /**
     * Start one killer child for {@see treeAsync()} (the MSYS step, the plain
     * walk, or the reap of a timed-out step) and answer its exit status
     * through a promise, polled on $loop, never waited on. Its stdio are the
     * null device, so there is no pipe to drain and no read that could block
     * (Windows pipes cannot be made non-blocking). A child still running at
     * $bound seconds is terminated and answers {@see STEP_TIMED_OUT}, the
     * same verdict the synchronous runner gives. A timed-out MSYS step first
     * has its own tree reaped: from the timer that reap is one more child
     * polled on $loop, and the step is terminated once it answers, so the
     * tick never waits on it; the shutdown sweep runs it synchronously.
     * proc_close() runs in the settle closure on every leg, from the timer
     * or from the shutdown sweep, so no child is left unreaped.
     *
     * @param non-empty-list<string> $argv
     * @return PromiseInterface<int>
     */
    private static function startStepAsync(array $argv, float $bound, LoopInterface $loop): PromiseInterface
    {
        $null = \PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = @\proc_open(ProcessContainment::spawnSpec($argv), [
            0 => ['file', $null, 'r'],
            1 => ['file', $null, 'w'],
            2 => ['file', $null, 'w'],
        ], $pipes);
        if (!\is_resource($process)) {
            return resolve(self::STEP_NOT_STARTED);
        }

        $deferred = new Deferred();
        $deadline = Clock::monotonicSeconds() + $bound;
        $key = ++self::$pendingStepSeq;
        $done = false;

        // $wait false is one status read (the timer tick); true polls until
        // the step exits or its bound passes (the shutdown sweep).
        $settle = static function (bool $wait) use (&$done, $process, $argv, $deadline, $key, $deferred, $loop): bool {
            if ($done) {
                return true;
            }
            while (true) {
                $status = \proc_get_status($process);
                if (!$status['running']) {
                    $exit = $status['exitcode'];
                    break;
                }
                if (Clock::monotonicSeconds() >= $deadline) {
                    $exit = null;
                    break;
                }
                if (!$wait) {
                    return false;
                }
                \usleep((int) (self::ASYNC_POLL_SECONDS * 1_000_000));
            }

            $done = true;
            unset(self::$pendingSteps[$key]);
            if ($exit !== null) {
                \proc_close($process);
                $deferred->resolve($exit);

                return true;
            }

            $stop = static function () use ($process, $deferred): void {
                \proc_terminate($process, 9);
                \proc_close($process);
                $deferred->resolve(self::STEP_TIMED_OUT);
            };
            // From the timer the reap is a polled child too, and the step is
            // stopped once it answers: the reap must reach the step's tree
            // while every Windows parent on it is still alive.
            if (!$wait && self::reapsWedgedKiller($argv)) {
                $pid = (int) \proc_get_status($process)['pid'];
                if ($pid > 0) {
                    self::runAsync(self::treeArgv($pid), self::reapBoundSeconds(), $loop)->then($stop, $stop);

                    return true;
                }
            }
            self::reapWedgedKiller($process, $argv);
            $stop();

            return true;
        };

        self::armPendingStepSweep();
        self::$pendingSteps[$key] = static fn (): bool => $settle(true);
        // The tick cancels its own timer once the step is settled, whether
        // this tick settled it or the shutdown sweep did before it.
        $loop->addPeriodicTimer(self::ASYNC_POLL_SECONDS, static function (TimerInterface $timer) use ($settle, $loop): void {
            if ($settle(false)) {
                $loop->cancelTimer($timer);
            }
        });

        return $deferred->promise();
    }

    /**
     * Register the shutdown sweep once per process that starts an async step.
     */
    private static function armPendingStepSweep(): void
    {
        $me = (int) \getmypid();
        if (self::$pendingStepOwner === $me) {
            return;
        }
        self::$pendingSteps = [];
        self::$pendingStepOwner = $me;
        \register_shutdown_function(static function (): void {
            self::finishPendingSteps();
        });
    }

    /**
     * A runner's answer as an exit status: an int passes through, and the
     * bool shorthand maps true to 0 and false to 1.
     */
    private static function exitStatus(bool|int $answer): int
    {
        if (\is_bool($answer)) {
            return $answer ? 0 : 1;
        }

        return $answer;
    }

    /**
     * Run under Git-for-Windows bash with $1 = the Windows pid. Finds the MSYS
     * process carrying that winpid and records its process group BEFORE
     * anything dies, because the /proc entry goes with the process. It then
     * runs taskkill's tree walk (natives still linked to a living parent) and
     * SIGKILLs the MSYS group (members whose Windows parent is a dead fork
     * stub). The group alone is not the tree: a member that left it (its own
     * pgid) is reached by its MSYS parent link instead, so before anything
     * dies the script also records every MSYS descendant of the process it
     * found (/proc/<pid>/ppid, followed to a fixed point) and SIGKILLs each
     * one that is outside the group by pid after the group. Only shell
     * builtins sit on the /proc lookup and the descendant scan, so neither
     * spawns anything per entry. Not verified on Windows: that MSYS /proc
     * carries `ppid` with the MSYS parent's pid is from the Cygwin
     * documentation, not a measured run.
     *
     * Each MSYS process gets one termination on the normal path. A member of
     * the group is signalled by the group kill only, never again by pid
     * (CIF-9-WIN-FIX); the async port signalled every recorded descendant by
     * pid right after the group kill as well, so each backgrounded sleep got
     * a second SIGKILL. That is one of the two things this fix removes.
     *
     * The other, and the cause of CI run 48209200983's red, is the verdict:
     * the step exited 0 as soon as its signals went out, and "sent" is not
     * "gone". A SIGKILL under MSYS is delivered through the target's own
     * signal thread, which then exits the process, and TerminateProcess
     * (taskkill /F) is documented as asynchronous: both return once
     * termination is requested. In that run the step answered 0 (the Bash
     * result said the group was killed), the census taken at once after
     * Bash::execute() returned listed both sleep.exe with their full working
     * sets (5,188 K and 5,176 K, live processes, not exited objects), and
     * the next leg's image-wide census, seconds later, found none. So tree()
     * reported a kill whose targets were still running, and nothing on the
     * synchronous path waits after the step (ChildRun::killAndReap() waits
     * on the launcher's handle only). Why delivery took seconds there is not
     * measured; the second SIGKILL of a process already exiting is the
     * suspect, which is why it is gone too.
     *
     * So after its signals the script waits, up to
     * {@see KILL_SETTLE_SECONDS}, until no process it recorded (every group
     * member and every descendant outside the group, by the Windows pid /proc
     * gave it before the kill) is still in `tasklist`, the Windows process
     * table the smoke census reads. It exits 2 if one still is at the bound.
     * When tasklist confirms they are all gone the step exits 0 whatever the
     * signals answered and whether or not /proc still lists them, because a
     * Cygwin /proc entry can outlive its Windows process; only a /proc entry
     * of the group that was not recorded before the kill (a member that
     * joined later) still exits 2 after a failed group signal, and so does
     * the /proc entry of a descendant outside the group whose pid signal
     * failed and whose Windows pid could not be read before the kill, since
     * tasklist cannot be asked about a process it has no pid for. For the
     * same reason every recorded process (group member or descendant outside
     * the group) whose Windows pid could not be read before the kill is
     * waited on by its /proc entry instead, within the same settle bound,
     * whatever its signal answered: the step exits 2 if that entry is still
     * there at the bound, so no 0 is reached without either tasklist or
     * /proc having seen every recorded process go. A pid
     * Windows reuses for an unrelated process within the wait is counted as
     * the old one, which costs the wait and a failed verdict, never a false
     * kill.
     * When tasklist cannot run (no Windows host: the Linux script tests) the
     * /proc checks below decide, as before.

     * A process whose own signal failed gets a second chance, and only then:
     * MSYS delivers a signal through the target's own signal thread, so a
     * group member whose group kill failed, or a descendant outside the group
     * whose pid signal failed, and that is still listed in /proc under the
     * Windows pid it had before the kill, is terminated by that pid with
     * `taskkill /F` (TerminateProcess, which needs nothing from the target).
     * A process whose signal went out is never named again, so a landed
     * group kill is the only termination its members get. A pid is used only
     * while /proc still maps the process to it. That check narrows, but does
     * not close, the window in which a pid Windows has already handed to
     * another process is named: the process can still exit between the /proc
     * read and the taskkill. The backstop's own status does not decide the
     * verdict: the settle wait after it does, so a target still running
     * exits 2 whatever taskkill said, and one it ended exits 0 even while
     * its /proc entry lingers.
     *
     * Exits: 0 means no process recorded without a readable Windows pid is
     * still in /proc and, beyond that, tasklist no longer lists any recorded
     * process or,
     * where tasklist cannot run, every signal went out or each one that
     * failed did so because its target is no longer listed (no group member
     * left, no recorded descendant still in /proc). 1 means a listing proved neither
     * the pid nor any Windows child of it is an MSYS process: either the
     * PowerShell query succeeded and named no MSYS child of a pid not known
     * to be a bash launcher, or a recognized `ps -W` listing does not carry
     * the pid at all (already gone). 2 means a recorded process is still in
     * tasklist, or one recorded without a Windows pid is still in /proc, at
     * the end of the settle wait, or, where tasklist cannot run,
     * a signal failed and its target is still listed (a group member, or a
     * recorded descendant outside the group), whether or not its taskkill /F
     * backstop reported success.
     * {@see STEP_UNDETERMINED} means the MSYS child could not be
     * determined: the PowerShell query failed
     * or ran to its timeout, the pid is a bash launcher and none of the
     * children the query named is an MSYS process, or `ps -W` named the
     * pid under a non-bash image, so its children were never listed (a
     * node.exe that ran `bash -c 'sleep 40 & wait'` leaves fork-orphaned
     * sleeps the walk cannot reach). Exits 2 and 3 are reported as a failed
     * kill, never narrated as done.
     *
     * The child step exists because the pid is often not the MSYS bash. The
     * bash.exe a plain Windows PATH finds is Git for Windows' `bin\bash.exe`,
     * a native launcher that starts `usr\bin\bash.exe` as its child and
     * waits; the launcher has no /proc entry, so a pid-only lookup missed,
     * the plain taskkill walk ran instead, and the backgrounded sleeps of the
     * windows-smoke timeout leg survived (CI run 45110506050). The 2026-11-13
     * measurement passed because that host's PATH found `usr\bin\bash.exe`
     * directly. MSYS /proc carries no Windows parent pid, so the launcher's
     * children are asked of Windows (PowerShell CIM query) once.
     *
     * That query is a cold powershell.exe and WMI start, so it runs only when
     * the pid is a native `bash.exe`: MSYS `ps -W` lists every Windows
     * process with its image path, and a native kill whose image is anything
     * else (an MCP server, a php engine child) exits
     * {@see STEP_UNDETERMINED} after that one cheap MSYS spawn, never
     * starting powershell.exe. The pid is matched in the WINPID column only
     * (the fourth number, after an optional status letter), so a non-bash
     * pid that appears as the PPID of a native bash.exe child does not start
     * the query either. (The loop-side caller no longer waits on any of
     * this: {@see treeAsync()} polls the step on a timer.)
     *
     * UNVERIFIED on Windows: no `ps -W` output from a Git for Windows host is
     * recorded in this repo or the CI log, so the column layout and the
     * COMMAND spelling are assumptions taken from Cygwin's ps (a `PID PPID
     * PGID WINPID ...` header, the image path last). A gate that silently
     * missed would skip the query and bring the surviving-sleeps bug back, so
     * it fails open. The image test is case-insensitive and takes `bash` or
     * `bash.exe` after a backslash, a slash or a space (Windows form, POSIX
     * form, bare name). Whether `ps -W` prints the launcher's argv after its
     * image (`C:\Program Files\Git\bin\bash.exe -c ...`) is also UNVERIFIED,
     * and an end-anchored image test would miss that line, skip the query
     * and bring the surviving sleeps back, so the line is first cut at its
     * first `.exe ` (the image path ends there when argv follows) and the
     * test runs on what is left: a bash.exe launcher matches with or without
     * argv, and a non-bash image whose argv names bash.exe still does not.
     * A bare `bash` image is matched only with nothing after it. And the
     * column test is trusted only when the header
     * names WINPID as the fourth column: a missing or different header, or no
     * `ps -W` output at all, runs the query for every pid, trading the cheap
     * skip for the kill. Only a recognized header with the pid listed under a
     * non-bash image, or not listed at all (already gone), skips it. The query also
     * runs under `timeout -s KILL` at {@see CHILD_QUERY_BOUND_SECONDS}: when
     * PHP's bound fires, proc_terminate() reaches only this bash on Windows,
     * never its powershell.exe grandchild, so the grandchild carries its own
     * bound, enforced by MSYS timeout(1), which outlives a terminated bash.
     * PHP bounds this bash at {@see msysStepBoundSeconds()}, the query bound
     * plus {@see CHILD_BOUND_SECONDS} on each side of it, so a query that
     * answers late or runs to its timeout still leaves the script a full
     * child bound for its taskkill and group kill, provided bash startup and
     * `ps -W` fit in the child bound before the query, and
     * {@see KILL_SETTLE_SECONDS} more for the settle wait.
     */
    private const MSYS_GROUP_KILL_SCRIPT = 'w=$1; g=; m=; '
        . 'lookup() { for d in /proc/[0-9]*; do '
        . 'read -r x < "$d/winpid" 2>/dev/null || continue; '
        . '[ "$x" = "$1" ] || continue; '
        . 'm=${d#/proc/}; read -r g < "$d/pgid" 2>/dev/null; return; done; }; '
        . 'lookup "$w"; '
        . 'if [ -z "$g" ]; then n=; h=; s=; '
        . 'while IFS= read -r l; do l=${l%$\'\r\'}; '
        . 'read -r -a f <<< "$l"; '
        . 'if [ "${f[0]}" = PID ]; then [ "${f[3]}" = WINPID ] && h=1; continue; fi; '
        . 'case ${f[0]} in *[!0-9]*) f=("${f[@]:1}");; esac; '
        . '[ "${f[3]}" = "$w" ] || continue; s=1; '
        . 'i=${l,,}; [[ $i == *\'.exe \'* ]] && i=${i%%.exe *}.exe; '
        . 'case $i in *\'\\bash.exe\'|*\'\\bash\'|*/bash.exe|*/bash|*\' bash.exe\'|*\' bash\') n=1;; esac; break; '
        . 'done <<< "$(ps -W 2>/dev/null)"; '
        . '[ -n "$h" ] || n=; '
        . 'if [ -n "$h" ] && [ -z "$n" ]; then [ -z "$s" ] || exit ' . self::STEP_UNDETERMINED . '; '
        . 'else o=$(MSYS_NO_PATHCONV=1 timeout -s KILL ' . self::CHILD_QUERY_BOUND_SECONDS . ' '
        . 'powershell.exe -NoLogo -NoProfile -NonInteractive -Command '
        . '"Get-CimInstance Win32_Process -Filter \'ParentProcessId=$w\' -ErrorAction Stop | ForEach-Object ProcessId" '
        . '</dev/null 2>/dev/null) || exit ' . self::STEP_UNDETERMINED . '; '
        . 'for c in $o; do '
        . 'lookup "${c%$\'\r\'}"; [ -n "$g" ] && break; done; '
        . '[ -n "$g" ] || [ -z "$n" ] || exit ' . self::STEP_UNDETERMINED . '; fi; fi; '
        . '[ -n "$g" ] || exit 1; '
        . 'k=" $m "; n=1; while [ -n "$n" ]; do n=; for d in /proc/[0-9]*; do i=${d#/proc/}; '
        . 'case "$k" in *" $i "*) continue;; esac; '
        . 'read -r a < "$d/ppid" 2>/dev/null || continue; '
        . 'case "$k" in *" $a "*) k="$k$i "; n=1;; esac; done; done; '
        . 'o=; v=; x=; z=; for d in /proc/[0-9]*; do i=${d#/proc/}; p=; q=x; read -r p < "$d/pgid" 2>/dev/null; '
        . 'case "$k" in *" $i "*) [ -n "$p" ] && [ "$p" = "$g" ] || { o="$o $i"; q=z; };; '
        . '*) [ -n "$p" ] && [ "$p" = "$g" ] || continue;; esac; '
        . 'y=; read -r y < "$d/winpid" 2>/dev/null || { v="$v $i"; continue; }; '
        . '[ $q = x ] && x="$x $i:$y" || z="$z $i:$y"; done; '
        . 'MSYS_NO_PATHCONV=1 taskkill /T /F /PID "$w" >/dev/null 2>&1; '
        . 'u=; kill -9 -- "-$g" 2>/dev/null || u=-; '
        . 'for i in $o; do kill -9 "$i" 2>/dev/null || u="$u $i"; done; '
        . 'c=; case "$u" in -*) c=$x;; esac; '
        . 'for e in $z; do case "$u " in *" ${e%%:*} "*) c="$c $e";; esac; done; '
        . 't=; for e in $c; do y=; read -r y < "/proc/${e%%:*}/winpid" 2>/dev/null; '
        . '[ -n "$y" ] && [ "$y" = "${e#*:}" ] && t="$t /PID $y"; done; '
        . '[ -z "$t" ] || MSYS_NO_PATHCONV=1 taskkill /F $t >/dev/null 2>&1; '
        . 'q=\'","\'; r=-; s=$((SECONDS+' . self::KILL_SETTLE_SECONDS . ')); while [ -n "$x$z" ]; do '
        . 'l=$(MSYS_NO_PATHCONV=1 tasklist /NH /FO CSV 2>/dev/null) || { r=-; break; }; r=; '
        . 'for e in $x $z; do case "$l" in *"$q${e#*:}$q"*) r=1; break;; esac; done; '
        . '{ [ -z "$r" ] || [ $SECONDS -ge $s ]; } && break; done; '
        . '[ "$r" = 1 ] && exit 2; '
        . 'for i in $v; do while [ -e "/proc/$i" ]; do [ $SECONDS -lt $s ] || exit 2; sleep 0.1; done; done; '
        . 'if [ -z "$r" ]; then case "$u" in -*) for d in /proc/[0-9]*; do i=${d#/proc/}; '
        . 'case "$x " in *" $i:"*) continue;; esac; '
        . 'read -r p < "$d/pgid" 2>/dev/null || continue; '
        . '[ "$p" = "$g" ] && exit 2; done;; esac; '
        . 'for i in $u; do [ "$i" = - ] && continue; case "$z " in *" $i:"*) continue;; esac; '
        . '[ ! -e "/proc/$i" ] || exit 2; done; exit 0; fi; '
        . '[ -z "$u" ] && exit 0; '
        . 'for i in $u; do [ "$i" = - ] || [ ! -e "/proc/$i" ] || exit 2; done; '
        . 'case "$u" in -*) for d in /proc/[0-9]*; do '
        . 'read -r p < "$d/pgid" 2>/dev/null || continue; '
        . '[ "$p" = "$g" ] && exit 2; done;; esac; '
        . 'exit 0';

    /**
     * Test-only: the bash the MSYS step runs under, '' to skip the step, or
     * null for the host's own answer (Windows + a located Git bash).
     */
    private static ?string $msysBashOverride = null;

    /**
     * Pin the MSYS step's bash ('' disables it) or restore the host answer
     * with null, so routing pins mean the same thing on every host.
     */
    public static function setMsysBashForTesting(?string $bash): void
    {
        self::$msysBashOverride = $bash;
    }

    /**
     * The argv for the MSYS group kill, run under $bash with the pid as $1.
     * See {@see MSYS_GROUP_KILL_SCRIPT}.
     *
     * @return non-empty-list<string>
     */
    public static function msysGroupKillArgv(int $pid, string $bash): array
    {
        return [$bash, '-c', self::MSYS_GROUP_KILL_SCRIPT, 'msys-group-kill', (string) $pid];
    }

    /**
     * The default runner: spawn argv through spawnSpec (array form, no
     * shell), drain both output pipes with a deadline $bound seconds out
     * (null: {@see self::childBoundSeconds()}), and answer from the exit
     * status. `proc_close()` runs in THIS function — the short-lived
     * classification the child-lifetime guards look for — on every leg,
     * including the terminated one, so no path leaves the killer child
     * unreaped behind it. $status receives the exit code,
     * {@see STEP_TIMED_OUT} for a killer stopped at the bound, or
     * {@see STEP_NOT_STARTED} when the child could not be started.
     *
     * @param non-empty-list<string> $argv
     * @param ?float $bound seconds the child may live before it is
     *     terminated; null is {@see childBoundSeconds()}
     * @param-out int $status
     */
    private static function runTreeKill(array $argv, ?float $bound = null, ?int &$status = null): bool
    {
        $status = self::STEP_NOT_STARTED;
        $spawn = ProcessContainment::spawnSpec($argv);
        $process = @\proc_open($spawn, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        if (!\is_resource($process)) {
            return false;
        }

        // Nothing reads stdin; close it at once so a child that expects one
        // sees EOF rather than a pipe held open by the teardown.
        \fclose($pipes[0]);

        // S-L02 (R4): drain-and-discard to EOF under the child bound — taskkill's
        // verdict is its exit status, its bytes are nobody's business. A wedged
        // killer (deadline passed with a pipe still open) is stopped; the exit
        // status below then reports the failure honestly.
        $drain = ChildPump::new([1 => $pipes[1], 2 => $pipes[2]])
            ->withDeadline(Clock::monotonicSeconds() + ($bound ?? self::childBoundSeconds()))
            ->withCap(0)
            ->withDiscard([1, 2])
            ->withRunning(WindowsPipes::runningProbe($process))
            ->pump();
        $timedOut = !$drain->closed();
        if ($timedOut) {
            self::reapWedgedKiller($process, $argv);
            \proc_terminate($process, 9);
        }

        foreach ([$pipes[1], $pipes[2]] as $stream) {
            if (\is_resource($stream)) {
                \fclose($stream);
            }
        }

        $exit = \proc_close($process);
        $status = $timedOut ? self::STEP_TIMED_OUT : $exit;

        return !$timedOut && $exit === 0;
    }

    /**
     * Before a wedged killer is terminated on Windows, taskkill /T its own
     * tree. `proc_terminate()` reaches only the direct child, and for the
     * MSYS step that is Git's native bin\bash.exe launcher: the usr\bin\bash
     * running {@see MSYS_GROUP_KILL_SCRIPT} (and, until its own timeout(1)
     * bound fires, the powershell.exe CIM query under it) would outlive the
     * step. Every Windows parent on that chain is still alive at this point
     * (the launcher waits on its bash, bash on its command substitution), so
     * the walk reaches them. A taskkill killer has no children of its own,
     * and this reap is itself a taskkill, so it is skipped for one, which
     * also ends the recursion. It runs under {@see REAP_BOUND_SECONDS}; a
     * reap that fails changes nothing, because the caller's proc_terminate()
     * still follows. Not verified on Windows.
     *
     * @param resource $process
     * @param non-empty-list<string> $argv
     */
    private static function reapWedgedKiller($process, array $argv): void
    {
        if (!self::reapsWedgedKiller($argv)) {
            return;
        }

        $pid = (int) \proc_get_status($process)['pid'];
        if ($pid <= 0) {
            return;
        }

        $run = self::$runner ?? static fn (array $reap, float $bound): bool => self::runTreeKill($reap, $bound);
        $run(self::treeArgv($pid), self::reapBoundSeconds());
    }

    /**
     * Whether a wedged killer spawned from $argv has a tree of its own to
     * reap before it is terminated: only on Windows, and never for a
     * taskkill (see {@see reapWedgedKiller()}).
     *
     * @param non-empty-list<string> $argv
     */
    private static function reapsWedgedKiller(array $argv): bool
    {
        return WindowsShell::isWindows() && $argv[0] !== 'taskkill';
    }
}
