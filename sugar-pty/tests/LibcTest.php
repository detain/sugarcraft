<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Pty\Libc;
use SugarCraft\Pty\PtyException;

/**
 * Direct unit tests for Libc FFI binding class.
 *
 * These tests cover the static methods that wrap libc calls:
 * - lib()      : loads/caches the FFI handle
 * - reset()    : clears the cached FFI handle
 * - libraryPath(): resolves the libc shared-object path
 * - cdef()     : returns the C declaration block
 */
final class LibcTest extends TestCase
{
    use \SugarCraft\Pty\Tests\Support\RequiresPtyCapability;

    // ─────────────────────────────────────────────────────────────
    // lib()
    // ─────────────────────────────────────────────────────────────

    public function testLibLoadsFFIAndReturnsCachedInstance(): void
    {
        $this->requirePtySyscalls();

        // Reset to ensure we start clean.
        Libc::reset();

        $ffi1 = Libc::lib();
        $this->assertInstanceOf(\FFI::class, $ffi1);

        // Subsequent calls must return the same instance.
        $ffi2 = Libc::lib();
        $this->assertSame($ffi1, $ffi2, 'lib() must return the cached FFI instance');

        // Clean up for other tests.
        Libc::reset();
    }

    public function testLibThrowsPtyExceptionOnInvalidLibrary(): void
    {
        $previous = \getenv('SUGARCRAFT_LIBC');

        // sugar-pty-038 moved the gate to a realpath allowlist, so a
        // temp-dir file can no longer reach FFI::cdef() at all. This leg
        // still exercises lib()'s FFI\Exception wrapping rather than the
        // earlier path-validation guard: it names a real file INSIDE a
        // system library directory that passes the gate but is not a
        // shared object, so the load itself fails.
        $notASharedObject = '/usr/lib/os-release';
        if (!\is_file($notASharedObject)) {
            $this->markTestSkipped('no non-ELF regular file under /usr/lib on this host');
        }

        try {
            \putenv('SUGARCRAFT_LIBC=' . $notASharedObject);

            $this->expectException(PtyException::class);
            $this->expectExceptionMessageMatches('#Failed to load libc#');

            Libc::lib();
        } finally {
            Libc::reset();
            if ($previous === false) {
                \putenv('SUGARCRAFT_LIBC');
            } else {
                \putenv('SUGARCRAFT_LIBC=' . $previous);
            }
        }
    }

    // ─────────────────────────────────────────────────────────────
    // reset()
    // ─────────────────────────────────────────────────────────────

    public function testResetClearsCachedFFI(): void
    {
        $this->requirePtySyscalls();

        // Load and cache the FFI.
        $ffi1 = Libc::lib();
        $this->assertInstanceOf(\FFI::class, $ffi1);

        // Reset must clear the handle.
        Libc::reset();

        // A fresh call must return a new instance (not the same object).
        $ffi2 = Libc::lib();
        $this->assertInstanceOf(\FFI::class, $ffi2);
        $this->assertNotSame($ffi1, $ffi2, 'reset() must allow a new FFI instance to be created');

        // Clean up.
        Libc::reset();
    }

    public function testResetCanBeCalledMultipleTimes(): void
    {
        // Calling reset() when no FFI is loaded must not throw.
        Libc::reset();
        Libc::reset();
        Libc::reset(); // Must not raise.
        $this->assertTrue(true);
    }

    // ─────────────────────────────────────────────────────────────
    // libraryPath()
    // ─────────────────────────────────────────────────────────────

    public function testLibraryPathReturnsDefaultLinuxOnLinux(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('Only relevant on Linux.');
        }

        \putenv('SUGARCRAFT_LIBC'); // Clear any override.
        $this->assertSame(Libc::DEFAULT_LINUX, Libc::libraryPath());
    }

    public function testLibraryPathReturnsDefaultDarwinOnMacOS(): void
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            $this->markTestSkipped('Only relevant on macOS.');
        }

        \putenv('SUGARCRAFT_LIBC'); // Clear any override.
        $this->assertSame(Libc::DEFAULT_DARWIN, Libc::libraryPath());
    }

    public function testLibraryPathHonoursValidatedEnvironmentOverride(): void
    {
        $previous = \getenv('SUGARCRAFT_LIBC');

        // A gate-passing override (sugar-pty-038): an absolute existing
        // regular file whose realpath sits inside a system library
        // directory — the musl/Alpine + custom-build use case.
        $allowed = self::findSystemLibraryFile();
        if ($allowed === null) {
            $this->markTestSkipped('no regular file found under the system library directories');
        }

        try {
            \putenv('SUGARCRAFT_LIBC=' . $allowed);
            $this->assertSame($allowed, Libc::libraryPath());

            \putenv('SUGARCRAFT_LIBC=');
            $expected = PHP_OS_FAMILY === 'Darwin'
                ? Libc::DEFAULT_DARWIN
                : Libc::DEFAULT_LINUX;
            $this->assertSame($expected, Libc::libraryPath());
        } finally {
            if ($previous === false) {
                \putenv('SUGARCRAFT_LIBC');
            } else {
                \putenv('SUGARCRAFT_LIBC=' . $previous);
            }
        }
    }

    public function testLibraryPathRejectsEvilLibcShapedOverride(): void
    {
        $previous = \getenv('SUGARCRAFT_LIBC');

        // sugar-pty-038's named shape: `/tmp/evil-libc.so` — absolute,
        // existing, regular, and its basename CONTAINS "libc", so the old
        // substring check waved it through. The realpath-prefix gate
        // refuses it: the destination is a temp dir, not a system library
        // directory. The refusal names the allowed dirs so an operator can
        // see which leg failed.
        $evil = \sys_get_temp_dir() . '/evil-libc.so';
        \touch($evil);

        try {
            \putenv('SUGARCRAFT_LIBC=' . $evil);
            $this->expectException(PtyException::class);
            $this->expectExceptionMessage('/usr/lib');

            Libc::libraryPath();
        } finally {
            @\unlink($evil);
            if ($previous === false) {
                \putenv('SUGARCRAFT_LIBC');
            } else {
                \putenv('SUGARCRAFT_LIBC=' . $previous);
            }
        }
    }

    public function testLibraryPathRejectsLookalikePrefixOverride(): void
    {
        $previous = \getenv('SUGARCRAFT_LIBC');

        // The prefix boundary: /usr/lib64 and /usr/libexec start with the
        // string "/usr/lib" but are NOT under it — a gate that compared
        // raw string prefixes without the directory separator would accept
        // a file there. Candidates are probed by DESTINATION: on a
        // merged-usr host /lib64/x is a symlink back into /usr/lib, which
        // the gate honestly accepts, so only a file whose realpath stays
        // outside the three allowlist dirs pins this leg.
        $lookalike = null;
        $dirs = ['/lib/', '/usr/lib/', '/usr/local/lib/'];
        foreach ([...(glob('/usr/libexec/*') ?: []), ...(glob('/lib64/*') ?: [])] as $entry) {
            if (!\is_file($entry)) {
                continue;
            }
            $real = \realpath($entry);
            if ($real === false) {
                continue;
            }
            $inside = false;
            foreach ($dirs as $dir) {
                if (\str_starts_with($real, $dir)) {
                    $inside = true;
                    break;
                }
            }
            if (!$inside) {
                $lookalike = $entry;
                break;
            }
        }
        if ($lookalike === null) {
            $this->markTestSkipped('no regular file whose realpath sits under a lookalike prefix on this host');
        }

        try {
            \putenv('SUGARCRAFT_LIBC=' . $lookalike);
            $this->expectException(PtyException::class);
            Libc::libraryPath();
        } finally {
            if ($previous === false) {
                \putenv('SUGARCRAFT_LIBC');
            } else {
                \putenv('SUGARCRAFT_LIBC=' . $previous);
            }
        }
    }

    public function testLibraryPathJudgesSymlinksByTheirDestination(): void
    {
        $previous = \getenv('SUGARCRAFT_LIBC');

        // A symlink spelled `/tmp/.../libc.so.6` pointing at a temp-dir
        // file: the old basename check saw "libc.so.6" and accepted; the
        // realpath gate follows the link, lands in /tmp, and refuses. The
        // gate judges the destination FFI will actually load.
        $dir = \sys_get_temp_dir() . '/sp07-' . \getmypid();
        \mkdir($dir, 0o700, true);
        $target = $dir . '/payload.so';
        $link = $dir . '/libc.so.6';
        \touch($target);
        \symlink($target, $link);

        try {
            \putenv('SUGARCRAFT_LIBC=' . $link);
            $this->expectException(PtyException::class);
            Libc::libraryPath();
        } finally {
            @\unlink($link);
            @\unlink($target);
            @\rmdir($dir);
            if ($previous === false) {
                \putenv('SUGARCRAFT_LIBC');
            } else {
                \putenv('SUGARCRAFT_LIBC=' . $previous);
            }
        }
    }

    /**
     * First regular file under a system library directory, gate-compatible
     * on Linux and macOS runners alike.
     */
    private static function findSystemLibraryFile(): ?string
    {
        $direct = [
            '/usr/lib/os-release',
            '/usr/lib/libSystem.B.dylib',
            '/lib/x86_64-linux-gnu/libc.so.6',
            '/usr/lib/x86_64-linux-gnu/libc.so.6',
        ];
        foreach ($direct as $candidate) {
            if (\is_file($candidate)) {
                return $candidate;
            }
        }
        foreach (['/lib/*', '/usr/lib/*', '/usr/local/lib/*'] as $pattern) {
            foreach (glob($pattern) ?: [] as $entry) {
                if (\is_file($entry)) {
                    return $entry;
                }
            }
        }

        return null;
    }

    public function testLibraryPathTreatsEmptyStringAsNoOverride(): void
    {
        $previous = \getenv('SUGARCRAFT_LIBC');

        try {
            \putenv('SUGARCRAFT_LIBC=');
            $expected = PHP_OS_FAMILY === 'Darwin'
                ? Libc::DEFAULT_DARWIN
                : Libc::DEFAULT_LINUX;
            $this->assertSame($expected, Libc::libraryPath());
        } finally {
            if ($previous === false) {
                \putenv('SUGARCRAFT_LIBC');
            } else {
                \putenv('SUGARCRAFT_LIBC=' . $previous);
            }
        }
    }

    // ─────────────────────────────────────────────────────────────
    // cdef()
    // ─────────────────────────────────────────────────────────────

    public function testCdefReturnsNonEmptyString(): void
    {
        $cdef = Libc::cdef();
        $this->assertIsString($cdef);
        $this->assertNotEmpty($cdef);
    }

    public function testCdefContainsPosixOpenpt(): void
    {
        $this->assertStringContainsString('posix_openpt(', Libc::cdef());
    }

    public function testCdefContainsGrantpt(): void
    {
        $this->assertStringContainsString('grantpt(', Libc::cdef());
    }

    public function testCdefContainsUnlockpt(): void
    {
        $this->assertStringContainsString('unlockpt(', Libc::cdef());
    }

    public function testCdefContainsPtsnameR(): void
    {
        $this->assertStringContainsString('ptsname_r(', Libc::cdef());
    }

    public function testCdefContainsClose(): void
    {
        $this->assertStringContainsString('close(', Libc::cdef());
    }

    public function testCdefContainsIoctl(): void
    {
        $this->assertStringContainsString('ioctl(', Libc::cdef());
    }

    // ─────────────────────────────────────────────────────────────
    // Constructor is private (utility class)
    // ─────────────────────────────────────────────────────────────

    public function testConstructorIsPrivate(): void
    {
        $reflection = new \ReflectionClass(Libc::class);
        $constructor = $reflection->getConstructor();
        $this->assertNotNull($constructor);
        $this->assertTrue($constructor->isPrivate());
    }
}
