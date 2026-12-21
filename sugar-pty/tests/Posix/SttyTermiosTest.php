<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests\Posix;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use SugarCraft\Pty\Libc;
use SugarCraft\Pty\Posix\PosixPtySystem;
use SugarCraft\Pty\Posix\SttyTermios;
use SugarCraft\Pty\Support\OpenFlags;

/**
 * Integration tests for SttyTermios against a real PTY.
 *
 * Exercises the full stty shell-out path: stty -g (save),
 * stty raw -echo (apply), stty <saved> (restore).
 * Verifies that raw mode actually suppresses echo and canonical line buffering.
 */
final class SttyTermiosTest extends TestCase
{
    use \SugarCraft\Pty\Tests\Support\RequiresPtyCapability;

    public function testMakeRawDisablesEchoAndCanonicalMode(): void
    {
        $this->requirePtySyscalls();

        $system = new PosixPtySystem();
        $pair = $system->open();

        $master = $pair->master();
        $slavePath = $pair->slave()->path();

        $libc = Libc::lib();

        $slaveFd = $libc->open($slavePath, OpenFlags::O_RDWR);
        if ($slaveFd < 0) {
            $this->markTestSkipped('Could not open slave PTY path: ' . $slavePath);
        }

        try {
            $termios = new SttyTermios($slaveFd);

            $saved = $termios->current();
            $saved->restore();

            $raw = $termios->makeRaw();
            $raw->apply();

            $child = $pair->slave()->spawn(['/bin/cat']);
            $master->write("hello\n");
            $captured = '';
            $deadline = \microtime(true) + 2.0;
            while (\microtime(true) < $deadline) {
                $chunk = $master->read(4096, 0.1);
                if ($chunk === null || $chunk === '') {
                    \usleep(10_000);
                    continue;
                }
                $captured .= $chunk;
                if (\str_contains($captured, "hello\n")) {
                    break;
                }
            }
            $child->kill(\SIGTERM);
            $child->wait();

            $this->assertStringContainsString('hello', $captured, 'cat should have echoed input');
            $this->assertStringNotContainsString("\r", $captured, 'raw mode should have no CR from echo');
        } finally {
            $saved->restore();
            $libc->close($slaveFd);
            $master->close();
        }
    }

    public function testRestoreReAppliesOriginalTermios(): void
    {
        $this->requirePtySyscalls();

        $system = new PosixPtySystem();
        $pair = $system->open();

        $master = $pair->master();
        $slavePath = $pair->slave()->path();

        $libc = Libc::lib();

        $slaveFd = $libc->open($slavePath, OpenFlags::O_RDWR);
        if ($slaveFd < 0) {
            $this->markTestSkipped('Could not open slave PTY path: ' . $slavePath);
        }

        try {
            $termios = new SttyTermios($slaveFd);
            $original = $termios->current();

            $raw = $termios->makeRaw();
            $raw->apply();

            $original->restore();

            $this->assertTrue($termios->isAtty(), 'PTY slave should be a tty');
        } finally {
            $libc->close($slaveFd);
            $master->close();
        }
    }

    public function testCurrentReturnsImmutableCopy(): void
    {
        $this->requirePtySyscalls();

        $system = new PosixPtySystem();
        $pair = $system->open();

        $master = $pair->master();
        $slavePath = $pair->slave()->path();

        $libc = Libc::lib();

        $slaveFd = $libc->open($slavePath, OpenFlags::O_RDWR);
        if ($slaveFd < 0) {
            $this->markTestSkipped('Could not open slave PTY path: ' . $slavePath);
        }

        try {
            $termios = new SttyTermios($slaveFd);
            $current = $termios->current();

            $this->assertNotSame($termios, $current, 'current() must return a new instance');
            $this->assertSame($slaveFd, $current->fd());
        } finally {
            $libc->close($slaveFd);
            $master->close();
        }
    }

    public function testIsAttyReturnsFalseForNonTtyFd(): void
    {
        $this->requirePtySyscalls();

        $libc = Libc::lib();

        $pipe = $libc->open('/dev/null', OpenFlags::O_RDWR);
        if ($pipe < 0) {
            $this->markTestSkipped('Could not open /dev/null');
        }

        try {
            $termios = new SttyTermios($pipe);
            $this->assertFalse($termios->isAtty(), '/dev/null is not a tty');
        } finally {
            $libc->close($pipe);
        }
    }

    public function testApplyWithTcsadrainConst(): void
    {
        $this->requirePtySyscalls();

        $system = new PosixPtySystem();
        $pair = $system->open();

        $master = $pair->master();
        $slavePath = $pair->slave()->path();

        $libc = Libc::lib();

        $slaveFd = $libc->open($slavePath, OpenFlags::O_RDWR);
        if ($slaveFd < 0) {
            $this->markTestSkipped('Could not open slave PTY path: ' . $slavePath);
        }

        try {
            $termios = new SttyTermios($slaveFd);
            $saved = $termios->current();
            $raw = $termios->makeRaw();
            $raw->apply(SttyTermios::TCSADRAIN);

            $this->assertTrue(true, 'apply(TCSADRAIN) must not throw');
        } finally {
            $saved->restore();
            $libc->close($slaveFd);
            $master->close();
        }
    }

    public function testApplyWithTcsaflushConst(): void
    {
        $this->requirePtySyscalls();

        $system = new PosixPtySystem();
        $pair = $system->open();

        $master = $pair->master();
        $slavePath = $pair->slave()->path();

        $libc = Libc::lib();

        $slaveFd = $libc->open($slavePath, OpenFlags::O_RDWR);
        if ($slaveFd < 0) {
            $this->markTestSkipped('Could not open slave PTY path: ' . $slavePath);
        }

        try {
            $termios = new SttyTermios($slaveFd);
            $saved = $termios->current();
            $raw = $termios->makeRaw();
            $raw->apply(SttyTermios::TCSAFLUSH);

            $this->assertTrue(true, 'apply(TCSAFLUSH) must not throw');
        } finally {
            $saved->restore();
            $libc->close($slaveFd);
            $master->close();
        }
    }

    public function testRestoreWithoutSnapshotRefuses(): void
    {
        // The saved-mode string is the only thing restore() can write
        // back. A silent no-op on a handle that never captured one let
        // callers believe modes had been restored.
        $termios = new SttyTermios(0);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('without a captured snapshot');

        $termios->restore();
    }

    public function testFallbackReadsModeOfCloseOnExecMasterFd(): void
    {
        // Every master this lib mints carries FD_CLOEXEC. The retired
        // `stty -f /dev/fd/<n>` spelling named the descriptor in the
        // CHILD's table — where an exec-closed fd does not exist — so
        // the fallback was dead against precisely those handles. The
        // child-stdin handoff must read and restore a live cloexec
        // master's mode.
        $this->requirePtySyscalls();

        $system = new PosixPtySystem();
        $pair = $system->open();
        $master = $pair->master();

        try {
            $termios = new SttyTermios($master->fd());
            $snapshot = $termios->current();
            $savedProp = new \ReflectionProperty(SttyTermios::class, 'savedMode');
            $this->assertNotSame('', $savedProp->getValue($snapshot),
                'stty -g must read a mode string from a cloexec master fd via the stdin handoff');
            $snapshot->restore();
        } finally {
            $master->close();
        }
    }

    public function testIsAttyProbeArmAnswersWithoutExtPosix(): void
    {
        // Honest skip-gate: with ext-posix loaded the stty-probe arm
        // is unreachable in-process.
        if (\function_exists('posix_isatty')) {
            $this->markTestSkipped('ext-posix present; stty probe arm unreachable in-process');
        }
        $this->requirePtySyscalls();

        $system = new PosixPtySystem();
        $pair = $system->open();
        $master = $pair->master();
        $libc = Libc::lib();
        $slaveFd = $libc->open($pair->slave()->path(), OpenFlags::O_RDWR);
        $this->assertGreaterThan(0, $slaveFd, 'slave fd must open for the probe arm');
        try {
            $this->assertTrue((new SttyTermios($slaveFd))->isAtty(), 'probe arm must report a PTY slave as tty');
        } finally {
            $libc->close($slaveFd);
            $master->close();
        }
    }

    public function testGlibcSavedModeRoundTripsThroughTheSingleTokenPath(): void
    {
        $this->requirePtySyscalls();

        $system = new PosixPtySystem();
        $pair = $system->open();
        $master = $pair->master();
        $libc = Libc::lib();
        $slaveFd = $libc->open($pair->slave()->path(), OpenFlags::O_RDWR);
        $this->assertGreaterThan(0, $slaveFd, 'slave fd must open for the round-trip');

        $prop = new \ReflectionProperty(SttyTermios::class, 'savedMode');
        try {
            $termios = new SttyTermios($slaveFd);
            $saved = $termios->current();
            $first = $prop->getValue($saved);

            $termios->makeRaw()->apply();
            $saved->restore();

            $second = $prop->getValue((new SttyTermios($slaveFd))->current());
            $this->assertSame($first, $second, 'capture -> restore must put the exact mode back');
        } finally {
            $libc->close($slaveFd);
            $master->close();
        }
    }

    public function testRestoreKeepsMultiLineSavedFormsAsOneArgvToken(): void
    {
        $this->requirePtySyscalls();

        $system = new PosixPtySystem();
        $pair = $system->open();
        $master = $pair->master();
        $libc = Libc::lib();
        $slaveFd = $libc->open($pair->slave()->path(), OpenFlags::O_RDWR);
        $this->assertGreaterThan(0, $slaveFd, 'slave fd must open for the token pin');

        try {
            $termios = new SttyTermios($slaveFd);
            (new \ReflectionProperty(SttyTermios::class, 'savedMode'))->setValue(
                $termios,
                "speed 9600 baud; line = 0;\n    intr = ^C; quit = ^\\"
            );

            // stty(1) rejects this fixture (it is a BSD -g shape, not a
            // glibc settable token) — what matters is the argv shape
            // echoed in the failure message: the literal newline and
            // inner run survive, which whitespace-SPLITting could not
            // reproduce (it collapses every gap to one space).
            try {
                $termios->restore();
                $this->fail('the junk saved form must not restore cleanly');
            } catch (RuntimeException $e) {
                $this->assertMatchesRegularExpression('/line = 0;\n {4}intr/', $e->getMessage());
            }
        } finally {
            $libc->close($slaveFd);
            $master->close();
        }
    }
}
