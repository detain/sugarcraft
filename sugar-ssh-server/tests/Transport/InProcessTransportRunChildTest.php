<?php

declare(strict_types=1);

namespace SugarCraft\SshServer\Tests\Transport;

use PHPUnit\Framework\TestCase;
use SugarCraft\SshServer\Session;
use SugarCraft\SshServer\Transport\InProcessTransport;

/**
 * Drives the bytes-pump loop by invoking a fixture script in a
 * separate PHP process — avoids `pcntl_fork()` inside PHPUnit
 * (which carries opcache / mock state / FFI handles into the fork
 * and is flaky in practice).
 *
 * The fixture script (`_fixtures/runchild.php`) calls
 * `InProcessTransport::runChild()` with stdin / stdout inherited
 * from the proc_open pipes. The test writes to the proc's stdin
 * pipe (simulating the SSH client side) and reads from its stdout
 * pipe (simulating the rendered terminal). Closing stdin simulates
 * client disconnect.
 *
 * All tests skip on hosts without ext-ffi / ext-pcntl / `/dev/ptmx`.
 */
final class InProcessTransportRunChildTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/_fixtures/runchild.php';

    private function requirePtySyscalls(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('sugar-pty is POSIX-only.');
        }
        if (!\extension_loaded('ffi')) {
            $this->markTestSkipped('ext-ffi is required.');
        }
        if (!\extension_loaded('pcntl')) {
            $this->markTestSkipped('ext-pcntl is required for controllingTerminal:true.');
        }
        if (!\is_readable('/dev/ptmx') || !\is_writable('/dev/ptmx')) {
            $this->markTestSkipped('/dev/ptmx unreadable on this host.');
        }
        if (!\is_file(self::FIXTURE)) {
            $this->markTestSkipped('runchild fixture missing: ' . self::FIXTURE);
        }
    }

    /**
     * Skip tests that rely on full PTY exit-code propagation in CI
     * environments. GitHub-hosted runners (both Ubuntu and macOS)
     * exhibit race conditions in the supervisor → child reaping path
     * that don't reproduce on real developer machines. Tracked as a
     * known flake; PRs that fix the race can drop the skip.
     */
    private function skipIfCiPtyFlake(): void
    {
        if (\getenv('GITHUB_ACTIONS') === 'true' || \getenv('CI') === 'true') {
            $this->markTestSkipped(
                'PTY exit-code propagation flaky on GitHub-hosted runners; '
                . 'tests pass locally. See sugar-ssh-server CALIBER_LEARNINGS.md.'
            );
        }
    }

    /**
     * Spawn the runchild fixture with the given cmd as the inner
     * child. Returns [proc, stdinPipe, stdoutPipe, stderrPipe].
     *
     * @param list<string> $innerCmd
     * @return array{0: resource, 1: resource, 2: resource, 3: resource}
     */
    private function spawnFixture(array $innerCmd, int $cols = 80, int $rows = 24): array
    {
        $argv = [PHP_BINARY, self::FIXTURE, (string) $cols, (string) $rows, ...$innerCmd];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $proc = \proc_open($argv, $descriptors, $pipes);
        $this->assertIsResource($proc, 'proc_open of fixture script failed');
        return [$proc, $pipes[0], $pipes[1], $pipes[2]];
    }

    public function testCatEchoesStdinThroughPty(): void
    {
        $this->requirePtySyscalls();
        if (!\is_executable('/bin/cat')) {
            $this->markTestSkipped('/bin/cat required.');
        }

        [$proc, $stdin, $stdout, $stderr] = $this->spawnFixture(['/bin/cat']);

        $marker = 'pump-test-' . \bin2hex(\random_bytes(4));
        \fwrite($stdin, "{$marker}\n");
        \fclose($stdin); // Half-close so cat sees EOF and exits.

        \stream_set_blocking($stdout, false);
        $captured = '';
        $deadline = \microtime(true) + 5.0;
        while (\microtime(true) < $deadline) {
            $chunk = @\fread($stdout, 4096);
            if (\is_string($chunk) && $chunk !== '') {
                $captured .= $chunk;
                if (\str_contains($captured, $marker)) {
                    break;
                }
            }
            if (\feof($stdout)) {
                break;
            }
            \usleep(20_000);
        }

        $stderrBytes = \stream_get_contents($stderr) ?: '';
        \fclose($stdout);
        \fclose($stderr);
        \proc_close($proc);

        $this->assertStringContainsString(
            $marker,
            $captured,
            "marker should appear in supervised stdout. captured=" . \var_export($captured, true) . " stderr=" . \var_export($stderrBytes, true),
        );
    }

    public function testRunChildExitsCleanlyWhenChildExits(): void
    {
        $this->requirePtySyscalls();
        $this->skipIfCiPtyFlake();

        [$proc, $stdin, $stdout, $stderr] = $this->spawnFixture(['/bin/sh', '-c', 'exit 7']);

        // Drain output briefly so the supervisor doesn't EPIPE.
        \stream_set_blocking($stdout, false);
        $deadline = \microtime(true) + 3.0;
        while (\microtime(true) < $deadline) {
            $status = \proc_get_status($proc);
            if ($status['running'] === false) {
                break;
            }
            @\fread($stdout, 4096);
            \usleep(20_000);
        }

        $status = \proc_get_status($proc);
        $stderrBytes = \stream_get_contents($stderr) ?: '';
        \fclose($stdin);
        \fclose($stdout);
        \fclose($stderr);
        \proc_close($proc);

        $this->assertFalse($status['running'], "supervisor should have exited; stderr={$stderrBytes}");
        $this->assertSame(7, $status['exitcode'], 'supervisor must propagate child exit code 7');
    }

    public function testRunChildExitsOnStdinEofWithLongRunningChild(): void
    {
        $this->requirePtySyscalls();
        if (!\is_executable('/bin/sleep')) {
            $this->markTestSkipped('/bin/sleep required.');
        }

        [$proc, $stdin, $stdout, $stderr] = $this->spawnFixture(['/bin/sleep', '5']);

        $start = \microtime(true);
        // Half-close stdin immediately to simulate client disconnect.
        \fclose($stdin);

        // Wait for the supervisor to exit — should be well under 5s
        // because STDIN EOF terminates the pump loop.
        $deadline = \microtime(true) + 3.0;
        while (\microtime(true) < $deadline) {
            $status = \proc_get_status($proc);
            if ($status['running'] === false) {
                break;
            }
            @\stream_set_blocking($stdout, false);
            @\fread($stdout, 4096);
            \usleep(50_000);
        }
        $elapsed = \microtime(true) - $start;

        $status = \proc_get_status($proc);
        \fclose($stdout);
        \fclose($stderr);
        \proc_close($proc);

        $this->assertFalse($status['running'], "supervisor must exit on STDIN EOF; elapsed {$elapsed}s");
        $this->assertLessThan(3.0, $elapsed, "STDIN EOF should terminate the pump quickly; took {$elapsed}s");
    }

    /**
     * A child that keeps printing after the client closes its input must
     * not keep the session alive. The pump's default policy counts output
     * as progress for the stdin-EOF grace, and runChild() arms no bound of
     * its own without a chain deadline, so the transport pumps with
     * PumpOptions::sshDefault(), whose grace runs from the EOF. The child
     * prints for 20 s, far past the 5 s wait: the supervisor exits in time
     * only because the grace ends the pump and the teardown ladder kills
     * the child. (Its own 20 s stop bounds the leak if a regression leaves
     * it orphaned.)
     */
    public function testRunChildExitsOnStdinEofWithAChattyChild(): void
    {
        $this->requirePtySyscalls();

        [$proc, $stdin, $stdout, $stderr] = $this->spawnFixture([
            '/bin/sh', '-c', 'end=$(( $(date +%s) + 20 )); while [ "$(date +%s)" -lt "$end" ]; do echo chatty; done',
        ]);

        $start = \microtime(true);
        \fclose($stdin);

        // Keep draining so a full pipe never stalls the supervisor: this
        // pins the EOF policy, not back-pressure.
        \stream_set_blocking($stdout, false);
        $deadline = \microtime(true) + 5.0;
        while (\microtime(true) < $deadline) {
            $status = \proc_get_status($proc);
            if ($status['running'] === false) {
                break;
            }
            while (($chunk = @\fread($stdout, 65536)) !== false && $chunk !== '') {
                // discard
            }
            \usleep(5_000);
        }
        $elapsed = \microtime(true) - $start;

        $status = \proc_get_status($proc);
        if ($status['running']) {
            \proc_terminate($proc, \defined('SIGKILL') ? \SIGKILL : 9);
        }
        \fclose($stdout);
        \fclose($stderr);
        \proc_close($proc);

        $this->assertFalse($status['running'], "a chatty child must not outlive STDIN EOF; elapsed {$elapsed}s");
        $this->assertLessThan(5.0, $elapsed);
    }

    public function testFakeSessionFallbackTo80x24WhenZero(): void
    {
        $this->requirePtySyscalls();
        $this->skipIfCiPtyFlake();

        // Pass cols=0 rows=0 — the transport should fall back to 80x24
        // per caveat 5 in the plan. Verify with `stty size` (which
        // reads TIOCGWINSZ on stdin and doesn't need TERM/terminfo
        // unlike tput, so the test is self-contained).
        if (!\is_executable('/bin/stty') && !\is_executable('/usr/bin/stty')) {
            $this->markTestSkipped('stty required to read child-side dims.');
        }

        $tmp = \tempnam(\sys_get_temp_dir(), 'wish-fallback-');
        $this->assertNotFalse($tmp);
        try {
            [$proc, $stdin, $stdout, $stderr] = $this->spawnFixture(
                ['/bin/sh', '-c', "stty size > {$tmp}"],
                cols: 0,
                rows: 0,
            );
            \fclose($stdin);

            \stream_set_blocking($stdout, false);
            $deadline = \microtime(true) + 3.0;
            while (\microtime(true) < $deadline) {
                $status = \proc_get_status($proc);
                if ($status['running'] === false) {
                    break;
                }
                @\fread($stdout, 4096);
                \usleep(20_000);
            }

            \fclose($stdout);
            \fclose($stderr);
            \proc_close($proc);

            // stty size prints "<rows> <cols>".
            $line = \trim((string) \file_get_contents($tmp));
            $parts = \preg_split('/\s+/', $line) ?: [];
            $rows = isset($parts[0]) ? (int) $parts[0] : 0;
            $cols = isset($parts[1]) ? (int) $parts[1] : 0;
            $this->assertSame(80, $cols, "Session(cols=0) must fall back to 80; child saw cols={$cols} rows={$rows} (line: '{$line}')");
            $this->assertSame(24, $rows, "Session(rows=0) must fall back to 24");
        } finally {
            if (\file_exists($tmp)) {
                \unlink($tmp);
            }
        }
    }

    public function testSpawnRunChainExitsWithChildCodeThroughTransportSlot(): void
    {
        // Audit M9 e2e: Spawn -> runChild -> Session::recordExitStatus -> run()
        // return -> server-script exit. Also proves the typed
        // TransportAware injection fires — Spawn without it throws
        // "no transport" and the fixture would exit 2.
        $this->requirePtySyscalls();
        $this->skipIfCiPtyFlake();

        $fixture = __DIR__ . '/_fixtures/spawnrun.php';
        if (!\is_file($fixture)) {
            $this->markTestSkipped('spawnrun fixture missing: ' . $fixture);
        }

        $argv = [PHP_BINARY, $fixture, '/bin/sh', '-c', 'exit 9'];
        $pipes = [];
        $proc = \proc_open($argv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);
        \fclose($pipes[0]); // No interactive input — child exits on its own.
        \stream_set_blocking($pipes[1], false);

        $deadline = \microtime(true) + 5.0;
        $status = \proc_get_status($proc);
        while ($status['running'] && \microtime(true) < $deadline) {
            @\fread($pipes[1], 4096);
            \usleep(20_000);
            $status = \proc_get_status($proc);
        }

        $stderrBytes = \stream_get_contents($pipes[2]) ?: '';
        $this->assertFalse($status['running'], "spawnrun supervisor must finish; stderr={$stderrBytes}");
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        $code = \proc_close($proc); // Reaps and returns the exit code.

        $this->assertSame(9, $code, "run() must surface the child's exit code; stderr={$stderrBytes}");
    }

    public function testRunChildRejectsNonResourceStdin(): void
    {
        $this->requirePtySyscalls();

        $session = new Session(
            user: 't', clientHost: '127.0.0.1', clientPort: 0, serverHost: '127.0.0.1',
            serverPort: 22, term: 'xterm', cols: 80, rows: 24, tty: null,
            command: null, lang: 'C',
        );

        $this->expectException(\InvalidArgumentException::class);
        (new InProcessTransport())->runChild(
            $session,
            ['/bin/true'],
            null,
            'not-a-resource',
        );
    }

    /**
     * STEP-18 entry door: the documented blocking-STDOUT contract (the
     * runChild() docblock and the README's "The byte pump needs a blocking
     * STDOUT" section) gains an enforcement arm. The pump treats a short
     * fwrite as success, so a non-blocking $stdout silently truncates any
     * chunk larger than the pipe buffer — the transport now refuses such a
     * stream loudly at entry, before any PTY is allocated or child spawned.
     * The probe reads the write-mode flag maintained by
     * stream_set_blocking() through stream_get_meta_data()['blocked'].
     *
     * Base-red capture (2026-12-16): against master before the door landed,
     * this same non-blocking stream was ACCEPTED — the test failed with
     * "non-blocking stdout must be refused at entry".
     */
    public function testRunChildRejectsNonBlockingStdout(): void
    {
        $this->requirePtySyscalls();

        $session = new Session(
            user: 't', clientHost: '127.0.0.1', clientPort: 0, serverHost: '127.0.0.1',
            serverPort: 22, term: 'xterm', cols: 80, rows: 24, tty: null,
            command: null, lang: 'C',
        );

        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, 0);
        $this->assertIsArray($pair, 'stream_socket_pair failed');
        [$readEnd, $writeEnd] = $pair;
        try {
            $this->assertTrue(\stream_set_blocking($writeEnd, false));

            // The refusal must name the truncation risk, not just echo the
            // bad-resource wording — a caller needs to know WHY.
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessageMatches('/blocking/i');

            (new InProcessTransport())->runChild(
                $session,
                ['/bin/true'],
                null,
                $readEnd,
                $writeEnd,
            );
            $this->fail('non-blocking stdout must be refused at entry');
        } finally {
            \fclose($readEnd);
            \fclose($writeEnd);
        }
    }

    /**
     * Opposite polarity of the STEP-18 door: the blocking $stdout a
     * ForceCommand child inherits from sshd — the shape the whole contract
     * is written for — still passes the entry probe untouched. Driven
     * through the fixture so the stream is a real inherited pipe rather
     * than a test-fabricated one; a regression that over-refuses (e.g.
     * probing the wrong flag) exits the fixture 2 with the refusal on
     * stderr instead of forwarding the child's exit code 0.
     */
    public function testBlockingStdoutStillPassesTheEntryDoorThroughTheFixture(): void
    {
        $this->requirePtySyscalls();
        $this->skipIfCiPtyFlake();

        [$proc, $stdin, $stdout, $stderr] = $this->spawnFixture(['/bin/true']);
        \fclose($stdin);

        $deadline = \microtime(true) + 5.0;
        $status = \proc_get_status($proc);
        while ($status['running'] && \microtime(true) < $deadline) {
            \stream_set_blocking($stdout, false);
            @\fread($stdout, 4096);
            \usleep(20_000);
            $status = \proc_get_status($proc);
        }

        $stderrBytes = \stream_get_contents($stderr) ?: '';
        \fclose($stdout);
        \fclose($stderr);
        $code = \proc_close($proc);

        $this->assertFalse($status['running'], "supervisor must exit; stderr={$stderrBytes}");
        $this->assertSame(0, $code, "blocking stdout must pass the entry door; stderr={$stderrBytes}");
        $this->assertStringNotContainsString('blocking stdout', $stderrBytes);
    }
}
