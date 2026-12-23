<?php

declare(strict_types=1);

namespace SugarCraft\Pty;

use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Core\Util\Proc\BoundedShutdown;
use SugarCraft\Pty\Contract\Child;
use SugarCraft\Pty\Contract\MasterPty;

/**
 * How a PTY child is torn down: a first signal (SIGHUP by default), a grace
 * period, SIGKILL, a confirmation window, and whether each signal reaches the
 * child's whole process group.
 *
 * WHY SIGHUP FIRST. A PTY child is told its terminal is gone by a hangup, not
 * by a TERM: SIGHUP is what the kernel itself delivers to the session when the
 * master closes, so it is the signal a well-behaved interactive program
 * (shell, editor, pager) is written to clean up on. SIGTERM stays available
 * through {@see withSignal()} for a caller whose child expects it.
 *
 * WHY GROUP REACH IS ON BY DEFAULT. The PTY spawn path makes the child a
 * session leader, and the child is usually a shell, not the program the user
 * ran. Signalling only the shell leaves its foreground job running, so each
 * signal goes to the child's whole process group.
 *
 * WHAT GROUP REACH DOES NOT COVER, AND WHY THE MASTER IS THE FIX. A group
 * signal reaches the group the shell leads, but a job-controlled shell
 * (`bash -i`, `bash -m`) runs each job in its OWN group: the foreground
 * `sleep`, `npm` or editor is not a member of the shell's group at all, so
 * `kill(-shellPid)` cannot reach it however many rungs the ladder spends.
 * Reading the child's group alone therefore reports a teardown as complete
 * while the real work survives, reparented to init and still draining a
 * master nobody owns. That is why {@see apply()} and {@see applyAsync()}
 * take the session's master: `ioctl(TIOCGPGRP)` on the master fd names the
 * terminal's foreground process group, which is the job itself, and the
 * policy signals and confirms that group as a second target. The SIGKILL
 * rung is what makes this worth doing — a job can trap SIGHUP, it cannot
 * trap SIGKILL.
 *
 * THE OBLIGATION OUTLIVES THE ASSOCIATION. Once a ladder has seen a
 * foreground group it owes that group an answer to the end: a shell that
 * dies on the first rung takes the terminal's foreground association with
 * it, the next `TIOCGPGRP` reads zero, and a zero read releases nothing —
 * the policy keeps requiring the last-seen group to empty rather than
 * report GONE over a job still running under the dead shell.
 *
 * WITHOUT THE MASTER the policy cannot see the foreground group, so it
 * signals the child's own group only, exactly as before. Callers that own a
 * PTY session and want the foreground job to die pass the master; callers
 * that pass none get the child's group and nothing more, and must not read a
 * `true` as "the program under the shell died".
 *
 * The foreground leg is measured on Linux only (see
 * {@see foregroundGroup()}); other families read no foreground group and
 * keep the child-group semantics. A child that leads no group (a plain
 * `proc_open()` child in the parent's group) falls back to the single-pid
 * signal, so the flag never reaches the caller's own group.
 *
 * ONE LADDER. The rung sequence is not reimplemented here: {@see apply()}
 * runs sugar-core's {@see BoundedShutdown::escalate()} and {@see applyAsync()}
 * runs {@see BoundedShutdown::escalateAsync()} (upstream plan decision D2,
 * option A). The ladder names its first rung 15; this policy delivers its own
 * first signal on that rung, and the literal 9 on the second.
 *
 * No charmbracelet upstream: the teardown sequence is original work for
 * sugar-pty's own child handles.
 */
final class TerminationPolicy
{
    /** Hangup: what the kernel sends a session whose terminal went away. */
    public const SIGHUP = 1;

    /** "No such process": the only kill(-pgid, 0) failure that means an empty group. */
    private const ERRNO_ESRCH = 3;

    /**
     * Linux TIOCGPGRP request code (asm-generic/ioctls.h: _IO(0x54, 15)),
     * the same bare-_IO numbering as {@see ControllingTerminal}'s TIOCSCTTY.
     *
     * Measured on this host: against a live session's master fd it names the
     * foreground job's group, and against a freshly opened slave fd the same
     * call returns ENOTTY.
     */
    private const TIOCGPGRP_LINUX = 0x540F;

    /**
     * When each group last had a live member seen by the libc arm's /proc
     * walk, keyed by pgid.
     *
     * @var array<int, float>
     */
    private static array $groupScannedAt = [];

    public function __construct(
        public readonly int $signal = self::SIGHUP,
        public readonly float $graceSeconds = BoundedShutdown::TERMINATE_GRACE_SECONDS,
        public readonly float $killGraceSeconds = BoundedShutdown::KILL_GRACE_SECONDS,
        public readonly bool $groupReach = true,
    ) {
        $max = self::maxSignal();
        if ($signal < 1 || $signal > $max) {
            throw new \InvalidArgumentException(Lang::t('termination.signal_invalid', [
                'signal' => $signal,
                'max' => $max,
            ]));
        }
        self::assertBudget('graceSeconds', $graceSeconds);
        self::assertBudget('killGraceSeconds', $killGraceSeconds);
    }

    /** The default policy: SIGHUP, the core grace budgets, group reach on. */
    public static function new(): self
    {
        return new self();
    }

    /** The first signal, sent before the grace period starts. */
    public function withSignal(int $signal): self
    {
        return $this->mutate(['signal' => $signal]);
    }

    /** Seconds the child gets after the first signal before SIGKILL. */
    public function withGraceSeconds(float $seconds): self
    {
        return $this->mutate(['graceSeconds' => $seconds]);
    }

    /** Seconds allowed to confirm the SIGKILL landed. */
    public function withKillGraceSeconds(float $seconds): self
    {
        return $this->mutate(['killGraceSeconds' => $seconds]);
    }

    /** Whether each signal goes to the child's process group. */
    public function withGroupReach(bool $groupReach): self
    {
        return $this->mutate(['groupReach' => $groupReach]);
    }

    /**
     * Run the policy against $child, blocking for at most the two budgets.
     *
     * Pass the session's $master to make the teardown cover the terminal's
     * foreground job: with group reach, a job-controlled shell runs that job
     * in its own process group, invisible to a signal aimed at the shell's
     * group, and only `TIOCGPGRP` on the master names it. Without a master
     * the child's own group is the widest target this policy can see, and a
     * `true` answers only for that group.
     *
     * An already-gone child is answered at once with no signal spent. With
     * group reach, a group left holding only unreaped zombies reads gone
     * where /proc can be read; without /proc (Darwin) a zombie counts as a
     * live member, and the budgets run out to false.
     *
     * A signal the kernel refuses (EPERM, as for a root-owned child of an
     * unprivileged caller) does not throw: the child stays up, so the
     * budgets run out to false.
     *
     * @param Child $child the handle to tear down; any contract
     *                                implementation works, a ConPTY child
     *                                included (the parameter widened to the
     *                                contract on 2026-12-23, sugar-pty-030)
     * @param MasterPty|null   $master the session's master, when the caller
     *                                has one: it is what lets the foreground
     *                                job be seen and reached
     *
     * @return bool whether the child (and, with group reach, its group, and
     *              with a $master the terminal's foreground group too) is
     *              gone by the end of the budgets
     */
    public function apply(Child $child, ?MasterPty $master = null): bool
    {
        $seenForeground = null;
        $isGone = $this->goneProbe(
            $child,
            walkProc: true,
            master: $master,
            seenForeground: $seenForeground,
        );
        if ($isGone()) {
            return true;
        }

        return BoundedShutdown::escalate(
            $this->deliverer($child, $master, $seenForeground),
            $isGone,
            $this->graceSeconds,
            $this->killGraceSeconds,
        );
    }

    /**
     * {@see apply()} on loop timers: the wait costs the loop nothing.
     *
     * Cancelling the returned promise cancels the ladder's poll timer; a
     * signal already sent is not taken back.
     *
     * ZOMBIES COUNT AS LIVE HERE. With group reach, the group probe is
     * `kill(-pgid, 0)` alone, never the /proc walk {@see apply()} uses
     * ({@see BoundedShutdown::groupEmpty()} with `$walkProc` false). A group
     * whose only survivors are unreaped zombies (no init reaps orphans, as
     * when PHP runs as PID 1 in a container) therefore reads non-empty: the
     * full grace and kill budgets run and the promise resolves false, where
     * apply() answers true for the same child at once on a host whose /proc
     * can be read (Linux, with or without ext-posix). The same trade-off
     * {@see BoundedShutdown::terminateBoundedAsync()} documents: latency
     * paid on a timer, never a loop freeze. A caller that must tell a
     * zombie-only group from a live one re-checks with
     * `BoundedShutdown::groupEmpty($child->pid())` after a false.
     *
     * A refused signal never throws, here or from a loop timer: it resolves
     * false once the budgets run out, as {@see apply()} returns false.
     *
     * $master carries the same meaning as in {@see apply()}: it names the
     * terminal's foreground group, which is the only way a job-controlled
     * shell's running job becomes visible to this policy at all.
     *
     * @param Child $child
     * @param MasterPty|null   $master
     *
     * @return PromiseInterface<bool> resolves with whether the child (and,
     *                                with group reach, its group, and with a
     *                                $master the terminal's foreground group
     *                                too) reads gone by the end of the
     *                                budgets; false also covers a group left
     *                                holding only zombies
     */
    public function applyAsync(Child $child, ?LoopInterface $loop = null, ?MasterPty $master = null): PromiseInterface
    {
        $loop ??= Loop::get();
        // The loop-driven probe skips the /proc walk: a walk costs tens of
        // milliseconds and would run on every poll tick (BoundedShutdown::groupEmpty).
        $seenForeground = null;
        $isGone = $this->goneProbe(
            $child,
            walkProc: false,
            master: $master,
            seenForeground: $seenForeground,
        );

        /** @var TimerInterface|null $timer */
        $timer = null;
        $deferred = new Deferred(static function (callable $resolve, callable $reject) use (&$timer, $loop): void {
            if ($timer !== null) {
                $loop->cancelTimer($timer);
            }
            $reject(new \RuntimeException(Lang::t('termination.async_cancelled')));
        });

        if ($isGone()) {
            $deferred->resolve(true);

            return $deferred->promise();
        }

        $timer = BoundedShutdown::escalateAsync(
            $loop,
            $this->deliverer($child, $master, $seenForeground),
            $isGone,
            static function (bool $gone) use ($deferred): void {
                $deferred->resolve($gone);
            },
            $this->graceSeconds,
            $this->killGraceSeconds,
        );

        return $deferred->promise();
    }

    /**
     * The ladder's signal callable. Rung 15 carries this policy's first
     * signal; rung 9 is the literal 9 (the ladder's ext-pcntl doctrine).
     *
     * The group signal is sent only while the group still exists, which is
     * also what keeps it safe after the leader is reaped: Linux does not hand
     * a pid out again while a live group still uses it as its id.
     *
     * The terminal's foreground group gets the same signal on the same rung.
     * It is a separate target, not a substitute: the shell's group and the
     * job's group are different groups under job control, and either can hold
     * the work the caller means to end. Its signal is aimed only while it is
     * genuinely a different group, so an idle shell (whose foreground group
     * IS its own) is never signalled twice.
     *
     * $seenForeground is the ladder's latch, shared with the gone probe: the
     * rung's read is what records the foreground group before the shell can
     * die and take the association with it.
     *
     * @return callable(int):void
     */
    private function deliverer(
        Child $child,
        ?MasterPty $master = null,
        ?int &$seenForeground = null,
    ): callable {
        $first = $this->signal;
        $groupReach = $this->groupReach;

        return static function (int $rung) use ($child, $first, $groupReach, $master, &$seenForeground): void {
            $signal = $rung === 9 ? 9 : $first;
            $pid = $child->pid();
            if ($groupReach) {
                self::signalForegroundGroup($master, $pid, $signal, $seenForeground);
            }
            if ($groupReach && (!$child->exited() || !self::groupEmpty($pid, false))
                && Libc::kill(-$pid, $signal)
            ) {
                return;
            }
            // PosixChild::kill() keeps its post-reap pid-reuse guard.
            try {
                $child->kill($signal);
            } catch (PtyException) {
                // A refused signal (EPERM: a child this uid may not signal)
                // reads as "not gone", never as a throw: the ladder keeps
                // probing and the budgets run out to false. In applyAsync()
                // this callable runs on a loop timer, where a throw would
                // escape $loop->run().
            }
        };
    }

    /**
     * The ladder's exited?-poll: the child alone, or with group reach also
     * an empty group, so a grandchild that survives the first signal still
     * gets the SIGKILL rung after the shell itself has exited.
     *
     * With a $master the terminal's foreground group is part of the answer
     * too. This is the half that makes the reported verdict honest: the
     * child's own group empties the moment the shell is reaped, and a
     * job-controlled foreground job outlives that group as its own leader, so
     * a probe that stops at the child reports GONE over a still-running
     * `npm` (sugar-pty-001). The foreground group is required to be empty
     * once this ladder has seen one at all — {@see foregroundGroupGone()}
     * carries that obligation past the kernel's post-exit zero read — and a
     * master that never named a foreground group adds none.
     *
     * @return callable():bool
     */
    private function goneProbe(
        Child $child,
        bool $walkProc,
        ?MasterPty $master = null,
        ?int &$seenForeground = null,
    ): callable {
        $groupReach = $this->groupReach;

        return static function () use ($child, $groupReach, $walkProc, $master, &$seenForeground): bool {
            if (!$child->exited()) {
                return false;
            }
            if (!$groupReach) {
                return true;
            }
            if (!self::groupEmpty($child->pid(), $walkProc)) {
                return false;
            }

            return self::foregroundGroupGone($master, $child->pid(), $walkProc, $seenForeground);
        };
    }

    /**
     * Signal the terminal's foreground group, when it is one apart from the
     * child's own.
     *
     * A refused or unreadable foreground id is not an error here: the child
     * signal that follows is the ladder's own business, and a master with no
     * session on it simply has nothing extra to end.
     *
     * The signal is aimed at the group the terminal names NOW. After the
     * session leader dies the kernel has cleared the association, and this
     * leg does not chase the latched id: a group the terminal no longer owns
     * is one this policy has no live handle on, and signalling it blind is
     * how a reused pid gets a stranger's SIGKILL. The latch feeds the gone
     * probe ({@see foregroundGroupGone()}), which only ever withholds a true
     * answer and never reaches outside the terminal.
     */
    private static function signalForegroundGroup(
        ?MasterPty $master,
        int $childPid,
        int $signal,
        ?int &$seenForeground,
    ): void {
        $fg = self::readForegroundGroup($master, $seenForeground);
        if ($fg === null || $fg === $childPid || $fg <= 0) {
            return;
        }
        // A group already read empty needs no signal, and after the shell is
        // reaped its pid could in principle be reused; the emptiness check is
        // what keeps this leg from ever signalling a stranger.
        if (self::groupEmpty($fg, false)) {
            return;
        }
        Libc::kill(-$fg, $signal);
    }

    /**
     * Whether the terminal's foreground group is gone, or is not a separate
     * group this policy owes an answer for.
     *
     * The answer is owed for the group the ladder LAST saw, not only for the
     * one the master names right now. Measured on Linux: when the session
     * leader exits, the kernel disassociates the terminal and the same
     * `TIOCGPGRP` that named the foreground job answers rc=0 with a value of
     * zero — a gone-probe that reads only the live value therefore has its
     * eyes shut at exactly the moment the shell dies, and reported GONE over
     * a HUP-ignoring job still running at ppid=1, the orphan signature
     * sugar-pty-001 exists to close. Emptiness of the latched group is what
     * ends the obligation; a master that never named a group (zero from its
     * first read, or nothing readable at all) adds none.
     */
    private static function foregroundGroupGone(
        ?MasterPty $master,
        int $childPid,
        bool $walkProc,
        ?int &$seenForeground,
    ): bool {
        self::readForegroundGroup($master, $seenForeground);
        if ($seenForeground === null || $seenForeground === $childPid) {
            // No master, no foreground id this ladder ever read, or the shell
            // leads the foreground itself: the child-group answer covers it.
            return true;
        }

        return self::groupEmpty($seenForeground, $walkProc);
    }

    /**
     * {@see foregroundGroup()}, with the ladder's memory: a nonzero read is
     * recorded in $seenForeground so a later zero cannot silently drop an
     * obligation the ladder already took on.
     */
    private static function readForegroundGroup(?MasterPty $master, ?int &$seenForeground): ?int
    {
        $fg = self::foregroundGroup($master);
        if ($fg !== null && $fg > 0) {
            $seenForeground = $fg;
        }

        return $fg;
    }

    /**
     * The terminal's foreground process group, read with
     * `ioctl(TIOCGPGRP)` on the master fd.
     *
     * The master is the handle that answers: measured on Linux, an ioctl
     * against a freshly opened slave fd returns ENOTTY where the master
     * returns the job's group id, which is why the policy takes a master and
     * not a slave or a path.
     *
     * Null is the answer whenever the group cannot be read — no master, no
     * ext-ffi to issue the ioctl, a platform family with no validated request
     * number, or an ioctl the kernel refused. Callers treat null as "this
     * policy sees no foreground job" and answer for the child's group alone,
     * which is the pre-2026-12-23 semantics, still true and still documented.
     *
     * Only Linux carries a validated request number. Darwin and the BSDs
     * encode TIOCGPGRP differently and this leg has no seat that can execute
     * them, so they are deliberately unmapped rather than shipped as
     * plausible-but-unexercised constants — the same posture
     * {@see SizeIoctl::requestsFor()} takes for families it cannot validate.
     */
    private static function foregroundGroup(?MasterPty $master): ?int
    {
        if ($master === null || $master->isClosed()) {
            return null;
        }
        if (!\extension_loaded('ffi')) {
            return null;
        }
        if (\PHP_OS_FAMILY !== 'Linux') {
            return null;
        }

        try {
            $fd = $master->fd();
        } catch (\Throwable) {
            // A backend whose master is not a file descriptor (ConPTY) has no
            // terminal foreground group to name.
            return null;
        }

        try {
            $ffi = Libc::lib();
            $arg = $ffi->new('int');
            $arg->cdata = 0;
            if ($ffi->ioctl($fd, self::TIOCGPGRP_LINUX, \FFI::addr($arg)) !== 0) {
                return null;
            }
        } catch (\Throwable) {
            // No libc to bind, or an FFI refusal: unseen, not an error. The
            // teardown keeps working at the child-group scope.
            return null;
        }

        return $arg->cdata;
    }

    /**
     * {@see BoundedShutdown::groupEmpty()}, or the libc probe when ext-posix
     * is absent.
     *
     * Core's probe answers "empty" outright without `posix_kill()`, while this
     * policy's signals still reach the group through {@see Libc::kill()} over
     * FFI. Trusting that answer would end the ladder as soon as the leader
     * exits and spare a grandchild that ignored the first signal.
     */
    private static function groupEmpty(int $groupPid, bool $walkProc): bool
    {
        if (\function_exists('posix_kill')) {
            return BoundedShutdown::groupEmpty($groupPid, $walkProc);
        }

        if (self::groupEmptyViaLibc($groupPid)) {
            unset(self::$groupScannedAt[$groupPid]);

            return true;
        }

        return $walkProc && self::noLiveMemberScannedThrottled($groupPid);
    }

    /**
     * The /proc half of the libc arm, so apply() reads a zombie-only group
     * as gone with or without ext-posix, as core's probe does. Throttled per
     * group like core's walk: the sync ladder asks on every 5 ms tick and a
     * walk costs tens of milliseconds on a busy host.
     */
    private static function noLiveMemberScannedThrottled(int $groupPid): bool
    {
        if (isset(self::$groupScannedAt[$groupPid])
            && \hrtime(true) / 1_000_000_000 - self::$groupScannedAt[$groupPid] < BoundedShutdown::REAP_POLL_SECONDS
        ) {
            return false;
        }

        if (self::noLiveMemberScanned($groupPid)) {
            unset(self::$groupScannedAt[$groupPid]);

            return true;
        }
        // After the walk, as core does: a walk longer than the cadence must not
        // be out of date the moment it ends.
        self::$groupScannedAt[$groupPid] = \hrtime(true) / 1_000_000_000;

        return false;
    }

    /**
     * No member of $groupPid outside states Z and X, read from /proc. Without
     * /proc the answer is false: a zombie then counts as live.
     */
    private static function noLiveMemberScanned(int $groupPid): bool
    {
        $stats = @\glob('/proc/[0-9]*/stat');
        if ($stats === false || $stats === []) {
            return false;
        }

        foreach ($stats as $statFile) {
            $stat = @\file_get_contents($statFile);
            if ($stat === false) {
                continue;
            }
            // "pid (comm) state ppid pgrp ..." — comm may hold spaces and parens,
            // so the match anchors on the LAST ") " before the fixed-shape tail.
            if (\preg_match('/^\d+ \(.*\) ([A-Za-z]) \d+ (\d+) /s', $stat, $m) === 1
                && (int) $m[2] === $groupPid
                && $m[1] !== 'Z'
                && $m[1] !== 'X'
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The ext-posix-less arm of the group probe: libc `kill(-pgid, 0)`.
     *
     * Only ESRCH means no member is left; EPERM is a live member this uid
     * cannot signal. There is no /proc walk here, so an unreaped zombie
     * member counts as live, the same conservative reading
     * {@see applyAsync()} documents; {@see apply()} adds the walk on top.
     *
     * @internal public only so the arm is testable on hosts that DO load
     *           ext-posix, where the policy never reaches it.
     * @throws PtyException if libc cannot be loaded
     */
    public static function groupEmptyViaLibc(int $groupPid): bool
    {
        return !Libc::killViaLibc(-$groupPid, 0) && Libc::errno() === self::ERRNO_ESRCH;
    }

    /**
     * The host's highest signal number: SIGRTMAX on Linux, NSIG - 1 on
     * Darwin. An out-of-range signal fails here, not as a kill() error at
     * teardown time.
     *
     * Any other family (the BSDs, Solaris) gets 31, the range every POSIX
     * host shares: their ceilings differ per OS (OpenBSD stops at 32), and a
     * too-high guess would let a signal through that kill() then refuses,
     * which the ladder reads as "not gone" until both budgets run out.
     */
    private static function maxSignal(string $osFamily = \PHP_OS_FAMILY): int
    {
        return match ($osFamily) {
            'Linux' => 64,
            default => 31,
        };
    }

    /** @param array<string, mixed> $changes */
    private function mutate(array $changes): self
    {
        return new self(...\array_merge(\get_object_vars($this), $changes));
    }

    private static function assertBudget(string $name, float $seconds): void
    {
        if (!\is_finite($seconds) || $seconds < 0.0) {
            throw new \InvalidArgumentException(Lang::t('termination.budget_invalid', [
                'name' => $name,
                'seconds' => $seconds,
            ]));
        }
    }
}
