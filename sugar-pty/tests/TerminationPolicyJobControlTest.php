<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use ReflectionMethod;
use SugarCraft\Pty\Contract\Child;
use SugarCraft\Pty\Contract\MasterPty;
use SugarCraft\Pty\Env;
use SugarCraft\Pty\PtySystemFactory;
use SugarCraft\Pty\TerminationPolicy;
use SugarCraft\Pty\Tests\Support\RequiresPtyCapability;

/**
 * sugar-pty-001: the foreground job of a job-controlled shell, torn down
 * through a real PTY session.
 *
 * Every pin here starts `/bin/bash -i` on a master with
 * `controllingTerminal: true` and puts a job on its terminal that IGNORES
 * SIGHUP. Job control then runs that job in its own process group, so the
 * shell's group and the job's group are two groups: a signal aimed at the
 * shell cannot reach the job, and the job's ignore disposition survives the
 * first rung, so only the SIGKILL rung can end it. That shape is what makes
 * these pins bite — a job that honored SIGHUP would die through bash's own
 * exit handling and prove nothing about the policy.
 *
 * The pair of pins is the point. `apply()` WITHOUT the master answers for the
 * child's group alone and leaves the job running: that is the honest scope of
 * the no-master call, not a failure of it. `apply()` WITH the master reads
 * the terminal's foreground group off the master fd and ends it.
 *
 * A third shape closes the loophole the first two leave open: a job whose
 * SIGHUP ignore is set INSIDE a `( ... )` subshell, so the shell itself still
 * dies on the first rung and the kernel clears the master's foreground
 * association. The probe must keep the obligation it already took on rather
 * than read the zero as permission ({@see
 * testApplyWithTheMasterRefusesGoneWhenTheShellDiesBeforeTheJob()}).
 *
 * Gated on the live-PTY harness plus Linux: the foreground leg is validated
 * on Linux only (see {@see TerminationPolicy::foregroundGroup()}), and a
 * family that number is not validated for reads no foreground group at all.
 */
final class TerminationPolicyJobControlTest extends TestCase
{
    use RequiresPtyCapability;

    private const GRACE = 0.3;
    private const KILL_GRACE = 1.5;
    /** Scheduling headroom on a loaded host. */
    private const SLACK = 3.0;

    /** @var list<array{MasterPty, ?Child, list<int>}> sessions to clean up */
    private array $sessions = [];

    protected function tearDown(): void
    {
        foreach ($this->sessions as [$master, $child, $jobs]) {
            foreach ($jobs as $job) {
                @\posix_kill(-$job, 9);
                @\posix_kill($job, 9);
            }
            if ($child !== null && !$child->exited()) {
                $child->kill(9);
                $child->wait();
            }
            if (!$master->isClosed()) {
                $master->close();
            }
        }
        $this->sessions = [];
    }

    public function testApplyWithoutTheMasterEndsTheShellAndLeavesTheJobItsOwnGroup(): void
    {
        [$master, $child, $job] = $this->openSessionWithIgnoredHangupJob();
        // Read the groups while the shell still runs: posix_getpgid() on a
        // reaped pid is false, which would let the comparison pass by accident.
        $shellGroup = \posix_getpgid($child->pid());
        $jobGroup = \posix_getpgid($job);

        // The child's group is empty once the shell is reaped, so the no-master
        // answer is true; the job it cannot see is still running. Pinning this
        // is what keeps the contract honest: the master-less call never claims
        // the program under the shell died, because it cannot know.
        $gone = $this->policy()->apply($child);

        $this->assertTrue($gone, 'the shell group this policy can see must read gone');
        $this->assertNotNull($this->procState($job), 'the foreground job must still be running for this pin to mean anything');
        $this->assertNotSame($shellGroup, $jobGroup, 'job control must have given the job its own group');
    }

    public function testApplyWithTheMasterEndsTheForegroundJobThatIgnoresHangup(): void
    {
        [$master, $child, $job] = $this->openSessionWithIgnoredHangupJob();
        $this->assertNotSame(\posix_getpgid($child->pid()), \posix_getpgid($job), 'the job must sit in a group the shell-group signal cannot reach');

        $gone = $this->policy()->apply($child, $master);

        $this->assertTrue($gone, 'with the master the foreground group is part of the answer');
        $this->assertJobDead($job, 'the foreground job must be dead, not merely signalled');
    }

    public function testApplyAsyncWithTheMasterEndsTheForegroundJobOnLoopTimers(): void
    {
        [$master, $child, $job] = $this->openSessionWithIgnoredHangupJob();

        $loop = new StreamSelectLoop();
        $settled = null;
        $safety = $loop->addTimer(self::GRACE + self::KILL_GRACE + self::SLACK, static function () use ($loop): void {
            $loop->stop();
        });
        $this->policy()->applyAsync($child, $loop, $master)->then(
            static function (bool $gone) use (&$settled, $loop, $safety): void {
                $settled = $gone;
                $loop->cancelTimer($safety);
                $loop->stop();
            },
        );
        $loop->run();

        $this->assertTrue($settled, 'the async ladder must settle true with the foreground group ended');
        $this->assertJobDead($job, 'the async leg must end the foreground job too');
    }

    /**
     * sugar-pty-001's session-leader shape. The trap lives inside the job's
     * subshell, so the shell keeps its default disposition and dies on rung
     * 1; the kernel then disassociates the terminal and `TIOCGPGRP` answers
     * zero while the HUP-ignoring job runs on, reparented to init. A
     * gone-probe that trusts that live read reports GONE over the surviving
     * work — the exact orphan this step exists to close — so the obligation
     * is latched to the group the ladder last saw, and apply() must answer
     * false rather than a false true. Blinding foregroundGroupGone() reddens
     * this pin; no other policy test can see the probe's blocking path.
     */
    public function testApplyWithTheMasterRefusesGoneWhenTheShellDiesBeforeTheJob(): void
    {
        [$master, $child, $job] = $this->openSessionWithIgnoredHangupJob(
            jobCommand: "(trap '' HUP; sleep 30)\n",
        );

        $gone = $this->policy()->apply($child, $master);
        $state = $this->procState($job);

        $this->assertFalse(
            $gone,
            'a cleared foreground association must not release the obligation for the job it named',
        );
        $this->assertNotNull($state, 'the pin only means anything while the job survives the ladder');
        $this->assertNotSame(
            'Z',
            $state,
            'the job must still be running, not merely reaped, when apply() answers',
        );
    }

    public function testAnIdleShellIsItsOwnForegroundGroupAndIsSignalledOnce(): void
    {
        [$master, $child] = $this->openSessionWithIgnoredHangupJob(startJob: false);

        // No job means the shell leads the terminal's foreground group itself,
        // so the foreground leg adds no second target and no second signal.
        $this->assertTrue($this->policy()->apply($child, $master));
        $this->assertTrue($child->exited(), 'the shell must still be torn down by the child-group leg');
    }

    public function testTheMasterWithNoSessionOnItReadsNoForegroundGroup(): void
    {
        $this->requirePtySyscalls();
        $this->requireLinuxForegroundLeg();

        $pair = PtySystemFactory::new()->open(80, 24);
        $master = $pair->master();
        $this->sessions[] = [$master, null, []];

        // Nothing ever claimed the terminal: the foreground id is zero, which
        // the policy must read as "no obligation", never as a group to kill and
        // never as a leak that makes a real teardown hang.
        $child = $pair->slave()->spawn(
            ['/bin/sleep', '30'],
            Env::inherited(),
            80,
            24,
            controllingTerminal: false,
        );
        $this->sessions[] = [$master, $child, []];

        $this->assertTrue($this->policy()->apply($child, $master), 'a master with no foreground session must not stall the ladder');
    }

    /**
     * sugar-pty-030: the teardown typed on the contract, not the POSIX handle.
     *
     * Pinned through the signature rather than a fake child: the widening is
     * the whole claim, and a ConPTY child is the caller it unblocks.
     */
    public function testBothApplySignaturesAcceptTheContractChild(): void
    {
        $apply = (new ReflectionMethod(TerminationPolicy::class, 'apply'))->getParameters();
        $async = (new ReflectionMethod(TerminationPolicy::class, 'applyAsync'))->getParameters();

        $this->assertSame(Child::class, (string) $apply[0]->getType(), 'apply() must type the contract, not PosixChild');
        $this->assertSame(Child::class, (string) $async[0]->getType(), 'applyAsync() must type the contract, not PosixChild');

        foreach ([[$apply, 1], [$async, 2]] as [$params, $index]) {
            $type = (string) $params[$index]->getType();
            $this->assertStringContainsString(MasterPty::class, $type, 'the master leg must be the contract master');
            $this->assertTrue($params[$index]->isOptional(), 'the master must default: existing callers pass none');
            $this->assertTrue($params[$index]->allowsNull());
        }
    }

    private function policy(): TerminationPolicy
    {
        return TerminationPolicy::new()
            ->withGraceSeconds(self::GRACE)
            ->withKillGraceSeconds(self::KILL_GRACE);
    }

    private function requireLinuxForegroundLeg(): void
    {
        if (\PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('the foreground-group leg carries a validated request number on Linux only.');
        }
    }

    /**
     * Open a real PTY session running `bash -i` and, unless told otherwise,
     * put a foreground job on it that ignores SIGHUP.
     *
     * The job announces itself by running, so the probe that finds it waits
     * for a live child of the shell rather than for output the shell would
     * only print after the job ended.
     *
     * @return array{MasterPty, Child, int}
     */
    private function openSessionWithIgnoredHangupJob(bool $startJob = true, ?string $jobCommand = null): array
    {
        $this->requirePtySyscalls();
        $this->requireLinuxForegroundLeg();
        if (!\is_executable('/bin/bash')) {
            $this->markTestSkipped('/bin/bash is required for a job-controlled shell.');
        }
        if (!\function_exists('posix_getpgid')) {
            $this->markTestSkipped('ext-posix is required to observe the job groups.');
        }

        $pair = PtySystemFactory::new()->open(80, 24);
        $master = $pair->master();
        $child = $pair->slave()->spawn(
            // --norc/--noprofile so no startup file rewrites PS1: the prompt
            // this test waits for is the one it asked for.
            ['/bin/bash', '--norc', '--noprofile', '-i'],
            Env::inherited(['TERM' => 'dumb', 'PS1' => 'PROMPT> ']),
            80,
            24,
            controllingTerminal: true,
        );
        $this->sessions[] = [$master, $child, []];

        \stream_set_blocking($master->stream(), false);
        $this->waitFor($master, 'PROMPT>', 5.0, 'the shell must print its first prompt');

        if (!$startJob) {
            return [$master, $child, 0];
        }

        // `trap "" HUP` sets the disposition to ignore, which bash's forked
        // job inherits across exec: the first rung is then refused by the job
        // and only the SIGKILL rung can end it. Wrapped in `( ... )` the
        // ignore lives in the job's subshell only and the shell keeps its own
        // SIGHUP death — the session-leader-dies-first shape.
        $master->write($jobCommand ?? "trap '' HUP; sleep 30\n");
        $job = $this->waitForForegroundJob($child->pid(), 5.0);
        $this->sessions[\count($this->sessions) - 1][2] = [$job];

        return [$master, $child, $job];
    }

    /**
     * The live non-zombie child of $bashPid that leads its own group — the
     * foreground job bash put on the terminal.
     */
    private function waitForForegroundJob(int $bashPid, float $budget): int
    {
        $deadline = \microtime(true) + $budget;
        while (\microtime(true) < $deadline) {
            $job = $this->foregroundJob($bashPid);
            if ($job !== null) {
                return $job;
            }
            \usleep(50_000);
        }

        $this->fail('the shell must run a foreground job in its own process group within ' . $budget . 's');
    }

    private function foregroundJob(int $bashPid): ?int
    {
        foreach (\glob('/proc/[0-9]*/stat') ?: [] as $statFile) {
            $stat = @\file_get_contents($statFile);
            if ($stat === false || \preg_match('/^(\d+) \(.*\) ([A-Za-z]) (\d+) (\d+) /s', $stat, $m) !== 1) {
                continue;
            }
            if ((int) $m[3] === $bashPid && $m[2] !== 'Z' && (int) $m[4] !== $bashPid) {
                return (int) $m[1];
            }
        }

        return null;
    }

    /**
     * The job is dead: /proc has forgotten it, or it waits there as an
     * unreaped zombie. The policy's gone-probe counts a zombie-only group as
     * empty — `BoundedShutdown::noLiveMemberScanned()` skips Z, the
     * documented semantics — so apply() legitimately answers true while the
     * SIGKILLed orphan still sits Z awaiting init's reap. Demanding the pid
     * already be gone asks /proc for more than the code promises, and under
     * full-suite load the reap lands after the assertion.
     */
    private function assertJobDead(int $job, string $why): void
    {
        $state = $this->procState($job);

        $this->assertTrue(
            $state === null || $state === 'Z',
            $why . ' (state ' . \var_export($state, true) . ')',
        );
    }

    /** State line for $pid, or null once /proc has forgotten it. */
    private function procState(int $pid): ?string
    {
        if ($pid <= 0) {
            return null;
        }
        $stat = @\file_get_contents("/proc/{$pid}/stat");
        if ($stat === false || \preg_match('/^(\d+) \(.*\) ([A-Za-z]) (\d+) (\d+) /s', $stat, $m) !== 1) {
            return null;
        }

        return $m[2];
    }

    private function waitFor(MasterPty $master, string $needle, float $budget, string $why): void
    {
        $deadline = \microtime(true) + $budget;
        $seen = '';
        while (\microtime(true) < $deadline && !\str_contains($seen, $needle)) {
            $seen .= $master->read(4096, 0.05) ?? '';
        }

        $this->assertStringContainsString($needle, $seen, $why);
    }
}
