<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Pty\Exception\UnsupportedPlatformException;
use SugarCraft\Pty\Posix\PosixPtySystem;
use SugarCraft\Pty\PtyException;
use SugarCraft\Pty\PtySystemFactory;
use SugarCraft\Pty\Windows\ConPtySystem;

final class PtySystemFactoryTest extends TestCase
{
    public function testDefaultReturnsPosixSystemOnPosixHost(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('the default resolves the ConPTY backend on Windows; pinned by testBackendConptyResolvesTheConPtySystemOnWindows');
        }
        $this->assertInstanceOf(PosixPtySystem::class, PtySystemFactory::new());
    }

    /**
     * `::new()` is the root factory per the project convention; the old
     * `::default()` alias was deleted once its last live callers (three
     * in candy-vcr) moved over — this pin keeps it dead.
     */
    public function testDeprecatedDefaultAliasIsRemoved(): void
    {
        // PTY-16: the ::default() alias was deleted after migrating its
        // last live callers; ::new() is the single factory entry point.
        $this->assertFalse(
            \method_exists(PtySystemFactory::class, 'default'),
            'the deprecated default() alias must not come back without a deprecation cycle',
        );
    }

    public function testForLinuxReturnsPosixSystem(): void
    {
        $this->assertInstanceOf(PosixPtySystem::class, PtySystemFactory::forPlatform('Linux'));
    }

    public function testForDarwinReturnsPosixSystem(): void
    {
        $this->assertInstanceOf(PosixPtySystem::class, PtySystemFactory::forPlatform('Darwin'));
    }

    public function testForBsdReturnsPosixSystem(): void
    {
        $this->assertInstanceOf(PosixPtySystem::class, PtySystemFactory::forPlatform('BSD'));
    }

    /**
     * C-TUI-6.c: Windows resolves the ConPTY adapter instead of throwing.
     * This runs on Linux too — `forPlatform('Windows')` must construct the
     * system without touching FFI, so the dependency-free construction law
     * is pinned off-Windows (before C-TUI-6.c this call threw, which is the
     * red-under-deletion shape for the factory wiring).
     */
    public function testWindowsResolvesTheConPtySystem(): void
    {
        $this->assertInstanceOf(ConPtySystem::class, PtySystemFactory::forPlatform('Windows'));
    }

    public function testUnknownPlatformThrowsUnsupportedPlatformException(): void
    {
        $this->expectException(UnsupportedPlatformException::class);
        PtySystemFactory::forPlatform('Unknown');
    }

    public function testUnsupportedPlatformExceptionExtendsPtyException(): void
    {
        // Callers catching the generic sugar-pty error type must not
        // miss the platform-specific subclass. 'Unknown' is the platform
        // with no backend; Windows now resolves ConPtySystem (C-TUI-6.c).
        try {
            PtySystemFactory::forPlatform('Unknown');
            $this->fail('Expected exception was not thrown');
        } catch (PtyException $e) {
            $this->assertInstanceOf(UnsupportedPlatformException::class, $e);
        }
    }

    public function testUnsupportedPlatformExceptionMessageIsActionable(): void
    {
        try {
            PtySystemFactory::forPlatform('Unknown');
            $this->fail('Expected exception was not thrown');
        } catch (UnsupportedPlatformException $e) {
            $msg = $e->getMessage();
            $this->assertStringContainsString('Unknown', $msg, 'message should name the detected platform');
            $this->assertStringContainsString('ConPTY', $msg, 'message should state which platforms the shipped backends cover');
            $this->assertStringContainsString('http', $msg, 'message should include an upstream URL');
        }
    }

    public function testFactoryHasNoPublicConstructor(): void
    {
        $reflection = new \ReflectionClass(PtySystemFactory::class);
        $ctor = $reflection->getConstructor();
        $this->assertNotNull($ctor);
        $this->assertFalse($ctor->isPublic(), 'PtySystemFactory should be statically callable only');
    }

    // -------------------------------------------------------------------------
    // SUGARCRAFT_PTY_BACKEND env-var tests
    // -------------------------------------------------------------------------

    public function testDefaultWithNoEnvVarReturnsPosixSystem(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX default is not available on Windows');
        }

        // Ensure env var is absent
        \putenv('SUGARCRAFT_PTY_BACKEND');
        $this->assertInstanceOf(PosixPtySystem::class, PtySystemFactory::new());
    }

    public function testBackendAutoReturnsPosixSystem(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX default is not available on Windows');
        }

        \putenv('SUGARCRAFT_PTY_BACKEND=auto');
        try {
            $this->assertInstanceOf(PosixPtySystem::class, PtySystemFactory::new());
        } finally {
            \putenv('SUGARCRAFT_PTY_BACKEND');
        }
    }

    public function testBackendPosixFfiReturnsPosixSystem(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX backend is not available on Windows');
        }

        \putenv('SUGARCRAFT_PTY_BACKEND=posix-ffi');
        try {
            $this->assertInstanceOf(PosixPtySystem::class, PtySystemFactory::new());
        } finally {
            \putenv('SUGARCRAFT_PTY_BACKEND');
        }
    }

    /**
     * P1-8e: `sidecar` and `pecl` were reserved names that only ever threw.
     * They are no longer recognised, so they take the unknown-value path.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('removedBackendProvider')]
    public function testRemovedBackendNamesAreUnrecognised(string $backend): void
    {
        \putenv('SUGARCRAFT_PTY_BACKEND=' . $backend);
        try {
            PtySystemFactory::new();
            $this->fail('Expected InvalidArgumentException not thrown');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString("Unknown SUGARCRAFT_PTY_BACKEND value '{$backend}'", $e->getMessage());
        } finally {
            \putenv('SUGARCRAFT_PTY_BACKEND');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function removedBackendProvider(): iterable
    {
        yield 'sidecar' => ['sidecar'];
        yield 'pecl' => ['pecl'];
    }

    public function testUnrecognisedBackendThrowsInvalidArgumentException(): void
    {
        \putenv('SUGARCRAFT_PTY_BACKEND=junk-value');
        try {
            PtySystemFactory::new();
            $this->fail('Expected InvalidArgumentException not thrown');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('SUGARCRAFT_PTY_BACKEND', $e->getMessage());
            $this->assertStringContainsString('posix-ffi', $e->getMessage());
            $this->assertStringContainsString('conpty', $e->getMessage());
            $this->assertStringContainsString('auto', $e->getMessage());
            $this->assertStringNotContainsString('sidecar', $e->getMessage());
            $this->assertStringNotContainsString('pecl', $e->getMessage());
        } finally {
            \putenv('SUGARCRAFT_PTY_BACKEND');
        }
    }

    /**
     * `SUGARCRAFT_PTY_BACKEND=conpty` selects the ConPTY adapter on Windows
     * — construction is dependency-free, so even a Windows cell below the
     * 8.4 FFI floor resolves here and only refuses later at `open()`.
     * Off Windows the probe's reason must ride in the refusal.
     */
    public function testBackendConptyResolvesTheConPtySystemOnWindows(): void
    {
        \putenv('SUGARCRAFT_PTY_BACKEND=conpty');
        try {
            if (\PHP_OS_FAMILY === 'Windows') {
                $this->assertInstanceOf(ConPtySystem::class, PtySystemFactory::new());

                return;
            }

            try {
                PtySystemFactory::new();
                $this->fail('conpty must refuse on a non-Windows host');
            } catch (UnsupportedPlatformException $e) {
                $msg = $e->getMessage();
                $this->assertStringContainsString('ConPTY', $msg);
                $this->assertStringContainsString('Windows API', $msg, 'the probe reason must ride in the message');
                $this->assertStringContainsString('SUGARCRAFT_PTY_BACKEND', $msg, 'the message must show how to select the backend');
                $this->assertStringNotContainsString('github.com', $msg, 'a host-binding refusal is not a feature request');
            }
        } finally {
            \putenv('SUGARCRAFT_PTY_BACKEND');
        }
    }

    /**
     * Both hard pins refuse their contradicting platform symmetrically
     * (PTY-15): a posix-ffi pin must never be quietly answered with a
     * ConPtySystem, and the refusal message names auto as the forgiving
     * mode. The explicit-platform seam lets the Windows corner run on
     * any host; the env leg pins the host's own behaviour.
     */
    public function testPinnedPosixFfiRefusesTheWindowsContradiction(): void
    {
        try {
            PtySystemFactory::resolveFor('posix-ffi', 'Windows');
            $this->fail('posix-ffi pinned on Windows must throw, not answer ConPtySystem');
        } catch (UnsupportedPlatformException $e) {
            $msg = $e->getMessage();
            $this->assertStringContainsString('POSIX pty backend', $msg);
            $this->assertStringContainsString('auto', $msg, 'the message must name the forgiving mode');
            $this->assertStringContainsString('SUGARCRAFT_PTY_BACKEND=conpty', $msg, 'the Windows way to pin must be spelled out');
        }

        // auto still resolves platform-wise — the refusal binds pins only.
        $this->assertInstanceOf(ConPtySystem::class, PtySystemFactory::resolveFor('auto', 'Windows'));

        \putenv('SUGARCRAFT_PTY_BACKEND=posix-ffi');
        try {
            if (\PHP_OS_FAMILY === 'Windows') {
                $this->expectException(UnsupportedPlatformException::class);
                PtySystemFactory::new();
            } else {
                $this->assertInstanceOf(PosixPtySystem::class, PtySystemFactory::new());
            }
        } finally {
            \putenv('SUGARCRAFT_PTY_BACKEND');
        }
    }

    public function testPinnedConptyResolvesForExplicitWindowsPlatformOffWindows(): void
    {
        // The seam takes the platform as given: constructing ConPtySystem
        // is dependency-free, so the Windows corner must resolve here on a
        // Linux host without touching the availability probe.
        $this->assertInstanceOf(ConPtySystem::class, PtySystemFactory::resolveFor('conpty', 'Windows'));
    }

    public function testPinnedPosixFfiResolvesEveryPosixPlatformAndRefusesUnknown(): void
    {
        foreach (['Linux', 'Darwin', 'BSD'] as $platform) {
            $this->assertInstanceOf(PosixPtySystem::class, PtySystemFactory::resolveFor('posix-ffi', $platform));
        }

        // sugar-pty-006: Solaris left the POSIX set — a pin naming POSIX
        // gets the Solaris refusal, never a PosixPtySystem that would only
        // discover the missing bindings at first libc use.
        try {
            PtySystemFactory::resolveFor('posix-ffi', 'Solaris');
            $this->fail('posix-ffi pinned on Solaris must refuse, not defer to the libc bind');
        } catch (UnsupportedPlatformException $e) {
            $this->assertStringContainsString('first libc', $e->getMessage(), 'the pin must get the named Solaris refusal, not the generic boilerplate');
        }

        $this->expectException(UnsupportedPlatformException::class);
        PtySystemFactory::resolveFor('posix-ffi', 'Unknown');
    }

    /**
     * sugar-pty-006: the Solaris refusal binds at CONSTRUCTION, not at
     * first libc use. PHP_OS_FAMILY is a compile-time constant that no
     * in-process simulation can rewrite, so the pin drives the
     * explicit-platform seam — the exact value `new()` forwards on a real
     * Solaris host — and covers both the auto route and the class-string
     * route through it.
     */
    public function testSolarisRefusesAtConstructionNotFirstLibcUse(): void
    {
        try {
            PtySystemFactory::forPlatform('Solaris');
            $this->fail('Solaris must throw at the factory entry, not return a PosixPtySystem');
        } catch (UnsupportedPlatformException $e) {
            $msg = $e->getMessage();
            $this->assertStringContainsString('Solaris', $msg, 'the refusal must name the platform');
            $this->assertStringContainsString('first libc', $msg, 'the refusal must say what it is beating: the deep bind-time explosion');
            $this->assertStringContainsString('github.com', $msg, 'the Solaris bindings do not exist yet, so the tracker pointer belongs here');
        }

        // The auto route lands on the same arm — nothing about the pin
        // changes the platform's missing backend.
        $this->expectException(UnsupportedPlatformException::class);
        PtySystemFactory::resolveFor('auto', 'Solaris');
    }

    /**
     * The factory may name Kernel32ConPty only through the static
     * availability probe (which gates on the OS family before any FFI
     * surface). Loading FFI here — at factory time — would break the
     * dependency-free construction law the whole class docblock sells.
     */
    public function testFactorySourceKeepsFfiBehindTheAvailabilityProbe(): void
    {
        $source = \file_get_contents(__DIR__ . '/../src/PtySystemFactory.php');
        $this->assertNotFalse($source);
        // Strip comments so docblock prose cannot forge the census.
        $code = \php_strip_whitespace(__DIR__ . '/../src/PtySystemFactory.php');
        $this->assertStringContainsString('Kernel32ConPty::supported()', $code);
        $this->assertStringNotContainsString('Kernel32ConPty::self()', $code);
        $this->assertStringNotContainsString('new Kernel32ConPty', $code);
        $this->assertStringNotContainsString('FFI::cdef', $code);
        $this->assertStringNotContainsString('$system->open()', $code, 'the factory itself must never open a console');
    }
}
