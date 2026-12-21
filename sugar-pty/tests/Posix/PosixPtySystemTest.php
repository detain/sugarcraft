<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests\Posix;

use PHPUnit\Framework\TestCase;
use SugarCraft\Pty\Capability;
use SugarCraft\Pty\Contract\MasterPty;
use SugarCraft\Pty\Contract\PtyPair;
use SugarCraft\Pty\Contract\SlavePty;
use SugarCraft\Pty\Posix\PosixPtySystem;
use SugarCraft\Pty\PtyException;

final class PosixPtySystemTest extends TestCase
{
    use \SugarCraft\Pty\Tests\Support\RequiresPtyCapability;

    /**
     * Invoke the private static requireCloexec guard via reflection.
     *
     * Runs everywhere (no requirePtySyscalls() gate): the guard is pure
     * rc validation, the injection-free seam the helper was extracted to
     * make testable since fcntl runs through the libc singleton.
     */
    private function callRequireCloexec(int $rc, int $fd): void
    {
        $method = new \ReflectionMethod(PosixPtySystem::class, 'requireCloexec');
        $method->setAccessible(true);
        $method->invoke(null, $rc, $fd);
    }

    public function testRequireCloexecThrowsWhenFcntlFailed(): void
    {
        $this->expectException(PtyException::class);
        $this->expectExceptionMessageMatches('#FD_CLOEXEC#');

        $this->callRequireCloexec(-1, 7);
    }

    public function testRequireCloexecIsNoOpWhenFcntlSucceeded(): void
    {
        $this->callRequireCloexec(0, 7);
        $this->addToAssertionCount(1); // reaching here == no throw
    }

    public function testOpenReturnsPtyPairExposingMasterAndSlave(): void
    {
        $this->requirePtySyscalls();

        $system = new PosixPtySystem();
        $pair = $system->open();

        try {
            $this->assertInstanceOf(PtyPair::class, $pair);
            $this->assertInstanceOf(MasterPty::class, $pair->master());
            $this->assertInstanceOf(SlavePty::class, $pair->slave());
        } finally {
            $pair->master()->close();
        }
    }

    public function testOpenReturnsMasterWithValidFdAndSlavePath(): void
    {
        $this->requirePtySyscalls();

        $system = new PosixPtySystem();
        $pair = $system->open();

        try {
            $master = $pair->master();
            $this->assertGreaterThanOrEqual(0, $master instanceof \SugarCraft\Pty\Posix\PosixMasterPty ? $master->fd() : 0, 'master fd should be non-negative');
            $this->assertNotEmpty($master instanceof \SugarCraft\Pty\Posix\PosixMasterPty ? $pair->slave()->path() : '', 'slave path should be populated');
        } finally {
            $pair->master()->close();
        }
    }

    public function testSlavePathMatchesPlatformLayout(): void
    {
        $this->requirePtySyscalls();

        $system = new PosixPtySystem();
        $pair = $system->open();

        try {
            $slavePath = $pair->slave()->path();
            $expected = PHP_OS_FAMILY === 'Darwin'
                ? '#^/dev/ttys\d+$#'
                : '#^/dev/pts/\d+$#';
            $this->assertMatchesRegularExpression(
                $expected,
                $slavePath,
                "slave path '{$slavePath}' did not match {$expected} on " . PHP_OS_FAMILY,
            );
        } finally {
            $pair->master()->close();
        }
    }

    public function testCapabilitiesReturnsExpectedArray(): void
    {
        $this->requirePtySyscalls();

        $system = new PosixPtySystem();
        $caps = $system->capabilities();

        $this->assertIsArray($caps);
        $this->assertArrayHasKey('pty', $caps);
        $this->assertArrayHasKey('termios', $caps);
        $this->assertArrayHasKey('signal', $caps);
        $this->assertSame(true, $caps['pty']);
        $this->assertSame(true, $caps['termios']);
        $this->assertSame(true, $caps['signal']);
    }

    /**
     * sp-S11 BC pin: capabilities() is still exactly the three keys it has
     * always emitted. supports() merged an alphabet on top of the raw view;
     * it did not widen the view.
     */
    public function testCapabilitiesRawViewIsUnchanged(): void
    {
        $this->assertSame(
            ['pty' => true, 'termios' => true, 'signal' => true],
            (new PosixPtySystem())->capabilities(),
        );
    }

    /**
     * sp-S11: supports() answers the whole alphabet, including the keys the
     * POSIX map never names — the `?? true` a caller used to have to guess is
     * now the library's fallback. No requirePtySyscalls() gate: supports()
     * reads a literal array, so there is nothing platform-bound to skip on.
     */
    public function testSupportsAnswersKeysTheRawMapOmits(): void
    {
        $system = new PosixPtySystem();

        $this->assertTrue($system->supports(Capability::Pty));
        $this->assertTrue($system->supports(Capability::Termios));
        $this->assertTrue($system->supports(Capability::Signal));
        // Absence means the historical true — stated by the library now:
        $this->assertTrue($system->supports(Capability::ControllingTerminal));
        $this->assertTrue($system->supports(Capability::Signals));
        $this->assertTrue($system->supports(Capability::Fd));
        // And the mechanism POSIX genuinely does not have:
        $this->assertFalse($system->supports(Capability::ConPty));
    }

    public function testOpenWithCustomColsRowsDoesNotThrow(): void
    {
        $this->requirePtySyscalls();

        $system = new PosixPtySystem();
        $pair = $system->open(132, 40);

        try {
            $this->assertInstanceOf(PtyPair::class, $pair);
        } finally {
            $pair->master()->close();
        }
    }

    public function testTwoOpensReturnDistinctPairs(): void
    {
        $this->requirePtySyscalls();

        $system = new PosixPtySystem();
        $a = $system->open();
        $b = $system->open();

        try {
            $this->assertNotSame(
                $a->master() instanceof \SugarCraft\Pty\Posix\PosixMasterPty ? $a->master()->fd() : 0,
                $b->master() instanceof \SugarCraft\Pty\Posix\PosixMasterPty ? $b->master()->fd() : -1,
                'master fds must be distinct',
            );
            $this->assertNotSame(
                $a->slave()->path(),
                $b->slave()->path(),
                'kernel must assign distinct slave paths for concurrent masters',
            );
        } finally {
            $a->master()->close();
            $b->master()->close();
        }
    }
}
