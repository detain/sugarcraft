<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests\Support;

use PHPUnit\Framework\TestCase;
use SugarCraft\Image\Support\ChildReaper;

/**
 * si-S18 pins for the ONE reap ladder of sugar-image.
 *
 * The three spawn sites (ChafaRenderer, TmuxPassthrough, Detect) keep their
 * own fake-child harnesses — the wedge-version/wedge-stdout arms of
 * ChafaRendererChildTest and the hang arms of TmuxPassthroughTest and
 * DetectTmuxTest pin each call site's reap boundary through them. This file
 * pins the ladder itself, end-to-end against real children: the budgets are
 * caller parameters (byte-equal to the per-site constants they replaced), the
 * rungs are sugar-core BoundedShutdown's, and every arm ends in the reap.
 */
final class ChildReaperTest extends TestCase
{
    /** @var list<string> pidfiles to police in tearDown */
    private array $pidFiles = [];

    protected function tearDown(): void
    {
        // Hermetic last resort (ChafaRendererChildTest discipline): a leaked
        // mutant child must not outlive the test process. 9 is a literal —
        // this lib does not require ext-pcntl.
        foreach ($this->pidFiles as $file) {
            if (!is_file($file)) {
                continue;
            }
            $pid = (int) file_get_contents($file);
            if ($pid > 0 && function_exists('posix_kill')) {
                @posix_kill($pid, 9);
            }
        }
        $this->pidFiles = [];
        parent::tearDown();
    }

    public function testReapBoundedReturnsTheExitCodeOfANaturallyExitingChild(): void
    {
        $proc = $this->spawn('exit 7');

        $this->assertSame(7, ChildReaper::reapBounded($proc, 2.0, 0.5));
        $this->assertFalse(is_resource($proc), 'the reap must close the handle — every path ends in proc_close');
    }

    public function testReapBoundedDoesNotSignalAChildStillInsideItsNaturalExitBudget(): void
    {
        // Answers exit 3 about 0.12 s in — comfortably inside the 1.5 s
        // natural-exit wait, far outside the 0.05 s one a mutant that skipped
        // the wait would spend before reaching for TERM.
        $proc = $this->spawn('sleep 0.12; exit 3');

        $this->assertSame(3, ChildReaper::reapBounded($proc, 1.5, 0.05));
    }

    public function testReapBoundedEscalatesATermIgnoringChildAndReapsIt(): void
    {
        $pidFile = $this->pidFile();
        // The wedge shape both tmux harnesses fake: TERM ignored, so only the
        // KILL rung ends it. Budgets are the test slice's (50 ms each); the
        // verdict is the event — the pid leaves the process table — not the
        // clock (si-S22 roster law).
        $proc = $this->spawn('echo $$ > ' . escapeshellarg($pidFile) . '; trap "" TERM; exec sleep 30');
        $pid  = $this->publishedPid($pidFile);

        $exit = ChildReaper::reapBounded($proc, 0.05, 0.05);

        $this->assertNotSame(0, $exit, 'a child that had to be killed never reports success');
        $this->assertPidGone($pid);
    }

    public function testReapBoundedOnAnAlreadyClosedHandleReportsNoStatusWithoutTouchingIt(): void
    {
        $proc = $this->spawn('exit 0');
        ChildReaper::reapBounded($proc, 2.0, 0.5); // consumes the handle
        $this->assertFalse(is_resource($proc));

        // The double-settle insurance shape (settleLeave after a normal reap):
        // a consumed handle must answer the sentinel, never throw.
        $this->assertSame(ChildReaper::NO_STATUS, ChildReaper::reapBounded($proc, 0.05, 0.05));
    }

    public function testEscalateBoundedLeavesAnAlreadyExitedChildUnsignalled(): void
    {
        $proc = $this->spawn('exit 0');
        $this->awaitExit($proc);

        $this->assertTrue(ChildReaper::escalateBounded($proc, 0.25), 'an exited child is gone by contract');
        // The gone-short-circuit is what lets the tmux callers keep their own
        // proc_close(): the exit code must still read as the child's normal
        // exit, not as a signal death.
        $this->assertSame(0, proc_close($proc));
    }

    public function testEscalateBoundedHonoursTermWithinTheGraceAndNeverReachesKill(): void
    {
        $pidFile = $this->pidFile();
        // Exits 5 from its TERM trap — if the KILL rung fired instead, the
        // exit code could not be 5. The grace is generous (1.0 s) because the
        // arm must not flake on a loaded host; the wait ENDS at the trap, not
        // at the budget.
        $proc = $this->spawn('echo $$ > ' . escapeshellarg($pidFile) . "; trap 'exit 5' TERM\nwhile :; do sleep 0.05; done");
        $pid  = $this->publishedPid($pidFile);

        $this->assertTrue(ChildReaper::escalateBounded($proc, 1.0));
        $this->assertSame(5, proc_close($proc), 'a TERM-obeying child must die of TERM, not of the KILL rung');
        $this->assertPidGone($pid);
    }

    public function testEscalateBoundedKillsATermIgnoringChildWithinItsBudgets(): void
    {
        $pidFile = $this->pidFile();
        $proc    = $this->spawn('echo $$ > ' . escapeshellarg($pidFile) . '; trap "" TERM; exec sleep 30');
        $pid     = $this->publishedPid($pidFile);

        // escalateBounded stops before the reap: the caller proc_close()s
        // (the double-close law for callers that read their exit status there).
        $this->assertTrue(ChildReaper::escalateBounded($proc, 0.25));
        $this->assertTrue(is_resource($proc), 'escalation alone must not close the handle');
        proc_close($proc);
        $this->assertPidGone($pid);
    }

    /** @return resource */
    private function spawn(string $body)
    {
        $spec = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', '/dev/null', 'w'],
        ];
        $pipes = [];
        $proc  = @proc_open(['/bin/sh', '-c', $body], $spec, $pipes);
        $this->assertIsResource($proc, 'the test child must spawn');

        return $proc;
    }

    private function pidFile(): string
    {
        $file = sys_get_temp_dir() . '/si-s18-child-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.pid';
        $this->pidFiles[] = $file;

        return $file;
    }

    /** @return resource */
    private function publishedPid(string $file)
    {
        $deadline = microtime(true) + 5.0;
        while (!is_file($file) && microtime(true) < $deadline) {
            usleep(5_000);
        }
        $this->assertFileExists($file, 'the test child must publish its pid');
        $pid = (int) file_get_contents($file);
        $this->assertGreaterThan(0, $pid);

        return $pid;
    }

    /** @param resource $proc */
    private function awaitExit($proc): void
    {
        $deadline = microtime(true) + 5.0;
        while (proc_get_status($proc)['running'] && microtime(true) < $deadline) {
            usleep(5_000);
        }
        $this->assertFalse(proc_get_status($proc)['running'], 'the test child must have exited');
    }

    /**
     * Gone means gone — not live, not zombie (the assertChildReaped shape of
     * ChafaRendererChildTest: proc_close reaps, so /proc/<pid> disappears).
     */
    private function assertPidGone(int $pid): void
    {
        $deadline = microtime(true) + 2.0;
        while (is_dir('/proc/' . $pid) && microtime(true) < $deadline) {
            usleep(10_000);
        }
        $this->assertDirectoryDoesNotExist('/proc/' . $pid, 'the ladder must leave no live or zombie child behind');
    }
}
