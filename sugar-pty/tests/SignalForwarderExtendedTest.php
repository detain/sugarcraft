<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Pty\Posix\PosixPtySystem;
use SugarCraft\Pty\SignalForwarder;

/**
 * Extended SignalForwarder tests covering attachSigwinchToFd,
 * attachedSignals, and the dispatch() edge case.
 */
final class SignalForwarderExtendedTest extends TestCase
{
    use \SugarCraft\Pty\Tests\Support\RequiresPtyCapability;
    use \SugarCraft\Pty\Tests\Support\RawWinsizeQuery;

    protected function tearDown(): void
    {
        SignalForwarder::reset();
    }

    // ─────────────────────────────────────────────────────────────
    // attachSigwinchToFd()
    // ─────────────────────────────────────────────────────────────

    public function testAttachSigwinchToFdReturnsFalseWhenPcntlMissing(): void
    {
        // If pcntl is missing, the method must return false cleanly.
        if (SignalForwarder::pcntlReady()) {
            $this->markTestSkipped('Only meaningful when pcntl is NOT available.');
        }

        $ok = SignalForwarder::attachSigwinchToFd(
            0,
            static fn () => ['cols' => 80, 'rows' => 24],
        );
        $this->assertFalse($ok);
    }

    public function testAttachSigwinchToFdReturnsFalseWhenSigwinchUndefined(): void
    {
        $this->requirePcntl();

        if (\defined('SIGWINCH')) {
            $this->markTestSkipped('Only meaningful when SIGWINCH is NOT defined.');
        }

        $ok = SignalForwarder::attachSigwinchToFd(
            0,
            static fn () => ['cols' => 80, 'rows' => 24],
        );
        $this->assertFalse($ok);
    }

    public function testAttachSigwinchToFdWithRealFd(): void
    {
        $this->requirePtySyscalls();
        $this->requirePcntl();

        $pair = (new PosixPtySystem())->open();
        $pty = $pair->master();
        try {
            $invoked = 0;
            $ok = SignalForwarder::attachSigwinchToFd(
                $pty->fd(),
                function () use (&$invoked): array {
                    $invoked++;
                    return ['cols' => 77, 'rows' => 22];
                },
                async: false,
            );

            $this->assertTrue($ok);

            \posix_kill(\posix_getpid(), SIGWINCH);
            SignalForwarder::dispatch();

            // sugar-pty-009: one drain consults the provider ONCE. The
            // post-ioctl drift re-check PTY-36 pinned is gone — reading
            // the size after the storm settled is what that second read
            // was reaching for, and the re-armed flag now covers the
            // race itself (see testResizeThatRacesTheWorkUnitReArmsTheNextDrain).
            $this->assertSame(1, $invoked, 'size provider must be consulted exactly once per resize work unit');
            $this->assertContains(SIGWINCH, SignalForwarder::attachedSignals());
        } finally {
            $pty->close();
        }
    }

    public function testAttachSigwinchToFdWithOnResizeCallback(): void
    {
        $this->requirePtySyscalls();
        $this->requirePcntl();

        $pair = (new PosixPtySystem())->open();
        $pty = $pair->master();
        try {
            $resizeCalled = false;
            $ok = SignalForwarder::attachSigwinchToFd(
                $pty->fd(),
                static fn () => ['cols' => 99, 'rows' => 33],
                function (int $cols, int $rows) use (&$resizeCalled): void {
                    $resizeCalled = [$cols, $rows];
                },
                async: false,
            );

            $this->assertTrue($ok);

            \posix_kill(\posix_getpid(), SIGWINCH);
            SignalForwarder::dispatch();

            $this->assertIsArray($resizeCalled);
            $this->assertSame([99, 33], $resizeCalled);
        } finally {
            $pty->close();
        }
    }

    /**
     * sugar-pty-009 retired the bounded two-round re-apply: a drain reads
     * once and applies once, because the read now happens after the storm
     * settled rather than inside it. The race the second round existed for
     * still needs a pin, and the honest one is the re-arm — a SIGWINCH
     * that lands while the work unit is running must be applied by the
     * NEXT drain, not swallowed behind the current one.
     */
    public function testResizeThatRacesTheWorkUnitReArmsTheNextDrain(): void
    {
        $this->requirePtySyscalls();
        $this->requirePcntl();

        // Full reset zeroes the work-unit counter this pin reads.
        SignalForwarder::reset();

        $pair = (new PosixPtySystem())->open();
        $pty = $pair->master();
        try {
            $reads = 0;
            $applied = null;
            $ok = SignalForwarder::attachSigwinchToFd(
                $pty->fd(),
                // The first read returns the stale size AND raises a fresh
                // SIGWINCH — that is the resize racing the apply.
                function () use (&$reads): array {
                    ++$reads;
                    if ($reads === 1) {
                        \posix_kill(\posix_getpid(), SIGWINCH);

                        return ['cols' => 80, 'rows' => 24];
                    }

                    return ['cols' => 100, 'rows' => 30];
                },
                function (int $cols, int $rows) use (&$applied): void {
                    $applied = [$cols, $rows];
                },
                async: false,
            );

            $this->assertTrue($ok);

            \posix_kill(\posix_getpid(), SIGWINCH);
            SignalForwarder::dispatch();

            // Drain one: one read, the stale size, the racing signal
            // still queued behind the work rather than lost inside it.
            $this->assertSame(1, $reads);
            $this->assertSame([80, 24], $applied);

            SignalForwarder::dispatch();

            // Drain two: the size that raced it lands, onResize sees the
            // final pair, and two signals cost two work units — never one
            // apply per signal and never a second apply inside one drain.
            $this->assertSame(2, $reads);
            $this->assertSame([100, 30], $applied);
            $this->assertSame(2, SignalForwarder::resizeWorkUnits());
            $size = self::queryWinsize($pty->fd());
            $this->assertSame(100, $size['cols']);
            $this->assertSame(30, $size['rows']);
        } finally {
            SignalForwarder::reset();
            $pty->close();
        }
    }

    // ─────────────────────────────────────────────────────────────
    // attachedSignals()
    // ─────────────────────────────────────────────────────────────

    public function testAttachedSignalsReturnsEmptyArrayInitially(): void
    {
        SignalForwarder::reset();

        $signals = SignalForwarder::attachedSignals();
        $this->assertIsArray($signals);
        // After full reset, no signals should be attached.
        $this->assertSame([], $signals);
    }

    public function testAttachedSignalsContainsAttachedHandler(): void
    {
        $this->requirePcntl();

        if (!\defined('SIGCHLD')) {
            $this->markTestSkipped('SIGCHLD is not defined on this host.');
        }

        try {
            SignalForwarder::reset();
            $this->assertNotContains(SIGCHLD, SignalForwarder::attachedSignals());

            SignalForwarder::attachSigchld(static fn () => null, async: false);
            $this->assertContains(SIGCHLD, SignalForwarder::attachedSignals());
        } finally {
            SignalForwarder::reset();
        }
    }

    // ─────────────────────────────────────────────────────────────
    // dispatch() without pcntl_signal_dispatch
    // ─────────────────────────────────────────────────────────────

    public function testDispatchIsSafeToCallWhenPcntlNotAvailable(): void
    {
        // Just verify it doesn't throw.
        SignalForwarder::dispatch();
        $this->assertTrue(true);
    }

    // ─────────────────────────────────────────────────────────────
    // asyncEnabled()
    // ─────────────────────────────────────────────────────────────

    public function testAsyncEnabledFalseBeforeAnyAttach(): void
    {
        SignalForwarder::reset();
        $this->assertFalse(SignalForwarder::asyncEnabled());
    }

    public function testAsyncEnabledTrueAfterAsyncAttach(): void
    {
        $this->requirePcntl();

        if (!\defined('SIGCHLD')) {
            $this->markTestSkipped('SIGCHLD is not defined on this host.');
        }

        try {
            SignalForwarder::reset();
            SignalForwarder::attachSigchld(static fn () => null, async: true);
            $this->assertTrue(SignalForwarder::asyncEnabled());
        } finally {
            SignalForwarder::reset();
        }
    }
}
