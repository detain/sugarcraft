<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Pty\SignalForwarder;
use SugarCraft\Pty\Support\OpenFlags;

/**
 * Integration tests for SignalForwarder::attachSigwinchToFd().
 *
 * These tests require a real /dev/tty (not available in headless CI
 * containers) so they are skipped when the device is absent.
 */
final class SignalForwarderDevTtyTest extends TestCase
{
    use \SugarCraft\Pty\Tests\Support\RequiresPtyCapability;

    private function requireDevTty(): void
    {
        $this->requireFfiOnlyCapability();
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('sugar-pty is POSIX-only; Windows ConPTY is a separate port.');
        }
        if (!\is_readable('/dev/tty') || !\is_writable('/dev/tty')) {
            $this->markTestSkipped('/dev/tty is not available on this host (headless CI environment).');
        }
    }

    protected function tearDown(): void
    {
        if (\defined('SIGWINCH')) {
            SignalForwarder::reset(SIGWINCH);
        }
    }

    public function testAttachSigwinchToFdInstallsHandlerAndReportsSize(): void
    {
        $this->requireDevTty();
        $this->requirePcntl();

        // O_RDWR — read/write access for /dev/tty
        $ttyFd = \SugarCraft\Pty\Libc::lib()->open('/dev/tty', OpenFlags::O_RDWR);
        if ($ttyFd < 0) {
            $this->markTestSkipped('Could not open /dev/tty.');
        }

        try {
            $invocations = 0;
            $reportedCols = null;
            $reportedRows = null;

            $ok = SignalForwarder::attachSigwinchToFd(
                $ttyFd,
                function () use (&$invocations): array {
                    $invocations++;
                    return ['cols' => 120, 'rows' => 40];
                },
                function (int $cols, int $rows) use (&$reportedCols, &$reportedRows): void {
                    $reportedCols = $cols;
                    $reportedRows = $rows;
                },
                async: false,
            );

            $this->assertTrue($ok, 'attachSigwinchToFd should return true');

            // Deliver SIGWINCH and dispatch the handler.
            \posix_kill(\posix_getpid(), SIGWINCH);
            SignalForwarder::dispatch();

            $this->assertSame(1, $invocations, 'size provider should have been invoked exactly once');
            $this->assertSame(120, $reportedCols);
            $this->assertSame(40, $reportedRows);
        } finally {
            \SugarCraft\Pty\Libc::lib()->close($ttyFd);
        }
    }

    public function testAttachSigwinchToFdHandlesProviderException(): void
    {
        $this->requireDevTty();
        $this->requirePcntl();

        // O_RDWR
        $ttyFd = \SugarCraft\Pty\Libc::lib()->open('/dev/tty', OpenFlags::O_RDWR);
        if ($ttyFd < 0) {
            $this->markTestSkipped('Could not open /dev/tty.');
        }

        try {
            $ok = SignalForwarder::attachSigwinchToFd(
                $ttyFd,
                function (): array {
                    throw new \RuntimeException('size lookup failed');
                },
                null,
                async: false,
            );

            $this->assertTrue($ok);

            // Must NOT throw, must NOT crash dispatch.
            \posix_kill(\posix_getpid(), SIGWINCH);
            SignalForwarder::dispatch();

            // No exception propagated — reaching here means success.
            $this->assertTrue(true);
        } finally {
            \SugarCraft\Pty\Libc::lib()->close($ttyFd);
        }
    }

    public function testAttachSigwinchToFdReturnsFalseWhenPcntlUnavailable(): void
    {
        // This test does not need /dev/tty — we just verify the early return.
        if (SignalForwarder::pcntlReady()) {
            $this->markTestSkipped('pcntl is available — this test is for the unavailable path.');
        }

        $ok = SignalForwarder::attachSigwinchToFd(
            0, // arbitrary fd — should not be opened
            fn (): array => ['cols' => 80, 'rows' => 24],
        );

        $this->assertFalse($ok);
    }
}
