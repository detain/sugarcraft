<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests\Libc;

use PHPUnit\Framework\TestCase;
use SugarCraft\Pty\Libc;
use SugarCraft\Pty\PtyException;

/**
 * PTY-28 (sugar-pty-011 + sugar-pty-083): `Libc::libutil()` honours
 * `SUGARCRAFT_LIBC` FIRST — but only after proving the candidate
 * really exports `openpty`, because a blind `FFI::cdef` against a
 * library lacking the symbol succeeds on lazy-binding hosts and the
 * later call segfaults (measured on glibc PHP 8.3). And the function
 * is pinned as the test surface it is: zero production callers.
 */
final class LibutilOverrideTest extends TestCase
{
    use \SugarCraft\Pty\Tests\Support\RequiresPtyCapability;

    private ?string $savedOverride = null;

    protected function setUp(): void
    {
        $env = \getenv('SUGARCRAFT_LIBC');
        $this->savedOverride = \is_string($env) ? $env : null;
    }

    protected function tearDown(): void
    {
        if ($this->savedOverride === null) {
            \putenv('SUGARCRAFT_LIBC');
        } else {
            \putenv('SUGARCRAFT_LIBC=' . $this->savedOverride);
        }
        Libc::reset();
    }

    /** Independent dlopen+dlsym verdict — deliberately NOT Libc's own probe. */
    private static function exportsOpenpty(string $library): bool
    {
        $probe = \FFI::cdef('void *dlopen(const char *filename, int flag); void *dlsym(void *handle, const char *symbol); int dlclose(void *handle);');
        $h = $probe->dlopen($library, 1);
        if ($h === null) {
            return false;
        }
        $s = $probe->dlsym($h, 'openpty');
        $probe->dlclose($h);

        return $s !== null;
    }

    public function testNoOverridePrefersTheClassicLibutilSoname(): void
    {
        $this->requirePtySyscalls();
        \putenv('SUGARCRAFT_LIBC');
        Libc::reset();

        $ffi = Libc::libutil();
        $this->assertInstanceOf(\FFI::class, $ffi);

        if (self::exportsOpenpty(Libc::DEFAULT_LINUX_UTILS)) {
            $this->assertSame(Libc::DEFAULT_LINUX_UTILS, Libc::libutilSource());
        } else {
            // A host where the classic soname died (future merged
            // glibc packaging): the libc fallback must carry it.
            $this->assertSame(Libc::DEFAULT_LINUX, Libc::libutilSource());
        }
    }

    public function testOverrideThatExportsOpenptyIsSelectedFirst(): void
    {
        $this->requirePtySyscalls();

        // Any absolute, basename-valid, openpty-exporting libc copy.
        $candidates = [
            '/lib/x86_64-linux-gnu/libc.so.6',
            '/usr/lib/x86_64-linux-gnu/libc.so.6',
            '/lib64/libc.so.6',
            \SugarCraft\Pty\Libc::DEFAULT_LINUX,
        ];
        $chosen = null;
        foreach ($candidates as $candidate) {
            if (\is_file($candidate) && self::exportsOpenpty($candidate)) {
                $chosen = $candidate;
                break;
            }
        }
        if ($chosen === null) {
            $this->markTestSkipped('no openpty-exporting libc copy found to use as override');
        }

        \putenv('SUGARCRAFT_LIBC=' . $chosen);
        Libc::reset();
        $ffi = Libc::libutil();

        $this->assertInstanceOf(\FFI::class, $ffi);
        $this->assertSame($chosen, Libc::libutilSource(), 'the env override must win when it exports openpty');
    }

    public function testOverrideWithoutOpenptyDoesNotShadowTheRealProvider(): void
    {
        $this->requirePtySyscalls();

        // sugar-pty-038 moved the gate to a realpath allowlist, so the
        // old decoy shape (a temp-dir copy of libz/libm with a
        // libc-shaped name) can no longer pass validation at all. The
        // probe leg still matters and is re-pinned to a gate-passing
        // decoy: a regular file INSIDE a system library directory that
        // dlopen refuses outright (os-release is text, not ELF). The
        // verdict comes back not-loadable, the probe must refuse it, and
        // the classic soname (or merged-glibc libc) must carry the
        // selection instead.
        $decoy = null;
        foreach (['/usr/lib/os-release', '/usr/local/lib/os-release'] as $maybe) {
            if (\is_file($maybe) && !self::exportsOpenpty($maybe)) {
                $decoy = $maybe;
                break;
            }
        }
        if ($decoy === null) {
            $this->markTestSkipped('no gate-passing non-openpty file available as decoy on this host');
        }

        \putenv('SUGARCRAFT_LIBC=' . $decoy);
        Libc::reset();
        $ffi = Libc::libutil();

        $this->assertInstanceOf(\FFI::class, $ffi);
        $this->assertNotSame($decoy, Libc::libutilSource(), 'an override lacking openpty must never be selected');
        $this->assertTrue(self::exportsOpenpty((string) Libc::libutilSource()));
    }

    public function testEvilLibcShapedOverrideRefusalPropagatesThroughLibutil(): void
    {
        // sugar-pty-038's "one check, both call sites" law: the libutil
        // probe shares libraryPath()'s realpath gate, so the named
        // evil-libc.so shape is refused HERE too — before any candidate
        // is dlopened. The old substring gate waved this through on both
        // call sites.
        $evil = \sys_get_temp_dir() . '/evil-libc.so';
        \touch($evil);

        try {
            \putenv('SUGARCRAFT_LIBC=' . $evil);
            Libc::reset();

            $this->expectException(PtyException::class);
            $this->expectExceptionMessage('/usr/lib');
            Libc::libutil();
        } finally {
            @\unlink($evil);
            Libc::reset();
        }
    }

    public function testMalformedOverrideRefusalPropagatesThroughLibutil(): void
    {
        // The security contract: validation throws BEFORE any candidate
        // is loaded — libutil must not swallow it.
        \putenv('SUGARCRAFT_LIBC=/etc/passwd');
        Libc::reset();

        $this->expectException(PtyException::class);
        Libc::libutil();
    }

    public function testLibutilIsMarkedTestSurfaceAndHasZeroProductionCallers(): void
    {
        $doc = (new \ReflectionMethod(Libc::class, 'libutil'))->getDocComment();
        $this->assertIsString($doc);
        $this->assertStringContainsString('@internal', $doc);
        $this->assertStringContainsString('TEST SURFACE', $doc);

        $callers = [];
        $root = \dirname(__DIR__, 2);
        $sites = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src'));
        foreach ($sites as $file) {
            if ($file->isDir() || $file->getFilename() === 'Libc.php') {
                continue;
            }
            if (\preg_match('/(?:Libc::|->)libutil\s*\(/', (string) \file_get_contents($file->getPathname()))) {
                $callers[] = $file->getPathname();
            }
        }
        foreach (['bin/pty-shim.php'] as $bin) {
            $path = $root . '/' . $bin;
            if (\is_file($path) && \preg_match('/libutil\s*\(/', (string) \file_get_contents($path))) {
                $callers[] = $path;
            }
        }

        $this->assertSame([], $callers, 'libutil() gained a production caller — drop the test-surface marker honestly or move the use to the quartet path');
    }
}
