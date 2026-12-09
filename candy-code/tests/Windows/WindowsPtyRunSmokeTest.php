<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Windows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Support\ProcessContainment;
use SugarCraft\Code\Tests\Support\CensusesWindowsImagesTrait;
use SugarCraft\Code\Tests\Support\SuiteSkipRoster;
use SugarCraft\Code\Tools\BuiltIn\PtyRun;

/**
 * The C-TUI-6.d Windows smoke: PtyRun driven END-TO-END over a REAL ConPTY
 * allocation on a Windows runner — the whole point of the PtyBackend seam.
 * The command runs through the Git-for-Windows bash.exe leg of
 * {@see ProcessContainment::interactiveSpawnCommand()}, so `read` sees the
 * keystroke the step sends and the echoed answer proves the master-side
 * write and the master-side read are the same live pipe.
 *
 * Off Windows the row skips under {@see SuiteSkipRoster::windowsSmokeRuns()},
 * rostered as WINDOWS_PTYRUN_CONPTY — a dormant skip, never a silent
 * absence. The assertion is UNCONFIRMED-BY-RUN on the Linux development box
 * by construction (ConPTY is a Windows API); the windows-smoke CI job is its
 * first real execution. The POSIX parity of this exact drive shape is
 * already proven live on every host by tests/Tools/PtyRunToolTest.php.
 *
 * The leg carries a bash.exe census and a tearDown sweep, as
 * WindowsBashSmokeTest does. PtyRun does not reap its child on every path:
 * PtyRun::teardownSession() sends a still running child through
 * ProcessContainment::terminatePid() (on Windows the WindowsTaskKill::tree()
 * kill) and waits on it only when BoundedShutdown::escalate() reports it
 * gone, so a tree kill that fails leaves the ConPTY bash.exe running with
 * nothing waiting on it. The census reports that survivor, and the sweep
 * ends it before the next leg. WindowsBootSmokeTest's only child is
 * `candy-code --version`, waited out by proc_close().
 *
 * @see PtyRun
 * @see ProcessContainment
 */
final class WindowsPtyRunSmokeTest extends TestCase
{
    use CensusesWindowsImagesTrait;

    /**
     * How long the census lets the leg's bash.exe leave the listing after
     * the session saw it exit, before it counts as left behind.
     */
    private const SETTLE_SECONDS = 5.0;

    protected function setUp(): void
    {
        if (SuiteSkipRoster::windowsSmokeRuns()) {
            $this->recordImageBaseline(['bash.exe']);
        }
    }

    protected function tearDown(): void
    {
        $this->endNewImagePids();
    }

    public function testPtyRunDrivesAReadPromptOverConPty(): void
    {
        if (!SuiteSkipRoster::windowsSmokeRuns()) {
            self::markTestSkipped(
                'the ConPTY leg allocates a Windows pseudoconsole, which only the windows-smoke '
                    . 'CI runner can provide',
            );
        }

        $result = (new PtyRun())->execute([
            'command' => 'read x; echo "got:$x"',
            'description' => 'Windows ConPTY smoke',
            'timeout' => 30,
            'cols' => 90,
            'rows' => 28,
            'steps' => [
                ['send' => 'hello<Enter>', 'expect' => 'got:hello', 'timeout' => 12000],
            ],
        ]);

        self::assertFalse($result->isError(), $result->content());
        self::assertStringContainsString('got:hello', $result->content());
        self::assertStringContainsString('exited code=0', $result->content());
        self::assertSame(
            [],
            $this->newImagePidsAfterSettling('bash.exe', self::SETTLE_SECONDS),
            'the PtyRun session left its bash.exe running; census: [' . $this->census('bash.exe') . ']',
        );
    }
}
