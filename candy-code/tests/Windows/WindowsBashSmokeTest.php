<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Windows;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use SugarCraft\Code\Support\ProcessContainment;
use SugarCraft\Code\Support\WindowsPipes;
use SugarCraft\Code\Support\WindowsShell;
use SugarCraft\Code\Support\WindowsTaskKill;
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
    /**
     * The images the legs here start and must not leave behind: the sleeps
     * the two tree-kill legs background, and the chatty leg's `yes`.
     */
    private const SWEPT_IMAGES = ['sleep.exe', 'yes.exe'];

    /**
     * Pids of each {@see SWEPT_IMAGES} image alive before the leg ran.
     *
     * @var array<string, list<int>>
     */
    private array $baseline = [];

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
        self::assertLessThan(
            20.0,
            $elapsed,
            'the call returned well before the 40 s grandchildren could finish on their own — '
                . 'if only the head died, wait() would have blocked this leg for ~40 s',
        );

        // The survivors check: tasklist is the Windows-native census, scoped
        // to the sleep.exe pids that appeared since setUp(). This leg's two
        // grandchildren are among them, so a survivor still fails here, and a
        // sleep.exe another leg (or the host) owns is not counted as ours.
        self::assertSame(
            [],
            $this->newImagePids('sleep.exe'),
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
            $this->newImagePids('sleep.exe'),
            'the async tree kill left a grandchild alive; census: [' . $this->census('sleep.exe') . ']',
        );
    }

    protected function setUp(): void
    {
        $this->baseline = [];
        if (!SuiteSkipRoster::windowsSmokeRuns()) {
            return;
        }
        foreach (self::SWEPT_IMAGES as $image) {
            $this->baseline[$image] = $this->imagePids($image);
        }
    }

    /**
     * Whatever a leg started under a swept image and left running is ended
     * here, after its own census asserted, so a red leg cannot leave its
     * processes to the next leg or to the runner. Only pids that appeared
     * during the leg are named.
     */
    protected function tearDown(): void
    {
        foreach (\array_keys($this->baseline) as $image) {
            $left = $this->newImagePids($image);
            if ($left === []) {
                continue;
            }
            $argv = ['taskkill', '/F'];
            foreach ($left as $pid) {
                $argv[] = '/PID';
                $argv[] = (string) $pid;
            }
            $pipes = [];
            $kill = proc_open($argv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (\is_resource($kill)) {
                fclose($pipes[0]);
                stream_get_contents($pipes[1]);
                stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($kill);
            }
        }
        $this->baseline = [];
    }

    /**
     * The pids of $image that are alive now and were not before the leg.
     *
     * @return list<int>
     */
    private function newImagePids(string $image): array
    {
        return \array_values(\array_diff($this->imagePids($image), $this->baseline[$image] ?? []));
    }

    /**
     * tasklist's pids for $image, read from its CSV rows.
     *
     * @return list<int>
     */
    private function imagePids(string $image): array
    {
        $pids = [];
        foreach (\preg_split('/\R/', $this->census($image)) ?: [] as $row) {
            $fields = \str_getcsv($row, ',', '"', '');
            if (\count($fields) >= 2 && \strcasecmp($fields[0], $image) === 0 && \ctype_digit($fields[1])) {
                $pids[] = (int) $fields[1];
            }
        }

        return $pids;
    }

    /**
     * tasklist's raw CSV census of $image.
     */
    private function census(string $image): string
    {
        $pipes = [];
        $probe = proc_open(
            ['tasklist', '/FI', 'IMAGENAME eq ' . $image, '/FO', 'CSV', '/NH'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($probe, 'tasklist must start on a Windows runner');
        fclose($pipes[0]);
        $census = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($probe);

        return $census;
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
