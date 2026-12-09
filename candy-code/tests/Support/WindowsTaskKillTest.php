<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Support\ProcessContainment;
use SugarCraft\Code\Support\WindowsShell;
use SugarCraft\Code\Support\WindowsTaskKill;

/**
 * C-TUI-6.a: the Windows tree-kill and the containment Windows arms that
 * route into it, EXEC-tested as data on this host.
 *
 * The argv table, the pid refusal edge and the runner routing are pure
 * arithmetic and run everywhere. The DEFAULT runner — spawn through
 * spawnSpec, drain both pipes under a declared bound, answer from the exit
 * status — is OS-independent machinery too: it is exercised here against
 * binaries that exist on Linux (`/bin/true`, `/bin/false`, `/bin/sleep`),
 * which proves the drain terminates, the bound fires, and the child is
 * reaped on every leg WITHOUT ever pretending a Windows taskkill ran. Only
 * the argv WORDS are the Windows fact; the code around them is this
 * package's own child discipline, tested as such.
 *
 * The ProcessContainment kill paths (terminate / terminatePid / killTree /
 * killTreeAsync / locateOnPath) are pinned HERE because their Windows arms
 * are pure routing into these seams: injecting the family and the runner
 * EXECs the arm selection on this box, and every leg asserts the argv the
 * tree kill would carry, never a claimed Windows execution.
 */
final class WindowsTaskKillTest extends TestCase
{
    protected function setUp(): void
    {
        // The MSYS step is the host's call (Windows + a located Git bash);
        // pinned off here so every routing pin below means the same thing on
        // a Linux box and a Windows one. The MSYS legs opt in explicitly.
        WindowsTaskKill::setMsysBashForTesting('');
    }

    protected function tearDown(): void
    {
        WindowsTaskKill::setMsysBashForTesting(null);
        WindowsTaskKill::setRunnerForTesting(null);
        WindowsTaskKill::setChildBoundForTesting(null);
        WindowsShell::setOsFamilyForTesting(null);
        WindowsShell::setEnvSeamForTesting(null);
    }

    public function testTheArgvIsTheForceTreeKillOfExactlyThisPid(): void
    {
        self::assertSame(['taskkill', '/T', '/F', '/PID', '4242'], WindowsTaskKill::treeArgv(4242));
        self::assertSame(['taskkill', '/T', '/F', '/PID', '1'], WindowsTaskKill::treeArgv(1));
        // '/T' is the tree walk (the ONE thing proc_terminate cannot do) and
        // '/F' the force close — pinned as ORDERED positions, not as a bag
        // of flags, because a re-spelled argv is a different command.
        $argv = WindowsTaskKill::treeArgv(7);
        self::assertSame('taskkill', $argv[0], 'the killer binary itself, never a shell string');
        self::assertContains('/T', $argv);
        self::assertContains('/F', $argv);
    }

    /**
     * Git-for-Windows bash backgrounds through fork emulation, and the fork
     * stub exits, so `sleep 40 &` ends up with no living Windows parent and
     * taskkill's walk never reaches it (measured, Windows 11: both sleeps of
     * `sleep 40 & sleep 40 & wait` survived a 2 s Bash timeout). The MSYS
     * group kill goes first, and once it confirms, nothing else runs.
     */
    public function testTheMsysGroupKillRunsFirstAndAConfirmedOneEndsTheKill(): void
    {
        $calls = [];
        WindowsTaskKill::setMsysBashForTesting('C:\\Git\\usr\\bin\\bash.exe');
        WindowsTaskKill::setRunnerForTesting(static function (array $argv) use (&$calls): bool {
            $calls[] = $argv;

            return true;
        });

        self::assertTrue(WindowsTaskKill::tree(4040));
        self::assertSame(
            [WindowsTaskKill::msysGroupKillArgv(4040, 'C:\\Git\\usr\\bin\\bash.exe')],
            $calls,
            'a confirmed MSYS kill already ran the taskkill walk itself; no second kill goes out',
        );
    }

    public function testAPidThatIsNoMsysProcessFallsThroughToTheTaskkillWalk(): void
    {
        $calls = [];
        WindowsTaskKill::setMsysBashForTesting('C:\\Git\\usr\\bin\\bash.exe');
        WindowsTaskKill::setRunnerForTesting(static function (array $argv) use (&$calls): bool {
            $calls[] = $argv;

            // The MSYS script exits 1 when no /proc entry carries the pid.
            return $argv[0] === 'taskkill';
        });

        self::assertTrue(WindowsTaskKill::tree(5050));
        self::assertSame(
            [WindowsTaskKill::msysGroupKillArgv(5050, 'C:\\Git\\usr\\bin\\bash.exe'), WindowsTaskKill::treeArgv(5050)],
            $calls,
        );
    }

    /**
     * CIF-9 review fix: the MSYS step may start powershell.exe for a CIM
     * query, and a cold one can outlast the 5 s taskkill bound. Terminating
     * the step there kills only the native process at the top, and the plain
     * walk that follows cannot reach the fork-orphaned children, so the step
     * runs under its own, larger bound (the query's bound with a child bound
     * on each side, master's CIF-9 sync decision) while taskkill keeps its
     * own.
     */
    public function testTheMsysStepRunsUnderItsOwnBoundAndTheWalkUnderTheTaskkillBound(): void
    {
        $step = 2 * WindowsTaskKill::CHILD_BOUND_SECONDS + WindowsTaskKill::CHILD_QUERY_BOUND_SECONDS
            + WindowsTaskKill::KILL_SETTLE_SECONDS;
        self::assertGreaterThan(
            WindowsTaskKill::CHILD_BOUND_SECONDS,
            WindowsTaskKill::msysStepBoundSeconds(),
            'a cold powershell.exe plus its first Get-CimInstance call needs more than the taskkill bound',
        );
        self::assertSame(WindowsTaskKill::CHILD_BOUND_SECONDS, WindowsTaskKill::childBoundSeconds());
        self::assertSame($step, WindowsTaskKill::msysStepBoundSeconds());

        $calls = [];
        WindowsTaskKill::setMsysBashForTesting('C:\\Git\\usr\\bin\\bash.exe');
        WindowsTaskKill::setRunnerForTesting(static function (array $argv, float $bound) use (&$calls): bool {
            $calls[] = [$argv[0], $bound];

            return $argv[0] === 'taskkill';
        });

        self::assertTrue(WindowsTaskKill::tree(5151));
        self::assertSame(
            [
                ['C:\\Git\\usr\\bin\\bash.exe', $step],
                ['taskkill', WindowsTaskKill::CHILD_BOUND_SECONDS],
            ],
            $calls,
        );

        // The test seam shrinks the child bound on both sides of the query
        // and the walk's bound, so the wedge legs stay tick-scale; the query
        // bound is MSYS timeout(1)'s and the settle wait is bash's own, both
        // inside the script, and neither moves.
        WindowsTaskKill::setChildBoundForTesting(0.4);
        self::assertSame(
            0.8 + WindowsTaskKill::CHILD_QUERY_BOUND_SECONDS + WindowsTaskKill::KILL_SETTLE_SECONDS,
            WindowsTaskKill::msysStepBoundSeconds(),
        );
        self::assertSame(0.4, WindowsTaskKill::childBoundSeconds());
    }

    /**
     * CIF-9 review fix: a wedged MSYS step (say powershell.exe stuck on WMI)
     * times out and the plain walk then runs under its own bound. The walk's
     * success does not make the kill a success: the fork-orphaned members it
     * cannot reach may still be alive. The two bounds handed out by one
     * tree() call, plus the reap of the timed-out step's tree, must sum to
     * the declared TREE_BOUND_SECONDS. That window (about 41 s) can exceed
     * the windows-smoke timeout leg's 35 s ceiling on a wedged WMI: master's
     * CIF-9 sync decision accepts an overrun that kills over a prompt return
     * that does not, so no ceiling is asserted against it here.
     */
    public function testAWedgedMsysStepPlusTheFallbackWalkStayInsideTheDeclaredTreeWindow(): void
    {
        $bounds = [];
        WindowsTaskKill::setMsysBashForTesting('C:\\Git\\usr\\bin\\bash.exe');
        WindowsTaskKill::setRunnerForTesting(static function (array $argv, float $bound) use (&$bounds): int {
            $bounds[] = $bound;

            // The MSYS step hit its deadline; taskkill answers.
            return $argv[0] === 'taskkill' ? 0 : WindowsTaskKill::STEP_TIMED_OUT;
        });

        self::assertFalse(WindowsTaskKill::tree(5252), 'a timed-out group kill is never narrated as done');
        self::assertCount(2, $bounds, 'a timed-out MSYS step falls through to the plain walk');
        self::assertSame(WindowsTaskKill::TREE_BOUND_SECONDS, \array_sum($bounds) + WindowsTaskKill::REAP_BOUND_SECONDS);
        self::assertSame(
            3 * WindowsTaskKill::CHILD_BOUND_SECONDS + WindowsTaskKill::CHILD_QUERY_BOUND_SECONDS
                + WindowsTaskKill::KILL_SETTLE_SECONDS + WindowsTaskKill::REAP_BOUND_SECONDS,
            WindowsTaskKill::TREE_BOUND_SECONDS,
        );
    }

    /**
     * CIF-9 review fix: the MSYS step exits 2 when the group signal failed
     * while a member is still listed. tree() then ran the plain walk, whose
     * exit 0 on the launcher's tree made it answer true, and the Bash result
     * said the process group was killed while a fork-orphaned sleep.exe
     * still ran. The walk still runs, for the native descendants, but the
     * kill is reported as failed. Only exit 1 (no MSYS process at or under
     * the pid) lets the walk's verdict stand.
     */
    public function testAFailedMsysGroupKillIsNotRescuedByASuccessfulWalk(): void
    {
        $calls = [];
        WindowsTaskKill::setMsysBashForTesting('C:\\Git\\usr\\bin\\bash.exe');
        WindowsTaskKill::setRunnerForTesting(static function (array $argv) use (&$calls): int {
            $calls[] = $argv;

            return $argv[0] === 'taskkill' ? 0 : 2;
        });

        self::assertFalse(WindowsTaskKill::tree(5353), 'a group member still listed means the kill failed');
        self::assertSame(
            [WindowsTaskKill::msysGroupKillArgv(5353, 'C:\\Git\\usr\\bin\\bash.exe'), WindowsTaskKill::treeArgv(5353)],
            $calls,
            'the walk still runs for the native descendants',
        );

        // Control: exit 1 is "no MSYS process here", and the walk's verdict stands.
        WindowsTaskKill::setRunnerForTesting(static fn (array $argv): int => $argv[0] === 'taskkill' ? 0 : 1);
        self::assertTrue(WindowsTaskKill::tree(5354));
    }

    /**
     * CIF-9 review fix: a step that could not determine the launcher's MSYS
     * child (the PowerShell query failed), or could not be started at all,
     * answered exit 1 like a proven native pid. tree() then ran the plain
     * walk and reported its success as the whole kill, while the usr\bin bash
     * and its fork-orphaned sleep.exe children survived. The walk still runs,
     * but neither verdict lets it speak for the tree.
     */
    public function testAnUndeterminedOrUnstartedMsysStepIsNotRescuedByASuccessfulWalk(): void
    {
        WindowsTaskKill::setMsysBashForTesting('C:\\Git\\bin\\bash.exe');
        foreach ([WindowsTaskKill::STEP_UNDETERMINED, WindowsTaskKill::STEP_NOT_STARTED] as $step) {
            $calls = [];
            WindowsTaskKill::setRunnerForTesting(static function (array $argv) use (&$calls, $step): int {
                $calls[] = $argv[0];

                return $argv[0] === 'taskkill' ? 0 : $step;
            });

            self::assertFalse(WindowsTaskKill::tree(5355), "step {$step} must not be narrated as a whole-tree kill");
            self::assertSame(['C:\\Git\\bin\\bash.exe', 'taskkill'], $calls, 'the walk still runs for the native descendants');
        }
    }

    public function testTheDefaultRunnerReportsATimedOutKillerDistinctlyFromAnExitStatus(): void
    {
        $method = new \ReflectionMethod(WindowsTaskKill::class, 'runTreeKill');

        $status = null;
        $verdict = $method->invokeArgs(null, [[\PHP_BINARY, '-r', 'exit(2);'], 5.0, &$status]);
        self::assertFalse($verdict);
        self::assertSame(2, $status);

        $verdict = $method->invokeArgs(null, [[\PHP_BINARY, '-r', 'sleep(2);'], 0.4, &$status]);
        self::assertFalse($verdict);
        self::assertSame(WindowsTaskKill::STEP_TIMED_OUT, $status);
    }

    public function testTheDefaultRunnerEnforcesTheBoundItIsHanded(): void
    {
        // No test override: the declared 5 s bound would let the 2 s stand-in
        // finish. The explicit 0.4 s bound must be the one that fires.
        $started = \hrtime(true);
        $method = new \ReflectionMethod(WindowsTaskKill::class, 'runTreeKill');
        $verdict = (bool) $method->invoke(null, [\PHP_BINARY, '-r', 'sleep(2);'], 0.4);
        $elapsedSeconds = (\hrtime(true) - $started) / 1_000_000_000;

        self::assertFalse($verdict);
        self::assertGreaterThanOrEqual(0.3, $elapsedSeconds);
        self::assertLessThan(1.8, $elapsedSeconds, 'the handed bound must fire, not the declared one');
    }

    /**
     * CIF-9 review fix: a wedged MSYS step was stopped with proc_terminate
     * alone, which on Windows reaches only the direct child, Git's
     * bin\bash.exe launcher. The usr\bin\bash running the script and its
     * powershell.exe query outlived tree(). The wedged killer's own tree now
     * gets a taskkill /T, by the killer's real pid and under the reap bound,
     * before proc_terminate. The stand-in child is real; the injected Windows
     * family and runner record the reap without claiming a taskkill ran, and
     * proc_terminate still stops the stand-in afterwards.
     */
    public function testAWedgedMsysKillerHasItsOwnTreeReapedBeforeItIsTerminated(): void
    {
        $reaps = [];
        $this->armWindowsKill(static function (array $argv, float $bound) use (&$reaps): bool {
            $reaps[] = [$argv, $bound];

            return true;
        });
        WindowsTaskKill::setChildBoundForTesting(0.4);

        $started = \hrtime(true);
        $method = new \ReflectionMethod(WindowsTaskKill::class, 'runTreeKill');
        $verdict = (bool) $method->invoke(null, [\PHP_BINARY, '-r', 'sleep(2);'], 0.4);
        $elapsedSeconds = (\hrtime(true) - $started) / 1_000_000_000;

        self::assertFalse($verdict, 'a wedged killer is still a failed kill');
        self::assertLessThan(1.8, $elapsedSeconds, 'proc_terminate still stops the wedged killer after the reap');
        self::assertCount(1, $reaps, 'exactly one reap of the wedged killer\'s tree');
        [$argv, $bound] = $reaps[0];
        self::assertSame('taskkill', $argv[0]);
        self::assertSame(['/T', '/F', '/PID'], \array_slice($argv, 1, 3));
        self::assertGreaterThan(0, (int) $argv[4], 'the reap targets the killer\'s real pid');
        self::assertSame(0.4, $bound, 'the reap runs under the (test-shrunk) reap bound');
        self::assertSame(0.4, WindowsTaskKill::reapBoundSeconds());

        WindowsTaskKill::setChildBoundForTesting(null);
        self::assertSame(WindowsTaskKill::REAP_BOUND_SECONDS, WindowsTaskKill::reapBoundSeconds());
    }

    /**
     * The reap is a taskkill, and a wedged taskkill has no children of its
     * own, so it is never reaped: that also keeps the reap from recursing.
     * Off Windows the step does not exist, and proc_terminate stays the only
     * stop.
     */
    public function testAWedgedTaskkillAndAnyNonWindowsKillerAreNotReaped(): void
    {
        $reaps = 0;
        WindowsTaskKill::setRunnerForTesting(static function () use (&$reaps): bool {
            $reaps++;

            return true;
        });
        $method = new \ReflectionMethod(WindowsTaskKill::class, 'reapWedgedKiller');
        $process = \proc_open([\PHP_BINARY, '-r', 'sleep(5);'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);

        try {
            WindowsShell::setOsFamilyForTesting('Linux');
            $method->invoke(null, $process, [\PHP_BINARY, '-r', 'sleep(5);']);
            self::assertSame(0, $reaps, 'no reap off Windows');

            WindowsShell::setOsFamilyForTesting('Windows');
            $method->invoke(null, $process, WindowsTaskKill::treeArgv(1234));
            self::assertSame(0, $reaps, 'a wedged taskkill is never reaped');

            $method->invoke(null, $process, [\PHP_BINARY, '-r', 'sleep(5);']);
            self::assertSame(1, $reaps, 'control: the same handle under any other killer is reaped');
        } finally {
            foreach ($pipes as $pipe) {
                \fclose($pipe);
            }
            \proc_terminate($process, 9);
            \proc_close($process);
        }
    }

    public function testTheMsysArgvCarriesThePidAsAPositionalNeverInTheScript(): void
    {
        $argv = WindowsTaskKill::msysGroupKillArgv(6060, '/usr/bin/bash');

        self::assertSame('/usr/bin/bash', $argv[0]);
        self::assertSame('-c', $argv[1]);
        self::assertSame(['msys-group-kill', '6060'], \array_slice($argv, 3));
        self::assertStringNotContainsString('6060', $argv[2], 'the script is constant; the pid rides $1');
        // Group recorded BEFORE anything dies, taskkill walk before the group
        // SIGKILL: the /proc entry vanishes with bash, natives hang off it.
        $script = $argv[2];
        self::assertLessThan(\strpos($script, 'taskkill'), \strpos($script, '/pgid'));
        self::assertLessThan(\strpos($script, 'kill -9'), \strpos($script, 'taskkill'));
        self::assertStringContainsString('kill -9 -- "-$g"', $script);
    }

    /**
     * CIF-9 review fix: the script used to end `kill -9 -- "-$g"; exit 0`, so
     * a group signal that failed while members were still alive reported
     * success, the plain walk was skipped and the Bash result narrated the
     * group as killed. Only a successful signal exits 0 at once; a failed one
     * re-scans /proc and exits non-zero while any member of the group is
     * still listed, and 0 only when nothing is left to kill.
     */
    #[\PHPUnit\Framework\Attributes\Group('posix-only')]
    public function testAFailedGroupSignalWithAMemberStillListedIsNotReportedAsAKill(): void
    {
        $script = WindowsTaskKill::msysGroupKillArgv(6161, '/usr/bin/bash')[2];

        self::assertStringContainsString('kill -9 -- "-$g" 2>/dev/null || u=-; ', $script);
        self::assertStringNotContainsString(
            'kill -9 -- "-$g" 2>/dev/null; ',
            $script,
            'the group signal\'s own status must gate the verdict, never be discarded',
        );

        $tail = \substr($script, (int) \strpos($script, 'kill -9 -- "-$g"'));
        self::assertStringContainsString('read -r p < "$d/pgid"', $tail, 'survivors are re-read after the signal');
        self::assertStringContainsString('[ "$p" = "$g" ] && exit 2', $tail);
        self::assertStringEndsWith('exit 0', $script, 'exit 0 only after no member of the group is listed');

        // The script is real bash: a syntax slip here would make every MSYS
        // step exit 2 and silently fall through to the plain walk.
        $process = \proc_open(['bash', '-n', '-c', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $stderr = (string) \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        self::assertSame(0, \proc_close($process), $stderr);
    }

    /**
     * Each row: the `ps -W` listing, whether the PowerShell query must run,
     * the script's expected exit, and the stand-in query's own exit status.
     *
     * The gate is master's (CIF-9 sync fix, a8c30d10d7 through 4704639009):
     * the pid is matched in the WINPID column only, and only under a header
     * that names WINPID as the fourth column; a bash.exe image is recognized
     * with or without argv after it. The verdicts are the async branch's:
     * exit 1 needs a listing that proves it, and every row that leaves the
     * pid's MSYS children unknown exits STEP_UNDETERMINED.
     *
     * @return array<string, array{string, bool, int, int}>
     */
    public static function psListings(): array
    {
        $header = "      PID    PPID    PGID     WINPID   TTY         UID    STIME COMMAND\n";
        $launcher = $header . "     7070       0       0       7070  ?              0 10:01:02 C:\\Program Files\\Git\\bin\\BASH.EXE\r\n";
        $noRow = $header . "     8080       0       0       8080  ?              0 10:01:02 C:\\Program Files\\nodejs\\node.exe\n";
        $undetermined = WindowsTaskKill::STEP_UNDETERMINED;

        return [
            // A row without bash says what the pid is, never what it started:
            // a node.exe running `bash -c 'sleep 40 & wait'` leaves
            // fork-orphaned sleeps the plain walk cannot reach, and its
            // children were never listed, so this is no proof either.
            'a native node.exe pid' => [
                $header . "     7070       0       0       7070  ?              0 10:01:02 C:\\Program Files\\nodejs\\node.exe\n"
                    . "     8080       0       0       8080  ?              0 10:01:02 C:\\Program Files\\Git\\bin\\bash.exe\n",
                false,
                $undetermined,
                0,
            ],
            // A launcher whose MSYS child was not found is not proof of "no
            // MSYS process": its fork-orphaned children may still be alive.
            'Git\'s bin\\bash.exe launcher' => [$launcher, true, $undetermined, 0],
            // No header, no listing: the gate fails open and asks Windows; a
            // query that succeeded and named no MSYS child is the proof.
            'an empty ps -W listing' => ['', true, 1, 0],
            'a listing with an unrecognized header' => [
                "PID PPID COMMAND\n 7070 1 C:\\Program Files\\nodejs\\node.exe\n",
                true,
                1,
                0,
            ],
            'the launcher row shown as a full command line' => [
                $header . "     7070       0       0       7070  ?              0 10:01:02 C:\\Program Files\\Git\\bin\\bash.exe -c sleep 40 & sleep 40 & wait\n",
                true,
                $undetermined,
                0,
            ],
            'the launcher row shown as a bare Cygwin name' => [
                $header . "     7070       0       0       7070  ?              0 10:01:02 bash\n",
                true,
                $undetermined,
                0,
            ],
            'the launcher row with a status letter before the PID' => [
                $header . "I    7070       0       0       7070  ?              0 10:01:02 /usr/bin/bash\n",
                true,
                $undetermined,
                0,
            ],
            // A non-bash image whose argv names bash.exe is still not a
            // launcher: the line is cut at its first `.exe ` first.
            'a non-bash image whose argv names bash.exe' => [
                $header . "     7070       0       0       7070  ?              0 10:01:02 C:\\Program Files\\nodejs\\node.exe C:\\Program Files\\Git\\bin\\bash.exe\n",
                false,
                $undetermined,
                0,
            ],
            // A recognized listing without the pid in the WINPID column says
            // it is gone (master's decision): no query, and nothing to kill.
            'a listing with no row for the pid' => [$noRow, false, 1, 0],
            'a pid that appears only as a bash row\'s PPID' => [
                $header . "     8080    7070    8080       8080  ?              0 10:01:02 C:\\Program Files\\Git\\bin\\bash.exe\n",
                false,
                1,
                0,
            ],
            'a failed query under a launcher row' => [$launcher, true, $undetermined, 1],
            'a failed query under a listing with no row for the pid' => [$noRow, false, 1, 1],
            'a query that could not start under an empty listing' => ['', true, $undetermined, 127],
        ];
    }

    /**
     * CIF-9 review fix: the PowerShell child query ran for every pid that was
     * not an MSYS process, so killing a native node.exe or php.exe on a host
     * with Git bash first started powershell.exe for a CIM query (seconds
     * cold, up to its 15 s timeout(1) bound on a wedged WMI). Master's gate
     * runs it only when `ps -W` lists the pid in the WINPID column under a
     * bash image (image path, command line or bare name), or when the
     * listing's header is not recognized at all.
     * The script runs for real under bash here, with stand-in `ps` and
     * `powershell.exe` on PATH (the real timeout(1) wraps the stand-in);
     * Linux has no /proc/<pid>/winpid, so the pid lookup misses exactly as it
     * does for a native Windows pid.
     *
     * CIF-9 review fix: a failed query, or a launcher row with no MSYS child
     * found, used to exit 1 like a proven native pid, so the plain walk's
     * success was narrated as the whole tree's kill while the launcher's usr\bin
     * bash and its fork-orphaned children survived. Those exit
     * STEP_UNDETERMINED now; exit 1 is left to a listing that proves it.
     *
     * CIF-9 review fix: a native pid whose `ps -W` row names no bash also
     * exited 1, although its children were never listed. A node.exe running
     * `bash -c 'sleep 40 & wait'` then had the plain walk's success reported
     * as a whole-tree kill while the fork-orphaned sleep.exe survived. That
     * row still skips the PowerShell query, but exits STEP_UNDETERMINED, so
     * the kill is reported as failed.
     */
    #[\PHPUnit\Framework\Attributes\Group('posix-only')]
    #[\PHPUnit\Framework\Attributes\DataProvider('psListings')]
    public function testThePowershellChildQueryRunsOnlyForABashLauncherPid(
        string $listing,
        bool $queries,
        int $expectedExit,
        int $queryExit,
    ): void {
        $bash = \is_executable('/bin/bash') ? '/bin/bash' : (\is_executable('/usr/bin/bash') ? '/usr/bin/bash' : '');
        if ($bash === '') {
            self::markTestSkipped('needs bash to run the MSYS script');
        }

        $dir = \sys_get_temp_dir() . '/wtk-ps-' . \bin2hex(\random_bytes(6));
        self::assertTrue(\mkdir($dir));
        $listingFile = $dir . '/listing';
        $marker = $dir . '/powershell-ran';
        \file_put_contents($listingFile, $listing);
        \file_put_contents($dir . '/ps', "#!/bin/sh\ncat " . \escapeshellarg($listingFile) . "\n");
        \file_put_contents($dir . '/powershell.exe', "#!/bin/sh\n: > " . \escapeshellarg($marker) . "\nexit {$queryExit}\n");
        \chmod($dir . '/ps', 0755);
        \chmod($dir . '/powershell.exe', 0755);

        try {
            $env = ['PATH' => $dir . ':' . (string) \getenv('PATH')];
            $process = \proc_open(
                WindowsTaskKill::msysGroupKillArgv(7070, $bash),
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                $env,
            );
            self::assertIsResource($process);
            \fclose($pipes[0]);
            $stderr = (string) \stream_get_contents($pipes[2]);
            \fclose($pipes[1]);
            \fclose($pipes[2]);

            self::assertSame($expectedExit, \proc_close($process), 'the step\'s verdict on the pid: ' . $stderr);
            self::assertSame($queries, \is_file($marker), $queries
                ? 'a bash launcher pid (or a listing whose header is not recognized) must still be asked for its children'
                : 'a native non-bash pid must never start powershell.exe');
        } finally {
            foreach (['ps', 'powershell.exe', 'listing', 'powershell-ran'] as $name) {
                @\unlink($dir . '/' . $name);
            }
            @\rmdir($dir);
        }
    }

    /**
     * Each row: the fake /proc pids taskkill's walk removes, the pids whose
     * own SIGKILL is refused, the script's expected exit, and the Windows
     * pids the TerminateProcess backstop must name (in /proc order): only
     * processes whose own signal failed and that are still listed.
     *
     * @return array<string, array{list<int>, list<int>, int, list<int>}>
     */
    public static function groupLeavers(): array
    {
        return [
            // The review scenario: the walk took bash, the group signal found
            // no member, and a sleep under its own pgid is still alive.
            'a descendant outside the group whose signal fails' => [[100, 500], [200], 2, [7171]],
            'a descendant outside the group that is signalled' => [[100, 500], [], 0, []],
            'every process already gone after the walk' => [[100, 200, 400, 500], [], 0, []],
            // The group signal failed while 500 is still listed in the group:
            // its winpid is the backstop's only target, and the listing still
            // answers 2. 200 and 400 took their pid signal and are not named.
            'a group whose signal fails with a member still listed' => [[100], [], 2, [7474]],
        ];
    }

    /**
     * CIF-9 review fix: a group signal that failed with no /proc entry left
     * on the pgid exited 0, so a member that had left the group (its own
     * pgid) was never signalled or checked, the walk was skipped and the
     * result narrated "the command and its process group were killed" while
     * that member ran on. The script now records the MSYS descendants of the
     * bash it found before anything dies, signals each one outside the group
     * by pid, and exits 2 while a refused one is still listed.
     *
     * CIF-9-WIN-FIX: 500 is a descendant inside the group, so the group kill
     * is its only signal and it is never signalled again by pid. A process
     * whose own signal failed and that is still listed is terminated by its
     * Windows pid; one whose signal went out is never named again.
     *
     * The script runs for real under bash against a fake /proc (its paths
     * rewritten to a temp dir), a stand-in taskkill on PATH and a `kill`
     * function that shadows the builtin and logs every target.
     *
     * @param list<int> $walked
     * @param list<int> $refused
     * @param list<int> $terminated
     */
    #[\PHPUnit\Framework\Attributes\Group('posix-only')]
    #[\PHPUnit\Framework\Attributes\DataProvider('groupLeavers')]
    public function testADescendantThatLeftTheGroupIsSignalledAndCheckedByPid(
        array $walked,
        array $refused,
        int $expectedExit,
        array $terminated,
    ): void {
        // 100 is the MSYS bash (winpid 7070); 200 is its backgrounded sleep
        // under its own pgid; 400 is 200's child; 500 is a sleep inside the
        // group; 300 is unrelated.
        $procs = [
            100 => [7070, 100, 1],
            200 => [7171, 200, 100],
            400 => [7272, 400, 200],
            500 => [7474, 100, 100],
            300 => [7373, 300, 1],
        ];
        // The group signal always fails here, as it does once the walk has
        // taken every member still in the group.
        [$exit, $killed, $taskkills, $stderr] = $this->runMsysScriptAgainstFakeProc($procs, $walked, $refused, false);

        self::assertSame($expectedExit, $exit, 'the step\'s verdict: ' . $stderr);
        self::assertSame('-100', $killed[0] ?? null, 'the group signal goes out first');
        foreach (['200', '400'] as $descendant) {
            self::assertContains($descendant, $killed, "descendant {$descendant} is signalled by pid");
        }
        self::assertNotContains('300', $killed, 'a process outside the tree is never signalled');
        self::assertNotContains('500', $killed, 'a group member is signalled by the group kill only');
        self::assertNotContains('100', $killed, 'the bash is signalled by the group kill only');
        self::assertSame('/T /F /PID 7070', $taskkills[0] ?? null, 'the walk runs first');
        self::assertSame(
            $terminated === [] ? null : '/F /PID ' . \implode(' /PID ', $terminated),
            $taskkills[1] ?? null,
            'only a failed signal still listed is terminated by its Windows pid',
        );
    }

    /**
     * CIF-9-WIN-FIX review fix, the windows-smoke timeout leg's shape: bash
     * and both backgrounded sleeps share one group, and the group signal
     * lands. The async port also signalled each sleep by pid right after the
     * group kill, and the first CIF-9-WIN-FIX shape replaced that second
     * SIGKILL with a `taskkill /F` of every member still listed, mid-exit
     * sleeps included: a second termination either way. A landed group kill
     * is now the only termination its members get, as in the pre-port
     * script; the only taskkill is the walk. 600 is in another group and is
     * never named. No tasklist runs here, so the /proc verdict decides; the
     * settle wait that answers CI run 48209200983 is pinned by
     * testASignalledProcessStillInTasklistHoldsTheVerdictUntilItIsGone().
     */
    #[\PHPUnit\Framework\Attributes\Group('posix-only')]
    public function testALandedGroupKillIsTheOnlyTerminationItsMembersGet(): void
    {
        $procs = [
            100 => [7070, 100, 1],
            200 => [7171, 100, 100],
            201 => [7172, 100, 100],
            600 => [7676, 600, 1],
        ];
        [$exit, $killed, $taskkills, $stderr] = $this->runMsysScriptAgainstFakeProc($procs, [100], [], true);

        self::assertSame(0, $exit, 'the step\'s verdict: ' . $stderr);
        self::assertSame(['-100'], $killed, 'the group kill is the only signal: no member is signalled twice');
        self::assertSame(['/T /F /PID 7070'], $taskkills, 'no member still listed after a landed group kill is terminated again');
    }

    /**
     * Review fix (CIF-9-WIN-FIX): a refused TerminateProcess backstop must
     * never be reported as a kill. The backstop now names only processes
     * whose own signal failed, so the listing checks after it decide: a
     * target still listed answers 2 whatever taskkill said, and one the
     * backstop ended answers 0. 200 and 201 left the group, so each is
     * signalled by pid, and both of those signals are refused.
     *
     * @return array<string, array{list<int>, bool, int}>
     */
    public static function refusedSignals(): array
    {
        return [
            'a backstop that is refused too' => [[200], false, 2],
            'a backstop that ends its targets' => [[], true, 0],
        ];
    }

    /**
     * @param list<int> $denied
     */
    #[\PHPUnit\Framework\Attributes\Group('posix-only')]
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedSignals')]
    public function testARefusedSignalIsBackstoppedByWinpidAndJudgedByTheListing(array $denied, bool $backstopEnds, int $expected): void
    {
        $procs = [
            100 => [7070, 100, 1],
            200 => [7171, 200, 100],
            201 => [7172, 201, 100],
        ];
        [$exit, $killed, $taskkills, $stderr] = $this->runMsysScriptAgainstFakeProc($procs, [100], [200, 201], true, $denied, $backstopEnds);

        self::assertSame($expected, $exit, 'the step\'s verdict: ' . $stderr);
        self::assertSame(['-100', '200', '201'], $killed, 'the group kill, then each process outside the group once');
        self::assertSame(['/T /F /PID 7070', '/F /PID 7171 /PID 7172'], $taskkills);
    }

    /**
     * Each row: whether the group signal lands, how many tasklist reads list
     * the two sleeps (-1: every read, until the settle bound), the step's
     * expected exit, and the tasklist reads expected (null: at least two).
     *
     * @return array<string, array{bool, int, int, ?int}>
     */
    public static function settleListings(): array
    {
        return [
            // CI run 48209200983: the group kill landed, the sleeps were
            // still running when the step used to exit 0, gone seconds later.
            'the sleeps leave tasklist on its third read' => [true, 2, 0, 3],
            'the sleeps are gone at the first read' => [true, 0, 0, 1],
            'a sleep still running at the settle bound' => [true, -1, 2, null],
            // Review fix (CIF-9-WIN-FIX): the group signal failed, the
            // TerminateProcess backstop ended both sleeps, and their /proc
            // entries linger. The /proc checks alone exit 2 here; tasklist,
            // which no longer lists them, decides.
            'a backstop that ended processes /proc still lists' => [false, 0, 0, 1],
        ];
    }

    /**
     * CIF-9-WIN-FIX review fix, the root cause of CI run 48209200983: the
     * step exited 0 as soon as its signals went out, so tree() said "killed"
     * while both sleep.exe still ran, and the sync timeout leg's census found
     * them. The script now reads `tasklist` until no process it recorded
     * before the kill (by Windows pid) is listed, up to KILL_SETTLE_SECONDS
     * (shortened to 2 s here), and exits 2 if one still is.
     */
    #[\PHPUnit\Framework\Attributes\Group('posix-only')]
    #[\PHPUnit\Framework\Attributes\DataProvider('settleListings')]
    public function testASignalledProcessStillInTasklistHoldsTheVerdictUntilItIsGone(
        bool $groupSucceeds,
        int $listedReads,
        int $expectedExit,
        ?int $expectedReads,
    ): void {
        $procs = [
            100 => [7070, 100, 1],
            200 => [7171, 100, 100],
            201 => [7172, 100, 100],
            600 => [7676, 600, 1],
        ];
        $started = \microtime(true);
        [$exit, $killed, $taskkills, $stderr, $reads] = $this->runMsysScriptAgainstFakeProc(
            $procs,
            [100],
            [],
            $groupSucceeds,
            [],
            false,
            [[7171, 7172], $listedReads],
        );
        $elapsed = \microtime(true) - $started;

        self::assertSame($expectedExit, $exit, 'the step\'s verdict: ' . $stderr);
        self::assertSame(['-100'], $killed, 'the group kill is the only signal');
        self::assertSame('/NH /FO CSV', $reads[0] ?? null, 'the census is the Windows process table');
        if ($expectedReads === null) {
            self::assertGreaterThanOrEqual(2, \count($reads), 'a process still listed is read again');
            self::assertLessThan(10.0, $elapsed, 'the wait ends at its bound');
        } else {
            self::assertCount($expectedReads, $reads, 'tasklist is read until no recorded process is listed');
        }
        if (!$groupSucceeds) {
            self::assertSame(['/T /F /PID 7070', '/F /PID 7171 /PID 7172'], $taskkills, 'the backstop named both sleeps');
        }
    }

    /**
     * Review fix (CIF-9-WIN-FIX): a descendant outside the group whose pid
     * signal is refused and whose winpid cannot be read is never recorded
     * for the settle wait, so tasklist cannot vouch for it. The group leader
     * is recorded and gone from tasklist, which used to exit 0 while 200's
     * /proc entry was still there; the step now checks /proc for every
     * refused pid it has no Windows pid for, and exits 2.
     */
    #[\PHPUnit\Framework\Attributes\Group('posix-only')]
    public function testARefusedDescendantWithNoReadableWinpidIsCheckedInProcAfterTasklist(): void
    {
        $procs = [
            100 => [7070, 100, 1],
            200 => [7171, 200, 100],
        ];
        [$exit, $killed, $taskkills, $stderr, $reads] = $this->runMsysScriptAgainstFakeProc(
            $procs,
            [100],
            [200],
            true,
            [],
            false,
            [[7171], -1],
            [200],
        );

        self::assertSame(2, $exit, 'a refused descendant still in /proc is not reported as a kill: ' . $stderr);
        self::assertSame(['-100', '200'], $killed, 'the group kill, then the descendant outside the group by pid');
        self::assertSame(['/T /F /PID 7070'], $taskkills, 'no Windows pid was read for 200, so no backstop names it');
        self::assertCount(1, $reads, 'tasklist no longer lists the one recorded process at its first read');
    }

    /**
     * Each row: the fake /proc pids taskkill's walk removes and the step's
     * expected exit.
     *
     * @return array<string, array{list<int>, int}>
     */
    public static function unreadableWinpidMembers(): array
    {
        return [
            'a member with no readable winpid still in /proc' => [[100], 2],
            'a member with no readable winpid that is gone' => [[100, 200], 0],
        ];
    }

    /**
     * Review fix (CIF-9-WIN-FIX): a group member whose winpid cannot be read
     * at classification was skipped before it was recorded, so when the
     * group kill landed and tasklist no longer listed the recorded members,
     * the step exited 0 without anything having seen that member go. Every
     * recorded process without a readable Windows pid is now waited on by
     * its /proc entry within the settle bound: 200 still listed at the bound
     * exits 2, and 200 gone exits 0.
     *
     * @param list<int> $walked
     */
    #[\PHPUnit\Framework\Attributes\Group('posix-only')]
    #[\PHPUnit\Framework\Attributes\DataProvider('unreadableWinpidMembers')]
    public function testAGroupMemberWithNoReadableWinpidIsWaitedOnInProc(array $walked, int $expectedExit): void
    {
        $procs = [
            100 => [7070, 100, 1],
            200 => [7171, 100, 100],
            201 => [7172, 100, 100],
        ];
        $started = \microtime(true);
        [$exit, $killed, $taskkills, $stderr, $reads] = $this->runMsysScriptAgainstFakeProc(
            $procs,
            $walked,
            [],
            true,
            [],
            false,
            [[7172], 0],
            [200],
        );
        $elapsed = \microtime(true) - $started;

        self::assertSame($expectedExit, $exit, 'the step\'s verdict: ' . $stderr);
        self::assertSame(['-100'], $killed, 'the group kill is the only signal');
        self::assertSame(['/T /F /PID 7070'], $taskkills, 'a landed group kill names no member again');
        self::assertCount(1, $reads, 'tasklist no longer lists the recorded member at its first read');
        if ($expectedExit === 2) {
            self::assertGreaterThanOrEqual(1.0, $elapsed, 'the /proc wait runs to the settle bound');
            self::assertLessThan(10.0, $elapsed, 'the /proc wait ends at its bound');
        }
    }

    /**
     * Run the MSYS step's script under a real bash against a fake /proc.
     *
     * $procs maps an MSYS pid to [winpid, pgid, ppid]; the stand-in taskkill
     * logs its argv and removes the $walked entries, and its backstop call
     * (no /T) exits 1 while any $denied entry exists, leaving every entry in
     * place, and otherwise removes the entries whose winpid it names when
     * $backstopEnds; the `kill` function logs every target and refuses the
     * $refused pids, and the group signal succeeds only when $groupSucceeds.
     * The pid handed to the script is 7070, the winpid of /proc/100.
     * With $tasklist = [winpids, n] a stand-in tasklist logs its argv and
     * lists those winpids on its first n reads (every read, 0.2 s apart,
     * when n is -1), and the settle bound is cut to 2 s (bash's whole-second
     * SECONDS, so at least one full second); without it no
     * tasklist is on PATH, as on Linux, and the /proc checks decide. The
     * $noWinpid entries get no winpid file, so the script cannot read their
     * Windows pid.
     *
     * @param array<int, array{int, int, int}> $procs
     * @param list<int> $walked
     * @param list<int> $refused
     * @param list<int> $denied
     * @param null|array{list<int>, int} $tasklist
     * @param list<int> $noWinpid
     * @return array{int, list<string>, list<string>, string, list<string>}
     */
    private function runMsysScriptAgainstFakeProc(
        array $procs,
        array $walked,
        array $refused,
        bool $groupSucceeds,
        array $denied = [],
        bool $backstopEnds = false,
        ?array $tasklist = null,
        array $noWinpid = [],
    ): array {
        $bash = \is_executable('/bin/bash') ? '/bin/bash' : (\is_executable('/usr/bin/bash') ? '/usr/bin/bash' : '');
        if ($bash === '') {
            self::markTestSkipped('needs bash to run the MSYS script');
        }

        $dir = \sys_get_temp_dir() . '/wtk-proc-' . \bin2hex(\random_bytes(6));
        $fake = $dir . '/proc';
        $bin = $dir . '/bin';
        $log = $dir . '/killed';
        $taskkillLog = $dir . '/taskkill';
        $tasklistLog = $dir . '/tasklist';
        self::assertTrue(\mkdir($fake, 0777, true));
        self::assertTrue(\mkdir($bin));
        foreach ($procs as $pid => [$winpid, $pgid, $ppid]) {
            \mkdir($fake . '/' . $pid);
            if (!\in_array($pid, $noWinpid, true)) {
                \file_put_contents("{$fake}/{$pid}/winpid", "{$winpid}\n");
            }
            \file_put_contents("{$fake}/{$pid}/pgid", "{$pgid}\n");
            \file_put_contents("{$fake}/{$pid}/ppid", "{$ppid}\n");
            if (\in_array($pid, $walked, true)) {
                \touch("{$fake}/{$pid}/walked");
            }
            if (\in_array($pid, $refused, true)) {
                \touch("{$fake}/{$pid}/refuse");
            }
            if (\in_array($pid, $denied, true)) {
                \touch("{$fake}/{$pid}/deny");
            }
        }
        \file_put_contents(
            $bin . '/taskkill',
            "#!/bin/sh\necho \"\$*\" >> \"\$TASKKILL_LOG\"\n"
                . "if [ \"\$1\" != /T ]; then for f in \"\$FAKE\"/*/deny; do [ -e \"\$f\" ] && exit 1; done; "
                . ($backstopEnds
                    ? "for a in \"\$@\"; do for d in \"\$FAKE\"/[0-9]*; do "
                        . "[ \"\$(cat \"\$d/winpid\" 2>/dev/null)\" = \"\$a\" ] && rm -rf \"\$d\"; done; done; "
                    : '')
                . "fi\n"
                . "for f in \"\$FAKE\"/*/walked; do [ -e \"\$f\" ] && rm -rf \"\${f%/walked}\"; done\nexit 0\n",
        );
        \chmod($bin . '/taskkill', 0755);
        if ($tasklist !== null) {
            [$listedPids, $listedReads] = $tasklist;
            \file_put_contents(
                $bin . '/tasklist',
                "#!/bin/sh\necho \"\$*\" >> \"\$TASKLIST_LOG\"\nn=\$((\$(wc -l < \"\$TASKLIST_LOG\")))\n"
                    . "printf '\"System\",\"4\",\"Services\",\"0\",\"144 K\"\\r\\n'\n"
                    . "if [ {$listedReads} -lt 0 ] || [ \$n -le {$listedReads} ]; then "
                    . "for y in " . \implode(' ', $listedPids) . "; do "
                    . "printf '\"sleep.exe\",\"%s\",\"Console\",\"2\",\"5,188 K\"\\r\\n' \"\$y\"; done; fi\n"
                    . ($listedReads < 0 ? "sleep 0.2\n" : '')
                    . "exit 0\n",
            );
            \chmod($bin . '/tasklist', 0755);
        }

        $stub = 'kill() { [ "$1" = -9 ] && shift; [ "$1" = -- ] && shift; echo "$1" >> "$LOG"; '
            . 'case "$1" in -*) ' . ($groupSucceeds ? 'return 0' : 'return 1') . ';; esac; [ -e "$FAKE/$1" ] || return 1; '
            . '[ -e "$FAKE/$1/refuse" ] && return 1; return 0; }; ';
        $argv = WindowsTaskKill::msysGroupKillArgv(7070, $bash);
        $argv[2] = $stub . \str_replace('/proc/', $fake . '/', $argv[2]);
        if ($tasklist !== null) {
            $settle = 'SECONDS+' . WindowsTaskKill::KILL_SETTLE_SECONDS . ')';
            self::assertStringContainsString($settle, $argv[2], 'the settle bound is the declared constant');
            $argv[2] = \str_replace($settle, 'SECONDS+2)', $argv[2]);
        }

        try {
            $env = [
                'PATH' => $bin . ':' . (string) \getenv('PATH'),
                'FAKE' => $fake,
                'LOG' => $log,
                'TASKKILL_LOG' => $taskkillLog,
                'TASKLIST_LOG' => $tasklistLog,
            ];
            $process = \proc_open($argv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
            self::assertIsResource($process);
            \fclose($pipes[0]);
            $stderr = (string) \stream_get_contents($pipes[2]);
            \fclose($pipes[1]);
            \fclose($pipes[2]);
            $exit = \proc_close($process);

            $read = static fn (string $file): array => \is_file($file)
                ? \explode("\n", \trim((string) \file_get_contents($file)))
                : [];

            return [$exit, $read($log), $read($taskkillLog), $stderr, $read($tasklistLog)];
        } finally {
            \exec('rm -rf ' . \escapeshellarg($dir) . ' 2>&1');
        }
    }

    public function testANonPositivePidIsRefusedBeforeTheRunnerIsEvenTouched(): void
    {
        // kill(0) means "signal everything the caller may" — vast, and never
        // what a teardown meant. The refusal must precede the runner so a
        // forged or drifted 0 cannot reach ANY execution path.
        $touched = 0;
        WindowsTaskKill::setRunnerForTesting(
            static function (array $argv) use (&$touched): bool {
                $touched++;

                return true;
            }
        );

        self::assertFalse(WindowsTaskKill::tree(0));
        self::assertFalse(WindowsTaskKill::tree(-1));
        self::assertSame(0, $touched, 'the refusal is at the door, not inside the runner');
    }

    public function testTheRunnerSeesTheExactArgvAndItsAnswerPassesThrough(): void
    {
        $seen = null;
        WindowsTaskKill::setRunnerForTesting(
            static function (array $argv) use (&$seen): bool {
                $seen = $argv;

                return true;
            }
        );
        self::assertTrue(WindowsTaskKill::tree(4321));
        self::assertSame(WindowsTaskKill::treeArgv(4321), $seen);

        WindowsTaskKill::setRunnerForTesting(
            static fn (array $argv): bool => false
        );
        self::assertFalse(WindowsTaskKill::tree(4322), 'a reported-failed tree kill must not read as killed');
    }

    public function testTheDefaultRunnerAnswersFromTheChildExitStatus(): void
    {
        // EXEC as data: a successful child is true, a failed one is false,
        // BOTH drained to EOF and reaped — the exit-status contract taskkill
        // would ride on Windows is tested here with real local binaries.
        // The PHP binary stands in for /bin/true and /bin/false so the leg
        // runs on a Windows host too.
        self::assertTrue($this->driveTreeKillRunner([\PHP_BINARY, '-r', 'exit(0);']));
        self::assertFalse($this->driveTreeKillRunner([\PHP_BINARY, '-r', 'exit(1);']));
    }

    #[\PHPUnit\Framework\Attributes\Group('posix-only')]
    public function testTheMissingBinaryLegReturnsFalseQuicklyThroughTheRealTreePath(): void
    {
        // tree()'s un-seamed default runner on THIS host: 'taskkill' is a
        // Windows binary that does not exist here (asserted precondition, so
        // a weird box fails loudly instead of silently changing the case),
        // and the answer must be false WITHOUT hanging — the child's exec
        // failure is status 127, drain sees immediate EOF, proc_close reaps.
        if (\PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Every Windows host carries taskkill; this leg pins the binary-missing path of a POSIX host.');
        }
        self::assertSame('', ProcessContainment::locateOnPath('taskkill'), 'this box must not carry a taskkill');

        $started = \hrtime(true);
        self::assertFalse(WindowsTaskKill::tree(4242));
        $elapsedSeconds = (\hrtime(true) - $started) / 1_000_000_000;
        self::assertLessThan(WindowsTaskKill::childBoundSeconds(), $elapsedSeconds, 'an instant exec failure must not cost the bound');
    }

    public function testAWedgedChildIsTerminatedAtTheDeclaredBoundNotWaitedOut(): void
    {
        // E646's declared-bound shape: the killer child is BOUNDED, and this
        // pins that a child which never closes its pipes is stopped at the
        // bound (tick scale via the test seam) and judged failed — the
        // teardown can never be extended past the window by the killer
        // itself. A two-second sleep stands in for a wedged taskkill: the
        // 0.4 s bound fires long before it, and the short residue is a
        // deliberate suite-hygiene trade over leaving a 30 s orphan to make
        // a point the bound constant already proves.
        WindowsTaskKill::setChildBoundForTesting(0.4);

        $started = \hrtime(true);
        $verdict = $this->driveTreeKillRunner([\PHP_BINARY, '-r', 'sleep(2);']);
        $elapsedSeconds = (\hrtime(true) - $started) / 1_000_000_000;

        self::assertFalse($verdict, 'a wedged killer is a failed kill, never an assumed one');
        self::assertGreaterThanOrEqual(0.3, $elapsedSeconds, 'the bound must actually be waited to, not skipped');
        self::assertLessThan(1.8, $elapsedSeconds, 'the bound must FIRE, not be waited out by the stand-in');
    }

    public function testTheSpawnIsRoutedThroughSpawnSpecAndReapedInTheSameFunction(): void
    {
        // Structure pins for the child-lifetime guards: spawnSpec FIRST (the
        // Windows host answers it with "no wrapper", so the argv rides the
        // array form), ONE proc_open, and proc_close in the same function on
        // the drain's heels — the short-lived classification the scanner
        // looks for, kept honest by bytes rather than by an assertion count.
        $source = (string) file_get_contents((new \ReflectionClass(WindowsTaskKill::class))->getFileName());
        $bodyStart = strpos($source, 'private static function runTreeKill');
        self::assertIsInt($bodyStart, 'the runner moved out of its method — re-derive this slice');
        $body = substr($source, $bodyStart);

        $spawnAt = strpos($body, 'spawnSpec(');
        $openAt = strpos($body, 'proc_open(');
        $closeAt = strpos($body, 'proc_close(');
        self::assertIsInt($spawnAt);
        self::assertIsInt($openAt);
        self::assertIsInt($closeAt);
        self::assertLessThan($openAt, $spawnAt, 'the spec must come from spawnSpec BEFORE it is opened');
        self::assertLessThan($closeAt, $openAt);
        self::assertSame(1, substr_count($body, 'proc_open('), 'ONE spawn site, name-classifiable by the guards');

        // And the Windows fact itself: cmd.exe never appears as a QUOTED
        // literal (the only spelling that could reach an argv or a spawn —
        // the prose above names it precisely to forbid that).
        self::assertStringNotContainsString("'cmd.exe'", $source, 'the no-cmd.exe rule is a code fact, not a comment');
        self::assertStringNotContainsString('"cmd.exe"', $source);
    }

    public function testTerminateRoutesALiveHandleThroughTheTreeKillByRealPid(): void
    {
        // The terminate() Windows arm EXECs on this box: the child is a real
        // process, proc_get_status yields its REAL pid, and the injected
        // runner must see exactly the tree-kill argv for THAT pid. The arm
        // answering true on a faked-true runner proves routing; the child is
        // then reaped here because the fake, by design, killed nothing.
        $seenPid = null;
        $this->armWindowsKill(
            static function (array $argv) use (&$seenPid): bool {
                $seenPid = (int) ($argv[4] ?? 0);

                return true;
            }
        );

        $process = proc_open(ProcessContainment::spawnSpec([\PHP_BINARY, '-r', 'sleep(5);']), [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $realPid = (int) proc_get_status($process)['pid'];

        try {
            self::assertTrue(ProcessContainment::terminate($process));
            self::assertSame($realPid, $seenPid, 'terminate must tree-kill the handle ITSELF leads, by its real pid');
        } finally {
            proc_terminate($process, 9);
            proc_close($process);
        }
    }

    public function testTerminateFallsToProcTerminateOnlyWhenTheTreeKillCannotBeCarried(): void
    {
        // Runner answers FALSE — the arm must NOT claim success; proc_-
        // terminate then reaches the direct child, which for a five-second
        // sleep is observably a stop: status flips from running shortly
        // after. (The Windows host's own claim that only proc_terminate
        // remains is exactly what this leg pins the SHAPE of.)
        $this->armWindowsKill(static fn (array $argv): bool => false);

        $process = proc_open(ProcessContainment::spawnSpec([\PHP_BINARY, '-r', 'sleep(5);']), [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);

        try {
            self::assertTrue(ProcessContainment::terminate($process));
            // proc_terminate succeeded on the fallback leg — the direct
            // child is stopped even though the fake tree kill failed; the
            // return value belongs to proc_terminate, which is the honest
            // last-resort semantics this arm documents.
            $deadline = \hrtime(true) + 2_000_000_000;
            while (\proc_get_status($process)['running'] ?? false) {
                if (\hrtime(true) >= $deadline) {
                    self::fail('the proc_terminate fallback leg never stopped the direct child');
                }
                \usleep(10_000);
            }
        } finally {
            proc_close($process);
        }
    }

    public function testTerminatePidAnswersThroughTheTreeKillOnWindows(): void
    {
        $this->armWindowsKill(static fn (array $argv): bool => $argv[4] === '777');

        self::assertTrue(ProcessContainment::terminatePid(777, 15));
        self::assertFalse(ProcessContainment::terminatePid(778, 9));
        self::assertFalse(ProcessContainment::terminatePid(0), 'the pid-at-the-door refusal rides the Windows arm too');
        self::assertFalse(ProcessContainment::terminatePid(-3));
    }

    public function testKillTreeOnWindowsCarriesOneForceKillAndSkipsThePosixLadder(): void
    {
        $calls = [];
        $this->armWindowsKill(
            static function (array $argv) use (&$calls): bool {
                $calls[] = $argv;

                return true;
            }
        );

        // The grace parameter is NOT waited on Windows: taskkill /T /F is
        // already the terminal force, so exactly ONE argv goes out whether
        // a grace was offered or not, and the call returns immediately —
        // pinned by the count, the shapes, and the elapsed window below.
        $started = \hrtime(true);
        ProcessContainment::killTree(811);
        ProcessContainment::killTree(812, 30.0);
        $elapsedSeconds = (\hrtime(true) - $started) / 1_000_000_000;

        self::assertCount(2, $calls);
        self::assertSame(WindowsTaskKill::treeArgv(811), $calls[0]);
        self::assertSame(WindowsTaskKill::treeArgv(812), $calls[1]);
        self::assertLessThan(2.0, $elapsedSeconds, 'the grace must not be spent waiting on a host whose kill is already maximal');

        // Refusal edges, runner untouched:
        $before = count($calls);
        ProcessContainment::killTree(0);
        ProcessContainment::killTree(-5);
        ProcessContainment::killTree((int) getmypid());
        self::assertCount($before, $calls, 'pid 0, negatives and the caller itself never reach the killer');
    }

    public function testKillTreeAsyncResolvesAtOnceThroughTheSameWindowsArm(): void
    {
        $calls = [];
        $this->armWindowsKill(
            static function (array $argv) use (&$calls): bool {
                $calls[] = $argv;

                return true;
            }
        );

        $settled = false;
        $value = 'unset';
        ProcessContainment::killTreeAsync(909, null, 30.0)->then(
            static function ($v) use (&$settled, &$value): void {
                $settled = true;
                $value = $v;
            }
        );

        // With no MSYS bash and a runner that answers at once, the promise
        // resolves SYNCHRONOUSLY: there is no grace to spend and no ladder to
        // walk. A real walk child is polled on the loop instead (see the
        // async legs below), but the grace is never consulted either way.
        self::assertTrue($settled, 'the Windows arm resolves at once');
        self::assertNull($value);
        self::assertSame([WindowsTaskKill::treeArgv(909)], $calls);

        $refused = false;
        ProcessContainment::killTreeAsync(0)->then(static function () use (&$refused): void {
            $refused = true;
        });
        self::assertTrue($refused, 'a refused pid still resolves, silently');
        self::assertSame([WindowsTaskKill::treeArgv(909)], $calls, 'without a second kill going out');
    }

    /**
     * CIF-9 review fix: the MSYS step may start powershell.exe for a CIM
     * query, which takes seconds cold, and killTreeAsync() ran it through the
     * synchronous tree(), so the Chat cancel of three Bash jobs froze the
     * loop for three cold starts. The Windows arm now leaves the step to the
     * loop: each call returns a pending promise with only the step started,
     * and the plain walk goes out once that step answers.
     */
    public function testKillTreeAsyncLeavesTheMsysStepToTheLoopInsteadOfWaitingOnIt(): void
    {
        $bash = 'C:\\Git\\bin\\bash.exe';
        $calls = [];
        $steps = [];
        WindowsTaskKill::setMsysBashForTesting($bash);
        $this->armWindowsKill(static function (array $argv) use (&$calls, &$steps): mixed {
            $calls[] = $argv;
            if ($argv[0] === 'taskkill') {
                return 0;
            }
            $steps[] = $step = new \React\Promise\Deferred();

            return $step->promise();
        });

        $settled = [];
        foreach ([601, 602, 603] as $pid) {
            ProcessContainment::killTreeAsync($pid)->then(static function () use (&$settled, $pid): void {
                $settled[] = $pid;
            });
        }

        self::assertSame([], $settled, 'no kill may settle while its MSYS step is still running');
        self::assertSame(
            [
                WindowsTaskKill::msysGroupKillArgv(601, $bash),
                WindowsTaskKill::msysGroupKillArgv(602, $bash),
                WindowsTaskKill::msysGroupKillArgv(603, $bash),
            ],
            $calls,
            'all three steps start at once; none is waited on before the next kill goes out',
        );

        // The step answers "no MSYS process here" (exit 1): the walk follows.
        $steps[1]->resolve(1);
        self::assertSame([602], $settled);
        self::assertSame(WindowsTaskKill::treeArgv(602), $calls[3]);

        // A confirmed step already ran the walk itself; nothing else goes out.
        $steps[0]->resolve(0);
        $steps[2]->resolve(0);
        self::assertSame([602, 601, 603], $settled);
        self::assertCount(4, $calls);
    }

    public function testTreeAsyncAnswersThroughTheSameVerdictsAsTree(): void
    {
        $bash = 'C:\\Git\\bin\\bash.exe';
        WindowsTaskKill::setMsysBashForTesting($bash);
        $verdicts = [];
        $verdictTable = [
            0 => true,
            1 => true,
            2 => false,
            WindowsTaskKill::STEP_UNDETERMINED => false,
            WindowsTaskKill::STEP_TIMED_OUT => false,
            WindowsTaskKill::STEP_NOT_STARTED => false,
        ];
        foreach ($verdictTable as $step => $expected) {
            WindowsTaskKill::setRunnerForTesting(
                static fn (array $argv): mixed => $argv[0] === 'taskkill' ? 0 : \React\Promise\resolve($step),
            );
            WindowsTaskKill::treeAsync(4321)->then(static function (bool $v) use (&$verdicts, $step): void {
                $verdicts[$step] = $v;
            });
            WindowsTaskKill::setRunnerForTesting(static fn (array $argv): int => $argv[0] === 'taskkill' ? 0 : $step);
            self::assertSame($expected, WindowsTaskKill::tree(4321), "tree() on step {$step}");
            self::assertSame($expected, $verdicts[$step] ?? null, "treeAsync() on step {$step}");
        }

        $refused = null;
        WindowsTaskKill::treeAsync(0)->then(static function (bool $v) use (&$refused): void {
            $refused = $v;
        });
        self::assertFalse($refused);
    }

    /**
     * The real async step: started, left running, and polled on the loop it
     * is handed. The PHP binary stands in for the MSYS bash; only the
     * polling discipline is under test here.
     */
    public function testTheAsyncStepIsPolledOnTheLoopAndAnswersItsExitStatus(): void
    {
        $loop = new \React\EventLoop\StreamSelectLoop();

        $started = \hrtime(true);
        $promise = $this->startStepAsync([\PHP_BINARY, '-r', 'usleep(300000); exit(1);'], 5.0, $loop);
        $returnedAfter = (\hrtime(true) - $started) / 1_000_000_000;

        $status = $this->settleOn($loop, $promise);
        $elapsedSeconds = (\hrtime(true) - $started) / 1_000_000_000;

        self::assertLessThan(0.2, $returnedAfter, 'starting the step must not wait on it');
        self::assertSame(1, $status, 'the exit status rides the promise');
        self::assertGreaterThanOrEqual(0.25, $elapsedSeconds);
    }

    public function testAnAsyncStepPastItsBoundIsTerminatedAndReportedAsTimedOut(): void
    {
        $loop = new \React\EventLoop\StreamSelectLoop();

        $started = \hrtime(true);
        $status = $this->settleOn($loop, $this->startStepAsync([\PHP_BINARY, '-r', 'sleep(2);'], 0.3, $loop));
        $elapsedSeconds = (\hrtime(true) - $started) / 1_000_000_000;

        self::assertSame(WindowsTaskKill::STEP_TIMED_OUT, $status);
        self::assertGreaterThanOrEqual(0.25, $elapsedSeconds, 'the bound must actually be waited to');
        self::assertLessThan(1.8, $elapsedSeconds, 'the bound must fire, not be waited out by the stand-in');
    }

    public function testTheShutdownSweepSettlesAStepTheLoopNeverPolled(): void
    {
        $loop = new \React\EventLoop\StreamSelectLoop();
        $status = null;
        $this->startStepAsync([\PHP_BINARY, '-r', 'usleep(200000); exit(2);'], 5.0, $loop)
            ->then(static function (int $s) use (&$status): void {
                $status = $s;
            });
        self::assertNull($status);

        WindowsTaskKill::finishPendingSteps();

        self::assertSame(2, $status, 'a loop that stopped mid-step still gets the step settled at shutdown');
    }

    /**
     * CIF-9 review fix: the plain walk after an unconfirmed step ran
     * synchronously inside the tick that saw the step exit, so a wedged
     * taskkill held the loop for up to CHILD_BOUND_SECONDS. The walk is now
     * one more child answered through a promise: the kill stays pending
     * until the walk answers, and nothing waits on it.
     */
    public function testTreeAsyncLeavesThePlainWalkToTheLoopToo(): void
    {
        $bash = 'C:\\Git\\bin\\bash.exe';
        WindowsTaskKill::setMsysBashForTesting($bash);
        $walk = new \React\Promise\Deferred();
        $calls = [];
        $this->armWindowsKill(static function (array $argv) use (&$calls, $walk): mixed {
            $calls[] = $argv;

            return $argv[0] === 'taskkill' ? $walk->promise() : 1;
        });

        $verdict = null;
        WindowsTaskKill::treeAsync(707)->then(static function (bool $v) use (&$verdict): void {
            $verdict = $v;
        });

        self::assertSame(
            [WindowsTaskKill::msysGroupKillArgv(707, $bash), WindowsTaskKill::treeArgv(707)],
            $calls,
            'the walk goes out as soon as the step answers',
        );
        self::assertNull($verdict, 'the kill is not settled while its walk is still running');

        $walk->resolve(0);
        self::assertTrue($verdict, 'a step that proved no MSYS process plus a clean walk is the whole kill');
    }

    /**
     * CIF-9 review fix: a step past its bound had its own tree reaped by a
     * synchronous taskkill inside the timer tick (up to REAP_BOUND_SECONDS on
     * the loop thread). From the timer the reap is now a polled child: the
     * tick returns while it runs, and the step is terminated, closed and
     * reported as timed out only once the reap answers. The stand-in step is
     * a real child; the injected Windows family and runner record the reap
     * without claiming a taskkill ran.
     */
    public function testATimedOutAsyncStepHasItsTreeReapedOnTheLoopNotInsideTheTick(): void
    {
        $reaps = [];
        $reap = new \React\Promise\Deferred();
        $this->armWindowsKill(static function (array $argv, float $bound) use (&$reaps, $reap): mixed {
            $reaps[] = [$argv, $bound];

            return $reap->promise();
        });
        WindowsTaskKill::setChildBoundForTesting(0.4);
        $loop = new \React\EventLoop\StreamSelectLoop();

        $status = null;
        $this->startStepAsync([\PHP_BINARY, '-r', 'sleep(5);'], 0.3, $loop)
            ->then(static function (int $s) use (&$status): void {
                $status = $s;
            });

        $ticks = 0;
        $counter = $loop->addPeriodicTimer(0.05, static function () use (&$ticks): void {
            $ticks++;
        });
        $loop->addTimer(0.9, static fn () => $loop->stop());
        $started = \hrtime(true);
        $loop->run();
        $loop->cancelTimer($counter);
        $elapsedSeconds = (\hrtime(true) - $started) / 1_000_000_000;

        self::assertCount(1, $reaps, 'the timed-out step\'s tree is reaped exactly once');
        [$argv, $bound] = $reaps[0];
        self::assertSame(['taskkill', '/T', '/F', '/PID'], \array_slice($argv, 0, 4));
        self::assertGreaterThan(0, (int) $argv[4], 'the reap targets the step\'s real pid');
        self::assertSame(0.4, $bound, 'the reap runs under the (test-shrunk) reap bound');
        self::assertNull($status, 'the step is not terminated before its reap answers');
        self::assertLessThan(1.5, $elapsedSeconds, 'the loop kept its own schedule while the reap was open');
        self::assertGreaterThanOrEqual(8, $ticks, 'the loop kept ticking after the bound passed');

        $reap->resolve(0);
        self::assertSame(WindowsTaskKill::STEP_TIMED_OUT, $status, 'the step is stopped and reported once the reap answers');
    }

    /**
     * A step settled by the shutdown sweep starts its walk during that sweep,
     * and the sweep settles that walk too instead of dropping it with the
     * copy of the roster it started from.
     */
    public function testTheShutdownSweepAlsoSettlesAChildStartedDuringIt(): void
    {
        $loop = new \React\EventLoop\StreamSelectLoop();
        $status = null;
        $this->startStepAsync([\PHP_BINARY, '-r', 'usleep(100000); exit(1);'], 5.0, $loop)
            ->then(fn (int $s): \React\Promise\PromiseInterface => $this->startStepAsync(
                [\PHP_BINARY, '-r', 'usleep(100000); exit(' . ($s + 3) . ');'],
                5.0,
                $loop,
            ))
            ->then(static function (int $s) use (&$status): void {
                $status = $s;
            });
        self::assertNull($status);

        WindowsTaskKill::finishPendingSteps();

        self::assertSame(4, $status, 'the child started mid-sweep is settled by the same sweep');
    }

    public function testLocateOnPathDelegatesEntirelyToTheWindowsLadder(): void
    {
        // The fix at the resolver root: on an injected Windows family, PATH
        // `;`-splitting and PATHEXT come from WindowsShell::locate — a
        // `.exe` is found where the POSIX colon-split/is_executable ladder
        // could only answer ''.
        $dir = (string) sys_get_temp_dir() . '/w6a-pcp-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($dir, 0o700, true);
        file_put_contents($dir . '/git.exe', 'fixture');
        WindowsShell::setOsFamilyForTesting('Windows');
        WindowsShell::setEnvSeamForTesting(
            static fn (string $name): ?string => $name === 'PATH' ? $dir : ($name === 'PATHEXT' ? '.exe' : null)
        );

        try {
            self::assertSame($dir . \DIRECTORY_SEPARATOR . 'git.exe', ProcessContainment::locateOnPath('git'));
            self::assertSame('', ProcessContainment::locateOnPath('nothere'));
        } finally {
            @unlink($dir . '/git.exe');
            @rmdir($dir);
        }
    }

    /**
     * Install the fake-Windows posture: family 'Windows' plus a taskkill
     * runner that records argv and answers per the given predicate.
     */
    private function armWindowsKill(\Closure $runner): void
    {
        WindowsShell::setOsFamilyForTesting('Windows');
        WindowsTaskKill::setRunnerForTesting($runner);
    }

    /**
     * @param non-empty-list<string> $argv
     * @return \React\Promise\PromiseInterface<int>
     */
    private function startStepAsync(array $argv, float $bound, \React\EventLoop\LoopInterface $loop): \React\Promise\PromiseInterface
    {
        $method = new \ReflectionMethod(WindowsTaskKill::class, 'startStepAsync');

        return $method->invoke(null, $argv, $bound, $loop);
    }

    /**
     * Run $loop until $promise settles (5 s safety stop) and answer its value.
     *
     * @param \React\Promise\PromiseInterface<int> $promise
     */
    private function settleOn(\React\EventLoop\LoopInterface $loop, \React\Promise\PromiseInterface $promise): ?int
    {
        $value = null;
        $guard = $loop->addTimer(5.0, static fn () => $loop->stop());
        $promise->then(static function (int $v) use (&$value, $loop, $guard): void {
            $value = $v;
            $loop->cancelTimer($guard);
            $loop->stop();
        });
        $loop->run();

        return $value;
    }

    /**
     * Drive the PRIVATE default runner directly with $argv standing in for
     * taskkill, through the same spawnSpec → drain → reap path production
     * takes when no seam is installed.
     *
     * @param non-empty-list<string> $argv
     */
    private function driveTreeKillRunner(array $argv): bool
    {
        $method = new \ReflectionMethod(WindowsTaskKill::class, 'runTreeKill');

        return (bool) $method->invoke(null, $argv);
    }
}
