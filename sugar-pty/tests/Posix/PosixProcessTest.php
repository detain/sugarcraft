<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests\Posix;

use PHPUnit\Framework\TestCase;
use SugarCraft\Pty\Contract\Process;
use SugarCraft\Pty\Posix\PosixProcess;
use SugarCraft\Pty\PtyException;

/**
 * Round-trip tests for {@see PosixProcess}: spawn real binaries
 * (`/bin/echo`, `/bin/sh`, `/bin/sleep`) and assert the lifecycle
 * matches the {@see Process} contract (portable-pty's `Child` shape).
 *
 * All long-running test paths have a wall-clock deadline so a
 * regression in wait()/drain can't hang the suite indefinitely.
 */
final class PosixProcessTest extends TestCase
{
    private function requireRealBinaries(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('PosixProcess is POSIX-only.');
        }
        foreach (['/bin/echo', '/bin/sh', '/bin/sleep'] as $bin) {
            if (!\is_executable($bin)) {
                $this->markTestSkipped("Required binary {$bin} is not executable on this host.");
            }
        }
    }

    public function testImplementsContractProcess(): void
    {
        $this->requireRealBinaries();

        $proc = PosixProcess::spawn(['/bin/echo', 'hello'], null, true, false);
        $this->assertInstanceOf(Process::class, $proc);
        $this->assertGreaterThan(0, $proc->pid());
        $proc->wait();
    }

    public function testSpawnsAndReportsExitCodeZero(): void
    {
        $this->requireRealBinaries();

        $proc = PosixProcess::spawn(['/bin/echo', 'hello'], null, true, false);
        $this->assertSame(0, $proc->wait());
        $this->assertSame(0, $proc->exitCode());
        $this->assertStringContainsString('hello', $proc->stdoutBytes());
    }

    public function testSpawnsAndReportsNonZeroExitCode(): void
    {
        $this->requireRealBinaries();

        $proc = PosixProcess::spawn(['/bin/sh', '-c', 'exit 42']);
        $this->assertSame(42, $proc->wait());
    }

    public function testNoCaptureStdoutBytesEmpty(): void
    {
        $this->requireRealBinaries();

        // captureStdout=false → stdout inherits parent STDOUT; nothing buffered.
        $proc = PosixProcess::spawn(['/bin/echo', 'hello'], null, false, false);
        $proc->wait();
        $this->assertSame('', $proc->stdoutBytes());
        $this->assertSame('', $proc->stderrBytes());
    }

    public function testCaptureStdoutAndStderrSeparately(): void
    {
        $this->requireRealBinaries();

        $proc = PosixProcess::spawn(
            ['/bin/sh', '-c', 'echo out; echo err >&2'],
            null,
            true,
            true,
        );
        $this->assertSame(0, $proc->wait());
        $this->assertStringContainsString('out', $proc->stdoutBytes());
        $this->assertStringContainsString('err', $proc->stderrBytes());
        $this->assertStringNotContainsString('err', $proc->stdoutBytes());
        $this->assertStringNotContainsString('out', $proc->stderrBytes());
    }

    public function testKillSigtermTerminatesLongRunningChild(): void
    {
        $this->requireRealBinaries();
        if (!\extension_loaded('pcntl')) {
            $this->markTestSkipped('pcntl extension required for signal tests.');
        }

        $proc     = PosixProcess::spawn(['/bin/sleep', '10']);
        $deadline = \microtime(true) + 2.0;
        $proc->kill(Process::SIGTERM);
        $proc->wait();
        $this->assertLessThan($deadline, \microtime(true), 'wait() after SIGTERM took longer than 2s');
        $this->assertTrue($proc->exited());
    }

    public function testKillSigkillTerminatesUncooperativeChild(): void
    {
        $this->requireRealBinaries();
        if (!\extension_loaded('pcntl')) {
            $this->markTestSkipped('pcntl extension required for signal tests.');
        }

        $proc     = PosixProcess::spawn(['/bin/sleep', '10']);
        $deadline = \microtime(true) + 2.0;
        $proc->kill(Process::SIGKILL);
        $proc->wait();
        $this->assertLessThan($deadline, \microtime(true), 'wait() after SIGKILL took longer than 2s');
        $this->assertTrue($proc->exited());
    }

    public function testExitedReturnsFalseWhileRunningTrueAfterExit(): void
    {
        $this->requireRealBinaries();

        $proc = PosixProcess::spawn(['/bin/sh', '-c', 'sleep 0.2']);
        $this->assertFalse($proc->exited(), 'exited() should be false immediately after spawn');
        $proc->wait();
        $this->assertTrue($proc->exited());
        $this->assertSame(0, $proc->exitCode());
    }

    public function testWaitIdempotentReturnsCachedExitCode(): void
    {
        $this->requireRealBinaries();

        $proc = PosixProcess::spawn(['/bin/sh', '-c', 'exit 5']);
        $this->assertSame(5, $proc->wait());
        $this->assertSame(5, $proc->wait());
        $this->assertSame(5, $proc->exitCode());
    }

    public function testNoStdinFromParent(): void
    {
        $this->requireRealBinaries();

        // Parent stdin is bound to /dev/null, so `read line` hits EOF
        // immediately and `$line` ends up empty.
        $proc = PosixProcess::spawn(
            ['/bin/sh', '-c', 'read line; echo "got: $line"'],
            null,
            true,
            false,
        );
        $proc->wait();
        $this->assertStringContainsString('got:', $proc->stdoutBytes());
    }

    public function testConstructorRejectsNonResource(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PosixProcess(123, 'not-a-resource');
    }

    public function testSpawnRejectsEmptyCommand(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PosixProcess::spawn([]);
    }

    public function testPtyExceptionClassReachable(): void
    {
        // Sanity-check that the spawn failure path's exception type is wired up;
        // forcing a real proc_open() failure on Linux is unreliable because
        // execvp() failures still produce a valid parent-side resource (the
        // failure surfaces only in the child's exit code).
        $this->assertTrue(\class_exists(PtyException::class));
    }

    public function testSpawnInheritsCustomEnv(): void
    {
        $this->requireRealBinaries();

        $proc = PosixProcess::spawn(
            ['/bin/sh', '-c', 'echo "$MY_VAR"'],
            ['MY_VAR' => 'sweet'],
            true,
            false,
        );
        $this->assertSame(0, $proc->wait());
        $this->assertStringContainsString('sweet', $proc->stdoutBytes());
    }

    /**
     * An inherited stdout/stderr must not move the shared file offset. The
     * host writes through php://stdout, so the \STDOUT handle's own position
     * stays at 0; handing \STDOUT to proc_open seeked fd 1 back there and,
     * with output redirected to a file, everything after overwrote the head
     * of the file. Run in a subprocess whose stdout and stderr share one
     * file, the shape of `phpunit > out 2>&1`.
     */
    public function testInheritedStdioKeepsTheRedirectedFileOffset(): void
    {
        $this->requireRealBinaries();
        $dir = \sys_get_temp_dir() . '/pty-inherit-' . \getmypid() . '-' . \bin2hex(\random_bytes(4));
        \mkdir($dir);
        $script = $dir . '/host.php';
        $out    = $dir . '/out.txt';
        \file_put_contents($script, '<?php require ' . \var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . '$o = fopen("php://stdout", "w"); fwrite($o, "HEAD-LINE\\n");'
            . '$e = fopen("php://stderr", "w"); fwrite($e, "ERR-LINE\\n");'
            . '$p = \\SugarCraft\\Pty\\Posix\\PosixProcess::spawn(["/bin/sh", "-c", "echo child-out; echo child-err >&2"]);'
            . '$p->wait(); fwrite($o, "TAIL-LINE\\n");');

        try {
            $fh = \fopen($out, 'w');
            self::assertIsResource($fh);
            $proc = \proc_open([\PHP_BINARY, $script], [0 => ['file', '/dev/null', 'r'], 1 => $fh, 2 => $fh], $pipes);
            self::assertIsResource($proc);
            \fclose($fh);
            self::assertSame(0, \proc_close($proc));

            self::assertSame("HEAD-LINE\nERR-LINE\nchild-out\nchild-err\nTAIL-LINE\n", \file_get_contents($out));
        } finally {
            @\unlink($script);
            @\unlink($out);
            @\rmdir($dir);
        }
    }
}
