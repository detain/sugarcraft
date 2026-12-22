<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Cli;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Message;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Tests\Support\HostProc;
use SugarCraft\Code\Tests\Support\RemovesTempDirHoldingLockSidecarsTrait;

/**
 * rv-qa-1 / rv-devops-2 (fix 1) and rv-tui-1(c) / rv-tui-3 (fix 3).
 *
 * THE DEFECT THIS PINS CLOSED: `cat | candy-code` — no tty on either side and
 * no `-p` anywhere in argv — used to launch the full interactive Program:
 * measured as 21 KB of ANSI painted into a pipe and a process that never
 * exits (rc 124 under a bounded harness). The pre-flight now demands one tty
 * side before the TUI branch, and points at the two paths that ARE headless
 * by design.
 *
 * THE SIBLING GUARD HERE — RETIRED (X-CORE1, reviews-1103, OD-17): bin once
 * carried the rv-sec (fix 3) shutdown recovery — a hand-written kitty pop,
 * mouse off, bracketed paste off, unicode off, cursor show, alt-screen leave
 * list behind a flag armed at the `Program::run()` call. OD-17 ruled that
 * terminal release is sugar-core's job: the entrypoint now arms the library's
 * own backstop (`$program->armTerminalRelease()` before `run()`, with the
 * install-pid fork latch living in `Program`), and the byte list is pinned on
 * the library side by testTheReleaseByteListLivesInTheLibrary below. The
 * ORDER property survives unchanged in shape — arm before the call it
 * protects — and is exactly what an order-flipping mutation breaks, now
 * pinned against the arm. The behavioral half of the pair is the negative
 * one: headless launches stay byte-silent, which the piped child runs below
 * assert on every path that does exit (guard, `--version`).
 *
 * v2:MAJOR-3 (this wave) grew the third shape the entrypoint depends on:
 * launching with ONE side redirected — `echo hi | candy-code`, the case the
 * guard above deliberately lets through — used to hand the interactive
 * Program the pipe itself as its input, so the first EOF dropped the read
 * watcher and the keyboard died for the rest of the session while the
 * program kept painting. `Chat::programOptions()` now sets `openTty`, and the
 * arms below pin the flag, the re-anchored behavior under a real pty, and
 * the one path that must NOT absorb it: `-p`, which reads descriptor 0 on
 * purpose.
 */
final class BinInteractiveTtyGuardTest extends TestCase
{
    use RemovesTempDirHoldingLockSidecarsTrait;

    private const TIMEOUT_SECONDS = 20;

    private string $tempHome = '';

    protected function tearDown(): void
    {
        if ($this->tempHome !== '' && is_dir($this->tempHome)) {
            self::removeTempTree($this->tempHome);
        }

        parent::tearDown();
    }

    public function testAPipedLaunchWithNoPromptExitsTwoAndNamesTheHeadlessPaths(): void
    {
        [$stdout, $stderr, $exitCode] = $this->runBin([], [], keepStdinOpen: true);

        $this->assertSame(2, $exitCode, 'the no-tty TUI path must exit 2 (pre-flight discipline), got: ' . $stderr);
        $this->assertStringContainsString('needs a terminal', $stderr);
        $this->assertStringContainsString('-p', $stderr);
        $this->assertStringContainsString('serve', $stderr);
        $this->assertSame('', $stdout, 'a refused interactive launch may paint nothing on stdout');
        $this->assertStringNotContainsString("\x1b", $stderr . $stdout, 'the refusal is a usage line, not ANSI');
    }

    /**
     * A terminal on stdin alone, the output in a file, and no controlling
     * terminal to draw on: the program painted into the file and waited for a
     * key. (On Windows a scheduled task has this shape, its stdin is the
     * hidden console.)
     */
    public function testATerminalOnStdinAloneIsRefusedWhenNoTerminalCanBeOpened(): void
    {
        if (HostProc::windows() || !\is_executable('/usr/bin/setsid')) {
            $this->markTestSkipped('needs setsid(1) to start without a controlling terminal');
        }
        $bin = \dirname(__DIR__, 2) . '/bin/candy-code';
        // script(1) is the terminal; setsid takes it away as the controlling
        // one and leaves it on stdin.
        $this->minimalEnv([]);
        $err = $this->tempHome . '/err';
        $out = $this->tempHome . '/out';
        $report = $this->runUnderPty('/usr/bin/setsid -w timeout -s KILL 10 env CANDY_CODE_NO_OPCACHE=1 '
            . \escapeshellarg(\PHP_BINARY) . ' ' . \escapeshellarg($bin)
            . ' >' . \escapeshellarg($out) . ' 2>' . \escapeshellarg($err) . '; echo "exit=$?"');

        $this->assertStringContainsString('exit=2', $report);
        $this->assertStringContainsString('stdout is redirected and no terminal can be opened', (string) \file_get_contents($err));
        $this->assertSame('', \file_get_contents($out), 'nothing is painted into the file');
    }

    // =========================================================================
    // v2:MAJOR-3 — a piped STDIN must never become the keyboard
    // =========================================================================

    /**
     * THE OPTION, in-process: `bin/candy-code` hands {@see
     * \SugarCraft\Code\Chat::programOptions()} to the Program, and the flag
     * that keeps a piped launch's keyboard alive is `openTty`.
     *
     * WHY THIS ARM IS NOT ENOUGH ALONE: sugar-core has honored the flag since
     * the option existed, and honoring it silently stands down when no real
     * terminal is available (the headless child measures exactly that, which
     * is why the flag is safe everywhere). The behavior claim — keys survive
     * the pipe's first EOF — is the pty arm after this one; this one only
     * pins that the launch asks.
     */
    public function testTheLaunchOptionsAskForTheControllingTerminal(): void
    {
        $this->assertTrue(
            \SugarCraft\Code\Chat::programOptions()->openTty,
            'v2:MAJOR-3 regressed: `echo hi | candy-code` again hands the Program a pipe '
                . 'for input, and the first EOF drops the read watcher — no keyboard left',
        );
    }

    /**
     * THE BEHAVIOR, in a child: STDIN is a pipe, a terminal is real, and the
     * Program built over the launch options must read keys from the terminal,
     * never from the pipe that is about to EOF.
     *
     * `script -qec` gives the child a pty of its own (its `/dev/tty`), and the
     * inner `printf … | php …` puts a real pipe on descriptor 0 — the exact
     * `echo hi | candy-code` shape. The fixture constructs `new Program($model,
     * Chat::programOptions())` (never runs it) and reports what its input
     * handle turned out to be. Pre-fix the answer was `KEYBOARD-TTY=no`,
     * `TTY-DESCRIPTOR-IS-STDIN=yes`: the doomed pipe.
     */
    public function testAPipedStdinUnderARealTerminalKeepsItsKeyboardOnTheTty(): void
    {
        if (HostProc::windows()) {
            // Not the loud-failure case runUnderPty() guards against: the
            // premise is a POSIX controlling terminal (/dev/tty) behind a piped
            // stdin, and a Windows console has no /dev/tty and no script(1).
            $this->markTestSkipped('needs a POSIX controlling terminal and util-linux script(1)');
        }
        $probe = \dirname(__DIR__, 2) . '/tests/fixtures/interactive-keyboard-probe.php';
        $inner = 'printf hi | ' . \escapeshellarg(\PHP_BINARY) . ' ' . \escapeshellarg($probe);
        $report = $this->runUnderPty($inner);

        $this->assertStringContainsString(
            'STDIN-TTY=no',
            $report,
            'the harness lost the plot: the child was supposed to start with a piped stdin, got: ' . $report,
        );
        $this->assertStringContainsString(
            'KEYBOARD-TTY=yes',
            $report,
            'v2:MAJOR-3 regressed: with a piped stdin the Program read keys from the pipe, '
                . 'and its first EOF killed the keyboard for the session. Child said: ' . $report,
        );
        $this->assertStringContainsString('TTY-DESCRIPTOR-IS-STDIN=no', $report);
        $this->assertStringContainsString('PAINTER-TTY=yes', $report);
    }

    /**
     * The whole way out of a session that fails: the reason, the log and the
     * command that brings the conversation back are on the terminal after the
     * screen was left, and the exit code is PHP's own for an uncaught error.
     */
    public function testAFatalErrorLeavesTheWayBackToTheSession(): void
    {
        if (HostProc::windows()) {
            $this->markTestSkipped('needs a POSIX controlling terminal and util-linux script(1)');
        }
        $root = \dirname(__DIR__, 2);
        $this->minimalEnv([]);
        \mkdir($this->tempHome . '/.candy-code', 0700, true);
        \mkdir($this->tempHome . '/project');
        $store = new EnhancedSessionStore($this->tempHome . '/.candy-code/session.db');
        $store->createSession('sess-fatal-0001', 'custom', 'm', cwd: $this->tempHome . '/project');
        $store->saveTranscript('sess-fatal-0001', [Message::user('hello')]);
        $boom = $this->tempHome . '/boom.php';
        \file_put_contents($boom, '<?php require ' . \var_export($root . '/vendor/autoload.php', true) . ';'
            . '\React\EventLoop\Loop::futureTick(static function (): void { throw new \RuntimeException("boom on the loop"); });');

        $output = $this->runUnderPty('env CANDY_CODE_NO_OPCACHE=1 ' . \implode(' ', \array_map(\escapeshellarg(...), [
            \PHP_BINARY, '-d', 'auto_prepend_file=' . $boom, $root . '/bin/candy-code',
            '--root', $this->tempHome . '/project', '--resume', 'sess-fatal-0001',
        ])) . '; echo "exit=$?"');

        $this->assertStringContainsString('stopped after an error: boom on the loop', $output);
        $this->assertStringContainsString('Details are in ', $output);
        $this->assertMatchesRegularExpression('/Resume with: candy-code --root \S+ --resume sess-fatal-0001\r*\n/', $output);
        $this->assertStringContainsString('exit=255', $output);
        $this->assertGreaterThan(\strrpos($output, "\e[?1049l"), \strpos($output, 'Resume with:'), 'said on the main screen');
    }

    /**
     * THE NON-REGRESSION: `-p` one-shot runs still consume piped stdin as
     * prompt context. `openTty` re-anchors only the interactive Program's own
     * handles — the one-shot path reads descriptor 0 directly through
     * `NonInteractive::readStdinIfPiped()` and must keep doing so.
     */
    public function testPipedStdinStillReachesTheOneShotPrintMode(): void
    {
        $marker = 'piped-context-' . \uniqid('', true);
        [$stdout, $stderr, $exitCode] = $this->runBin(
            ['-p', 'answer it'],
            ['CANDY_CODE_BACKEND_CMD' => 'cat'],
            stdinBytes: $marker,
        );

        $this->assertSame(0, $exitCode, 'a piped -p run stays legal headless work; rc/err: ' . $exitCode . ' ' . $stderr);
        $this->assertStringContainsString(
            $marker,
            $stdout,
            'v2:MAJOR-3 overreached: piped stdin no longer reaches the -p prompt context '
                . '(it must ride the history JSON to the shell-out backend)',
        );
    }

    /**
     * A prompt operand takes the `-p` path BEFORE the guard — the guard's
     * whole point is that it stands only on the interactive branch.
     */
    public function testThePrintModePathIsUntouchedByTheGuard(): void
    {
        [$stdout, $stderr, $exitCode] = $this->runBin(['-p', 'hi'], ['CANDY_CODE_BACKEND_CMD' => 'printf ok']);

        $this->assertSame(0, $exitCode, 'a piped -p run stays legal headless work; rc/err: ' . $exitCode . ' ' . $stderr);
        $this->assertStringContainsString('ok', $stdout);
        $this->assertStringNotContainsString('needs a terminal', $stderr);
    }

    /**
     * `--version` on a pipe stays byte-silent apart from its one line — the
     * guard and the terminal-release arm must not have leaked into the
     * pre-TUI exits (rv-tui-3's headless-silence demand, re-pinned from the
     * owned side next to the guard that owns the same branch).
     */
    public function testVersionOnAPipeEmitsNoEscapeBytes(): void
    {
        [$stdout, $stderr, $exitCode] = $this->runBin(['--version'], []);

        $this->assertSame(0, $exitCode);
        $this->assertStringNotContainsString("\x1b", $stdout . $stderr);
    }

    // =========================================================================
    // X-CORE1 (OD-17) — source-shape pins on the terminal release arm
    // =========================================================================

    public function testTheReleaseByteListLivesInTheLibrary(): void
    {
        $programPath = dirname(__DIR__, 3) . '/sugar-core/src/Program.php';
        $core = file_get_contents($programPath);
        $this->assertIsString($core, "the authoritative release lives at {$programPath}");

        // X-CORE1 moved the recovery list out of the two candy-code
        // entrypoints and into sugar-core's teardownTerminal()/
        // releaseTerminalForShutdown() — its single authoritative home. This
        // pin guards the library side: every state the run can leave on must
        // be switched off there. The retired bin copy had silently dropped
        // focusReportingOff even though the app arms reportFocus (the drift
        // that motivated OD-17), so that leg is now asserted by name.
        foreach ([
            'Ansi::popKittyKeyboard()',
            'Ansi::mouseCellMotionOff()',
            'Ansi::mouseAllMotionOff()',
            'Ansi::bracketedPasteOff()',
            'Ansi::unicodeOff()',
            'Ansi::cursorShow()',
            'Ansi::altScreenLeave()',
            'Ansi::focusReportingOff()',
        ] as $sequence) {
            $this->assertStringContainsString(
                $sequence,
                $core,
                "the terminal release in the library must carry {$sequence}",
            );
        }
    }

    public function testTheAttachEntrypointArmsTheSameCoreRelease(): void
    {
        $attach = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Cli/Attach.php');

        // The attach path had its own byte-for-byte twin of the retired bin
        // guard (tui-n1). It now rides the same library seam, armed before
        // the run it protects, and must not have grown a flag back.
        $construct = strpos($attach, '$program = new Program(');
        $arm = strpos($attach, '$program->armTerminalRelease();');
        $call = strpos($attach, '$program->run();');

        $this->assertIsInt($construct);
        $this->assertIsInt($arm);
        $this->assertIsInt($call);
        $this->assertGreaterThan($construct, $arm, 'the core release must be armed on the constructed Program');
        $this->assertGreaterThan($arm, $call, 'the arm must precede run() — a hook armed after the call protects nothing');
        $this->assertStringNotContainsString('$terminalWasRun', $attach, 'the retired flag must not live in the attach path');
    }

    // =========================================================================
    // Harness (modeled on the Integration dispatch suite's, kept local)
    // =========================================================================

    /**
     * Launch bin with stdin AND stdout as pipes — no tty anywhere — and a
     * bounded drain. Reap-first via proc_close per the house rule that a
     * single-shot proc_get_status after pipe EOF is racy.
     *
     * @param list<string> $args
     * @param array<string, string> $env
     * @param string $stdinBytes bytes written to the child's stdin before it
     *   is closed (the `echo … | candy-code -p` shape)
     * @return array{0: string, 1: string, 2: int}
     */
    private function runBin(array $args, array $env, bool $keepStdinOpen = false, string $stdinBytes = ''): array
    {
        $root = \dirname(__DIR__, 2);
        $command = HostProc::phpCommand([$root . '/bin/candy-code', ...$args]);

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = \proc_open($command, $descriptors, $pipes, $root, $this->minimalEnv($env));
        $this->assertIsResource($process, 'failed to spawn bin/candy-code');

        // Default: close stdin right away. The child's exit then gives the
        // stdout/stderr pipes their EOF and the drain below terminates; an
        // OPEN, EMPTY stdin is a hang on the `-p` path even at master (the
        // shell-out backend waits for its input to settle), so a test that
        // leaves it open can only pass once the guard has already exited the
        // child. `keepStdinOpen` is exactly that probe: rv-qa-1's shape is
        // `cat | candy-code`, stdin a live pipe that never EOFs, and the
        // guard must fire BEFORE the process would ever touch it.
        if ($stdinBytes !== '') {
            \fwrite($pipes[0], $stdinBytes);
        }
        if (!$keepStdinOpen) {
            \fclose($pipes[0]);
            unset($pipes[0]);
        }
        $stdout = '';
        $stderr = '';
        $deadline = \microtime(true) + self::TIMEOUT_SECONDS;
        $exitCode = null;

        while (true) {
            $stdout .= (string) \stream_get_contents($pipes[1]);
            $stderr .= (string) \stream_get_contents($pipes[2]);

            if (\microtime(true) > $deadline) {
                if (isset($pipes[0]) && \get_resource_type($pipes[0]) !== 'Unknown') {
                    @\fclose($pipes[0]);
                }
                foreach ([1, 2] as $fd) {
                    if (\get_resource_type($pipes[$fd]) !== 'Unknown') {
                        @\fclose($pipes[$fd]);
                    }
                }
                $this->fail('bin/candy-code did not exit within ' . self::TIMEOUT_SECONDS . 's — the no-tty guard regressed: ' . $stdout);
            }

            $status = \proc_get_status($process);
            if ($status['running'] === false) {
                // Reaped by proc_get_status? No — it never reaps; drain once
                // more, then proc_close below does the reaping.
                break;
            }

            \usleep(20000);
        }

        $stdout .= (string) \stream_get_contents($pipes[1]);
        $stderr .= (string) \stream_get_contents($pipes[2]);
        foreach ($pipes as $fd) {
            if (\get_resource_type($fd) !== 'Unknown') {
                @\fclose($fd);
            }
        }

        $exitCode = \proc_close($process);

        return [$stdout, $stderr, $exitCode];
    }

    /**
     * Run a command under its own pty via `script -qec`, so the child has a
     * controlling terminal (`/dev/tty`) no matter what the runner's process
     * owns, and return everything it wrote with the pty's CR stripping done.
     *
     * The command itself still runs headless-safe: util-linux's `script` is a
     * plain executable on the Linux legs that run this suite, and its absence
     * fails LOUD here rather than skipping — a silent skip would let the
     * v2:MAJOR-3 pty pin rot unnoticed on any runner that grows or loses it.
     */
    private function runUnderPty(string $innerCommand): string
    {
        $command = 'exec script -qec ' . \escapeshellarg($innerCommand) . ' /dev/null';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = \proc_open($command, $descriptors, $pipes, \dirname(__DIR__, 2), $this->minimalEnv([]));
        $this->assertIsResource($process, 'failed to spawn script(1) — is util-linux installed?');
        \fclose($pipes[0]);
        unset($pipes[0]);

        $output = '';
        $deadline = \microtime(true) + self::TIMEOUT_SECONDS;

        while (true) {
            $output .= (string) \stream_get_contents($pipes[1]);
            $output .= (string) \stream_get_contents($pipes[2]);

            if (\microtime(true) > $deadline) {
                foreach ([1, 2] as $fd) {
                    if (\get_resource_type($pipes[$fd]) !== 'Unknown') {
                        @\fclose($pipes[$fd]);
                    }
                }
                $this->fail('the pty child did not exit within ' . self::TIMEOUT_SECONDS . 's: ' . $output);
            }

            if (\proc_get_status($process)['running'] === false) {
                break;
            }

            \usleep(20000);
        }

        $output .= (string) \stream_get_contents($pipes[1]);
        $output .= (string) \stream_get_contents($pipes[2]);
        foreach ([1, 2] as $fd) {
            if (\get_resource_type($pipes[$fd]) !== 'Unknown') {
                @\fclose($pipes[$fd]);
            }
        }
        \proc_close($process);

        return \str_replace("\r\n", "\n", $output);
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function minimalEnv(array $overrides): array
    {
        if ($this->tempHome === '') {
            $this->tempHome = \sys_get_temp_dir() . '/bin_tty_guard_home_' . \uniqid('', true);
            \mkdir($this->tempHome, 0700, true);
        }

        return \array_merge(
            HostProc::baseEnv(),
            [
                'PATH' => (string) (\getenv('PATH') ?: '/usr/bin:/bin'),
                'HOME' => $this->tempHome,
                'TMPDIR' => (string) (\getenv('TMPDIR') ?: \sys_get_temp_dir()),
            ],
            $overrides,
        );
    }
}
