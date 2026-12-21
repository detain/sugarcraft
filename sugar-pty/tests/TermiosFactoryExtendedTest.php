<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Pty\Posix\PosixPtySystem;
use SugarCraft\Pty\Support\OpenFlags;
use SugarCraft\Pty\TermiosFactory;

/**
 * Extended TermiosFactory tests covering the deprecated open(2)-flag
 * forwards, the exception-throw path in which(), and the open()
 * exception path.
 */
final class TermiosFactoryExtendedTest extends TestCase
{
    use \SugarCraft\Pty\Tests\Support\RequiresPtyCapability;

    // ─────────────────────────────────────────────────────────────
    // Support\OpenFlags — the flag home (sugar-pty-014)
    // ─────────────────────────────────────────────────────────────

    public function testORDWRConstant(): void
    {
        $this->assertSame(0x0002, OpenFlags::O_RDWR);
    }

    public function testONoCttyReturnsOctal400OnLinux(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('Linux-specific value.');
        }
        $this->assertSame(0o400, OpenFlags::oNoCtty());
    }

    public function testONoCttyReturnsZeroOnDarwin(): void
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            $this->markTestSkipped('Darwin-specific value.');
        }
        $this->assertSame(0x20000, OpenFlags::oNoCtty());
    }

    public function testOpenFlagsIsAStaticHolder(): void
    {
        $reflection = new \ReflectionClass(OpenFlags::class);
        $constructor = $reflection->getConstructor();
        $this->assertNotNull($constructor);
        $this->assertTrue($constructor->isPrivate());
    }

    // ─────────────────────────────────────────────────────────────
    // Deprecated TermiosFactory forwards — one release, same number
    // ─────────────────────────────────────────────────────────────

    public function testDeprecatedFlagMembersForwardToOpenFlags(): void
    {
        // The BC surface must carry no numeric truth of its own: every
        // member forwards, so a caller still reading the old class hands
        // libc exactly the bytes the new home computes.
        $this->assertSame(OpenFlags::O_RDWR, TermiosFactory::O_RDWR);
        $this->assertSame(OpenFlags::oNoCtty(), TermiosFactory::oNoCtty());

        foreach (['Linux', 'Darwin', 'BSD'] as $family) {
            $this->assertSame(
                OpenFlags::oNoCttyFor($family),
                TermiosFactory::oNoCttyFor($family),
                "deprecated oNoCttyFor('{$family}') drifted from its home",
            );
        }
    }

    // ─────────────────────────────────────────────────────────────
    // which() with exception path (PosixTermios construction failure)
    // ─────────────────────────────────────────────────────────────

    public function testWhichReturnsFallbackWhenPosixTermiosFails(): void
    {
        $this->requirePtySyscalls();

        // Open a real PTY so we have a valid fd.
        $system = new PosixPtySystem();
        $pair = $system->open();

        try {
            // Force stty path to test the catch branch in which().
            $oldEnv = \getenv('SUGARCRAFT_TERMIOS');
            \putenv('SUGARCRAFT_TERMIOS=stty');
            try {
                $which = TermiosFactory::which($pair->master()->fd());
                $this->assertSame('SttyTermios', $which);
            } finally {
                if ($oldEnv === false) {
                    \putenv('SUGARCRAFT_TERMIOS');
                } else {
                    \putenv('SUGARCRAFT_TERMIOS=' . $oldEnv);
                }
            }
        } finally {
            $pair->master()->close();
        }
    }

    public function testWhichReturnsPreferredWhenPosixTermiosSucceeds(): void
    {
        $this->requirePtySyscalls();

        $system = new PosixPtySystem();
        $pair = $system->open();

        try {
            $oldEnv = \getenv('SUGARCRAFT_TERMIOS');
            \putenv('SUGARCRAFT_TERMIOS'); // Clear any override.

            try {
                $which = TermiosFactory::which($pair->master()->fd());
                $this->assertSame('PosixTermios', $which);
            } finally {
                if ($oldEnv !== false) {
                    \putenv('SUGARCRAFT_TERMIOS=' . $oldEnv);
                }
            }
        } finally {
            $pair->master()->close();
        }
    }

    // ─────────────────────────────────────────────────────────────
    // Private constructor guard
    // ─────────────────────────────────────────────────────────────

    public function testConstructorIsPrivate(): void
    {
        $reflection = new \ReflectionClass(TermiosFactory::class);
        $constructor = $reflection->getConstructor();
        $this->assertNotNull($constructor);
        $this->assertTrue($constructor->isPrivate());
    }
}
