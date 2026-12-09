<?php

declare(strict_types=1);

namespace SugarCraft\Vcr\Tests\Cli;

use PHPUnit\Framework\TestCase;
use SugarCraft\Vcr\Tests\Support\RequiresWorkingPty;

/**
 * `candy-vcr record -- seq 100000 | head -n 1`: once the reader of STDOUT is
 * gone, PosixPump::run() returns -1 on EPIPE with the child still alive and
 * nobody reading the master. RecordCommand used to call a bare
 * `$child->wait()` there, and the child, blocked in a tty write on the full
 * PTY, never exited, so the recorder hung. The record must end, bounded.
 *
 * The record runs in a child PHP process so a regression fails on this
 * test's deadline instead of hanging the suite.
 */
final class RecordCommandStdoutEpipeTest extends TestCase
{
    use RequiresWorkingPty;

    /** Covers the 2 s exit window, the 2 s SIGTERM ladder and PHP start-up on a loaded host. */
    private const DEADLINE_SEC = 30.0;

    public function testRecordEndsWhenStdoutReaderIsGoneAndTheChildKeepsWriting(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('The EPIPE path is PosixPump-only; Windows records through WindowsRecordLoop.');
        }
        $this->requirePtySyscalls();

        $script = __DIR__ . '/Support/record-stdout-epipe-child.php';
        $cassette = \tempnam(\sys_get_temp_dir(), 'rec-epipe-');
        $this->assertIsString($cassette);

        $process = \proc_open(
            [\PHP_BINARY, $script, $cassette],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process, 'child must spawn');
        \stream_set_blocking($pipes[1], false);
        \stream_set_blocking($pipes[2], false);

        $out = '';
        $err = '';
        $exit = null;
        $started = \microtime(true);
        try {
            while (\microtime(true) - $started < self::DEADLINE_SEC) {
                $out .= (string) \stream_get_contents($pipes[1]);
                $err .= (string) \stream_get_contents($pipes[2]);
                $status = \proc_get_status($process);
                if (!$status['running']) {
                    $exit = $status['exitcode'];
                    break;
                }
                \usleep(20_000);
            }
            $out .= (string) \stream_get_contents($pipes[1]);
            $err .= (string) \stream_get_contents($pipes[2]);
        } finally {
            if ($exit === null) {
                // The recorded writer dies with the master: its session
                // gets SIGHUP once this child's PTY fds are gone.
                \proc_terminate($process, 9);
            }
            \fclose($pipes[1]);
            \fclose($pipes[2]);
            \proc_close($process);
            @\unlink($cassette);
        }

        $this->assertNotNull(
            $exit,
            \sprintf('record must end within %.0f s once STDOUT is gone; stderr: %s', self::DEADLINE_SEC, $err),
        );
        $this->assertSame(0, $exit, 'the child script must run to the end; stderr: ' . $err);
        $this->assertMatchesRegularExpression(
            '/^rc=-?\d+$/m',
            $out,
            'RecordCommand::run() must return; stderr: ' . $err,
        );
        $this->assertStringContainsString('candy-vcr record: recorded', $err, 'the cassette is still closed and reported');
    }
}
