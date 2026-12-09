<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Windows;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use SugarCraft\Code\Support\ProcessContainment;
use SugarCraft\Code\Support\WindowsPipes;
use SugarCraft\Code\Support\WindowsShell;
use SugarCraft\Code\Support\WindowsTaskKill;
use SugarCraft\Code\Tests\Support\CensusesWindowsImagesTrait;
use SugarCraft\Code\Tests\Support\SuiteSkipRoster;
use SugarCraft\Code\Tools\BuiltIn\Bash;

/**
 * The C-TUI-6.d Windows smoke: the Bash tool driven END-TO-END on a real
 * Windows runner, over the exact §6.3 law the 6.a layer encodes — Git-for-
 * Windows bash.exe located by the PATH ladder, the script handed over as ONE
 * argv element, and the `taskkill /T /F` tree collecting everything the
 * command backgrounded.
 *
 * On any host that is not Windows both rows skip under
 * {@see SuiteSkipRoster::windowsSmokeRuns()}, rostered as the two
 * WINDOWS_BASH_* keys — dormant skips, never silent absences. The assertions
 * themselves are UNCONFIRMED-BY-RUN on the Linux development box: this file
 * is the first real measurement, which is exactly what the windows-smoke CI
 * job exists to take. The quoting and locate semantics are NOT re-pinned
 * here — tests/Support/PosixShellQuoteTest.php and WindowsShellTest.php run
 * those live on every host via the 6.a seams; this class is the seam-free
 * end-to-end proof only.
 *
 * @see WindowsShell
 * @see Bash
 */
final class WindowsBashSmokeTest extends TestCase
{
    use CensusesWindowsImagesTrait;

    /**
     * The images the legs here start and must not leave behind: the sleeps
     * the two tree-kill legs background, the chatty leg's `yes`, and the
     * bash.exe every leg but the pipe-read one runs its command under.
     */
    private const SWEPT_IMAGES = ['sleep.exe', 'yes.exe', 'bash.exe'];

    /**
     * The no-cmd.exe law, measured on the real thing: a string carrying the
     * two shapes cmd.exe WOULD rewrite (`%PATH%` expansion, a bare `!`) comes
     * back VERBATIM because the interpreter is bash, and the exit is clean.
     * A cmd.exe fallback would print the whole PATH here instead.
     */
    public function testBashAnswersAGitForWindowsLineVerbatim(): void
    {
        if (!SuiteSkipRoster::windowsSmokeRuns()) {
            self::markTestSkipped(
                'the Windows smoke legs drive a real Git-for-Windows bash.exe, which only exists '
                    . 'on the windows-smoke CI runner',
            );
        }

        if (WindowsShell::bash() === '') {
            self::fail(
                'the runner has no bash.exe on PATH or under %ProgramFiles%\Git\bin — the smoke '
                    . 'job must install Git for Windows (the Bash tool would refuse the same way)',
            );
        }

        $result = (new Bash())->execute([
            'command' => 'echo "%PATH%" !x',
            'description' => 'Windows verbatim quoting smoke',
            'timeout' => 30,
        ]);

        self::assertFalse($result->isError(), $result->content());
        self::assertStringContainsString('%PATH%', $result->content(), 'cmd syntax stays literal');
        self::assertStringContainsString('!x', $result->content(), 'the history-shape byte survives');
        self::assertStringNotContainsString(
            'C:\\Windows',
            $result->content(),
            'a cmd.exe expansion of %PATH% would have dumped the system root',
        );
    }

    /**
     * The tree law, measured on the real thing: a command that backgrounds a
     * grandchild and then waits must die WHOLE at its timeout — head-kill
     * alone would leave `wait` blocked until the 40 s sleep ends, and a
     * group-blind kill would leave sleep.exe visible in tasklist. Both
     * failure shapes are asserted away: the call returns inside its own
     * bound, and no sleep.exe survives it.
     */
    public function testTheTimeoutKillsTheWholeProcessTree(): void
    {
        if (!SuiteSkipRoster::windowsSmokeRuns()) {
            self::markTestSkipped(
                'the Windows smoke legs need the real taskkill tree ladder, which only exists '
                    . 'on the windows-smoke CI runner',
            );
        }

        $started = microtime(true);
        $result = (new Bash())->execute([
            'command' => 'sleep 40 & sleep 40 & wait',
            'description' => 'Windows tree-kill smoke',
            'timeout' => 2,
        ]);
        $elapsed = microtime(true) - $started;

        // The message carries the FULL result because the runner-side shape is the
        // only place this leg ever really runs (LANE-CC 2026-11-11): the first CI
        // red said only 'false is true', hiding whether bash died early, answered
        // exit 0 without the timeout marker, or streamed something else entirely.
        // Every assertion below stands exactly as written; this changes what the
        // log prints, never what the test demands.
        self::assertTrue(
            $result->isError(),
            'a timed-out run answers as an error -- got: [' . $result->content() . ']',
        );
        self::assertStringContainsString('[timed out after 2 s', $result->content());
        self::assertStringContainsString('process group were killed', $result->content());
        // 35 s, not tighter: a passing kill can spend the 2 s timeout, bash
        // startup and `ps -W` inside the MSYS step's first CHILD_BOUND_SECONDS
        // allowance (up to 5 s), a cold powershell CIM query near its 15 s
        // bound and the step's KILL_SETTLE_SECONDS wait (10 s) before it
        // returns, about 32 s at worst, so the margin is about 3 s. A
        // head-only kill leaves wait() blocked until the sleeps end at about
        // 40 s, so the ceiling still tells the two apart.
        self::assertLessThan(
            35.0,
            $elapsed,
            'the call returned well before the 40 s grandchildren could finish on their own — '
                . 'if only the head died, wait() would have blocked this leg for ~40 s',
        );

        // The survivors check: tasklist is the Windows-native census of the
        // sleep.exe pids that appeared since setUp(). That is scoped in time,
        // not to this leg's tree (Bash::execute() exposes no pid of it): a
        // sleep.exe something else started during the leg would be counted
        // too, which the serial windows-smoke job on its own VM rules out.
        // A sleep.exe alive before the leg is never counted. The census's
        // CENSUS_SETTLE_SECONDS wait does not give this leg's kill more time:
        // the MSYS step already waited up to WindowsTaskKill::KILL_SETTLE_SECONDS
        // for its sleeps to leave tasklist, and one still listed at that bound
        // failed the 'process group were killed' assertion above. The census
        // wait covers only a kill whose verdict did not come from that wait
        // (a step that found no MSYS process, then the plain walk), and it
        // is far short of the 40 s a missed grandchild would run.
        self::assertSame(
            [],
            $this->newImagePidsAfterSettling('sleep.exe', self::CENSUS_SETTLE_SECONDS),
            'the timeout tree-kill left a grandchild alive — neither the MSYS group kill nor taskkill /T /F collected it; '
                . 'census: [' . $this->census('sleep.exe') . ']',
        );
    }

    /**
     * The loop-side twin of the tree law: {@see ProcessContainment::killTreeAsync()}
     * is what a Chat cancel uses, and on Windows it runs the MSYS step, the
     * plain walk and any reap as children polled on the loop instead of
     * through the synchronous tree() the Bash timeout leg drives. The same
     * backgrounded tree is started under the located bash, killed through the
     * async arm on a private loop, and the census must find no sleep.exe:
     * a Windows regression in the async path goes red here, not only the
     * synchronous one above.
     */
    public function testKillTreeAsyncKillsTheWholeProcessTreeOnTheLoop(): void
    {
        if (!SuiteSkipRoster::windowsSmokeRuns()) {
            self::markTestSkipped(
                'the Windows smoke legs need the real taskkill tree ladder, which only exists '
                    . 'on the windows-smoke CI runner',
            );
        }

        $bash = WindowsShell::bash();
        if ($bash === '') {
            self::fail('the runner has no bash.exe on PATH or under %ProgramFiles%\Git\bin');
        }

        // bash's stderr is read back without blocking (a Windows pipe cannot
        // be made non-blocking) and printed by the failure messages.
        $process = proc_open(
            [$bash, '-c', 'sleep 40 & sleep 40 & wait'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process, 'the located bash must start');
        fclose($pipes[0]);

        try {
            $loop = new StreamSelectLoop();
            $settled = false;
            $returnedAfter = null;
            // The guard outlasts the kill's own worst case (every killer child at
            // its bound), so only a kill that never settles trips it.
            $guard = $loop->addTimer(WindowsTaskKill::TREE_BOUND_SECONDS + 5.0, static fn () => $loop->stop());
            // The kill goes out from a loop callback, as a Chat cancel's does,
            // once bash has had the time to fork both sleeps.
            $loop->addTimer(1.5, static function () use ($loop, $process, $guard, &$settled, &$returnedAfter): void {
                $started = microtime(true);
                $promise = ProcessContainment::killTreeAsync((int) proc_get_status($process)['pid'], $loop);
                $returnedAfter = microtime(true) - $started;
                $promise->then(static function () use (&$settled, $loop, $guard): void {
                    $settled = true;
                    $loop->cancelTimer($guard);
                    $loop->stop();
                });
            });
            $loop->run();

            $output = '[' . WindowsPipes::readAvailable($pipes[2]) . ']';
            self::assertNotNull($returnedAfter, 'the kill was issued -- bash said: ' . $output);
            self::assertLessThan(1.0, $returnedAfter, 'killTreeAsync() returned without waiting on its children');
            self::assertTrue($settled, 'the async tree kill settled inside its declared window -- bash said: ' . $output);
        } finally {
            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
            }
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }

        self::assertSame(
            [],
            $this->newImagePidsAfterSettling('sleep.exe', self::CENSUS_SETTLE_SECONDS),
            'the async tree kill left a grandchild alive; census: [' . $this->census('sleep.exe') . ']',
        );
    }

    protected function setUp(): void
    {
        if (SuiteSkipRoster::windowsSmokeRuns()) {
            $this->recordImageBaseline(self::SWEPT_IMAGES);
        }
    }

    /**
     * Whatever a leg started under a swept image and left running is ended
     * here, after its own census asserted, so a red leg cannot leave its
     * processes to the next leg or to the runner.
     */
    protected function tearDown(): void
    {
        $this->endNewImagePids();
    }

    /**
     * A child that never stops writing must still hit its deadline. The
     * Windows capture arm reads whatever fstat reports waiting; checking the
     * deadline only on passes that read nothing meant `yes` (always bytes
     * waiting) could run forever. The deadline is now checked on every pass.
     */
    public function testAChildThatNeverStopsWritingStillTimesOut(): void
    {
        if (!SuiteSkipRoster::windowsSmokeRuns()) {
            self::markTestSkipped('the Windows capture arm only runs on a Windows PHP runtime');
        }

        $started = microtime(true);
        $result = (new Bash())->execute([
            'command' => 'yes',
            'description' => 'Windows chatty-child timeout smoke',
            'timeout' => 2,
        ]);
        $elapsed = microtime(true) - $started;

        self::assertTrue($result->isError(), 'a timed-out run answers as an error');
        self::assertLessThan(15.0, $elapsed, 'the deadline fired while output was still flowing');
    }

    /**
     * The capture engine's read primitive on a REAL Windows proc_open pipe.
     *
     * On this host stream_set_blocking() cannot unblock such a pipe and the
     * fread() after stream_select() blocked until the child exited, which is
     * why the timeout leg above used to return after the full 40 s with no
     * timeout marker. readAvailable() must answer at once on a pipe whose
     * child is alive and silent.
     */
    public function testCaptureReadsDoNotBlockOnASilentLivePipe(): void
    {
        if (!SuiteSkipRoster::windowsSmokeRuns()) {
            self::markTestSkipped('a blocking proc_open pipe is the Windows-only shape this guards');
        }

        $process = proc_open(
            [\PHP_BINARY, '-r', 'sleep(5);'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);

        try {
            $started = microtime(true);
            self::assertSame('', WindowsPipes::readAvailable($pipes[1]));
            self::assertLessThan(1.0, microtime(true) - $started, 'readAvailable() blocked on a silent pipe');
        } finally {
            proc_terminate($process);
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
        }
    }
}
