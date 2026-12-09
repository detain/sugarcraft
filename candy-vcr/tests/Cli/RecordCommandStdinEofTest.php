<?php

declare(strict_types=1);

namespace SugarCraft\Vcr\Tests\Cli;

use PHPUnit\Framework\TestCase;
use SugarCraft\Vcr\Cli\RecordCommand;
use SugarCraft\Vcr\Tests\Support\RequiresWorkingPty;

/**
 * `candy-vcr record -- <cmd> < /dev/null`: with stdin at EOF the pump hands
 * back a live child once it has been silent for the stdin-EOF grace. That is
 * not the EPIPE case: a child that is only quiet must be waited on and keep
 * its own exit code, never SIGTERMed. A child that never stops writing must
 * not grow the cassette without limit either: past the post-EOF output cap
 * the rest is dropped and the child is stopped.
 *
 * Each record runs in a child PHP process so a regression fails on this
 * test's deadline instead of hanging the suite.
 */
final class RecordCommandStdinEofTest extends TestCase
{
    use RequiresWorkingPty;

    /** Covers the 3 s child, the 2 s SIGTERM ladder and PHP start-up on a loaded host. */
    private const DEADLINE_SEC = 30.0;

    public function testASilentChildWithStdinAtEofIsWaitedOnAndKeepsItsExitCode(): void
    {
        [$exit, $out, $err, $tape] = $this->record('silent');

        $this->assertSame(0, $exit, 'the child script must run to the end; stderr: ' . $err);
        $this->assertStringContainsString('rc=0', $out, 'the silent child exits 0 on its own; stderr: ' . $err);
        $this->assertStringContainsString('(exit 0)', $err);
        $this->assertStringContainsString('done', $tape, 'output after the silence is still recorded');
    }

    public function testAChattyChildWithStdinAtEofIsStoppedAtTheOutputCap(): void
    {
        [$exit, $out, $err, $tape] = $this->record('chatty');

        $this->assertSame(0, $exit, 'the child script must run to the end; stderr: ' . $err);
        $this->assertMatchesRegularExpression('/^rc=(\d+)$/m', $out, 'RecordCommand::run() must return; stderr: ' . $err);
        $this->assertDoesNotMatchRegularExpression('/^rc=0$/m', $out, 'a capped cassette is not a clean run');
        $this->assertStringContainsString((string) (64 * 1024), $err, 'the cap is reported; stderr: ' . $err);
        $this->assertLessThan(1024 * 1024, \strlen($tape), 'the cassette stops near the 64 KiB cap');
    }

    public function testACappedChildThatIgnoresSigtermAndFallsSilentIsKilled(): void
    {
        // The SIGKILL step used to run only when another chunk crossed the
        // tap, so this child's 60 s sleep held record for its whole length.
        [$exit, $out, $err, $tape] = $this->record('stubborn');

        $this->assertSame(0, $exit, 'the child script must run to the end; stderr: ' . $err);
        $this->assertMatchesRegularExpression('/^rc=(\d+)$/m', $out, 'RecordCommand::run() must return; stderr: ' . $err);
        $this->assertDoesNotMatchRegularExpression('/^rc=0$/m', $out, 'a capped cassette is not a clean run');
        $this->assertStringContainsString((string) (64 * 1024), $err, 'the cap is reported; stderr: ' . $err);
    }

    public function testTheOutputCapMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RecordCommand(null, 0);
    }

    /**
     * @return array{0: int|null, 1: string, 2: string, 3: string} exit, stdout, stderr, cassette
     */
    private function record(string $mode): array
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('The stdin-EOF grace is PosixPump-only; Windows records through WindowsRecordLoop.');
        }
        $this->requirePtySyscalls();

        $script = __DIR__ . '/Support/record-stdin-eof-child.php';
        $cassette = \tempnam(\sys_get_temp_dir(), 'rec-eof-');
        $this->assertIsString($cassette);

        $process = \proc_open(
            [\PHP_BINARY, $script, $cassette, $mode],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process, 'child must spawn');
        \stream_set_blocking($pipes[1], false);
        \stream_set_blocking($pipes[2], false);

        $out = '';
        $err = '';
        $exit = null;
        $tape = '';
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
            $tape = (string) @\file_get_contents($cassette);
        } finally {
            if ($exit === null) {
                \proc_terminate($process, 9);
            }
            \fclose($pipes[1]);
            \fclose($pipes[2]);
            \proc_close($process);
            @\unlink($cassette);
        }

        $this->assertNotNull(
            $exit,
            \sprintf('record must end within %.0f s; stderr: %s', self::DEADLINE_SEC, $err),
        );
        return [$exit, $out, $err, $tape];
    }
}
